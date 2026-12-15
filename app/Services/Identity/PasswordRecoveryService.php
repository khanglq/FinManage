<?php

namespace App\Services\Identity;

use App\Mail\PasswordRecoveryMail;
use App\Models\User;
use App\Services\Invitations\InvitationMailDelivery;
use App\Services\Invitations\MailLanguage;
use App\Services\Scopes\IdentityTransactionPolicy;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class PasswordRecoveryService
{
    public function issue(string $email): void
    {
        $email = Str::lower(trim($email));
        $ttl = $this->setting('finmanage.identity.password_recovery_ttl_minutes', 1, 10080);
        $cooldown = $this->setting('finmanage.identity.password_recovery_resend_seconds', 0, 86400);
        $maxAttempts = app(InvitationMailDelivery::class)->maxAttempts();
        DB::transaction(function () use ($email, $ttl, $cooldown, $maxAttempts): void {
            $user = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->where('status', 'active')->lockForUpdate()->first();
            if (! $user) return;
            $latest = DB::table('password_recovery_deliveries')->where('user_id', $user->id)->latest('id')->first();
            if ($latest && now()->diffInSeconds(Carbon::parse($latest->created_at), true) < $cooldown) return;
            DB::table('password_recovery_deliveries')->where('user_id', $user->id)->whereNull('consumed_at')
                ->whereIn('status', ['pending', 'sending', 'sent', 'failed'])->update(['status' => 'superseded', 'updated_at' => now()]);
            $token = Str::random(80);
            $id = DB::table('password_recovery_deliveries')->insertGetId([
                'user_id' => $user->id, 'email' => $email, 'locale' => app(MailLanguage::class)->current(),
                'password_digest' => hash('sha256', $user->password), 'token_digest' => hash('sha256', $token),
                'encrypted_token' => Crypt::encryptString($token), 'expires_at' => now()->addMinutes($ttl),
                'status' => 'pending', 'attempts' => 0, 'max_attempts' => $maxAttempts,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::afterCommit(fn () => app()->terminating(fn () => $this->deliver($id)));
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function valid(string $token): bool
    {
        $row = $this->challenge($token);
        if (! $row) return false;
        $user = User::query()->find($row->user_id);
        return $user && $user->status === 'active' && Str::lower(trim($user->email)) === $row->email
            && hash_equals($row->password_digest, hash('sha256', $user->password));
    }

    public function reset(string $token, string $password): void
    {
        DB::transaction(function () use ($token, $password): void {
            $row = $this->challenge($token);
            if (! $row) throw new AuthorizationException(__('lang.recovery_link_invalid'));
            $user = User::query()->lockForUpdate()->find($row->user_id);
            if (! $user || $user->status !== 'active' || Str::lower(trim($user->email)) !== $row->email
                || ! hash_equals($row->password_digest, hash('sha256', $user->password))) {
                throw new AuthorizationException(__('lang.recovery_link_invalid'));
            }
            $claimed = DB::table('password_recovery_deliveries')->where('id', $row->id)->whereNull('consumed_at')
                ->where('status', '!=', 'superseded')->where('expires_at', '>', now())
                ->update(['consumed_at' => now(), 'updated_at' => now()]);
            if ($claimed !== 1) throw new AuthorizationException(__('lang.recovery_link_invalid'));
            DB::table('users')->where('id', $user->id)->update([
                'password' => Hash::make($password), 'remember_token' => Str::random(60),
                'email_verified_at' => $user->email_verified_at ?? now(), 'updated_at' => now(),
            ]);
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function deliver(int $id): void
    {
        $lease = (string) Str::uuid();
        $seconds = $this->setting('finmanage.mail.delivery_lease_seconds', 1, 86400);
        $claimed = DB::table('password_recovery_deliveries')->where('id', $id)->whereNull('consumed_at')
            ->where('expires_at', '>', now())->whereColumn('attempts', '<', 'max_attempts')
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
            ->update(['status' => 'sending', 'lease_token' => $lease, 'locked_until' => now()->addSeconds($seconds), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if ($claimed !== 1) return;
        $row = DB::table('password_recovery_deliveries')->where('id', $id)->first();
        try {
            $user = User::query()->find($row->user_id);
            if (! $user || $user->status !== 'active' || Str::lower(trim($user->email)) !== $row->email
                || ! hash_equals($row->password_digest, hash('sha256', $user->password))) {
                $this->finish($id, $lease, 'superseded');
                return;
            }
            $token = Crypt::decryptString($row->encrypted_token);
            if (! hash_equals($row->token_digest, hash('sha256', $token))) throw new \RuntimeException('Recovery token mismatch.');
            Mail::to($row->email)->locale(app(MailLanguage::class)->normalize($row->locale ?? 'vi'))
                ->send(new PasswordRecoveryMail(url('/password/reset/'.$token), $row->email, Carbon::parse($row->expires_at)));
            $this->finish($id, $lease, 'sent');
        } catch (Throwable $exception) {
            $this->finish($id, $lease, $row->attempts >= $row->max_attempts ? 'failed' : 'pending');
            Log::warning('Password recovery delivery failed.', ['delivery_id' => $id, 'error_type' => get_class($exception)]);
        }
    }

    private function challenge(string $token): ?object
    {
        if ($token === '' || strlen($token) > 1024) return null;
        return DB::table('password_recovery_deliveries')->where('token_digest', hash('sha256', $token))
            ->whereNull('consumed_at')->where('expires_at', '>', now())->where('status', '!=', 'superseded')->first();
    }

    private function finish(int $id, string $lease, string $status): void
    {
        DB::table('password_recovery_deliveries')->where('id', $id)->where('status', 'sending')->where('lease_token', $lease)
            ->update(['status' => $status, 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    }

    private function setting(string $key, int $min, int $max): int
    {
        $value = config($key);
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) throw new InvalidArgumentException("Invalid configuration: {$key}.");
        return (int) $value;
    }
}
