<?php

namespace App\Services\Identity;

use App\Mail\EmailVerificationMail;
use App\Models\User;
use App\Services\Invitations\InvitationMailDelivery;
use App\Services\Invitations\MailLanguage;
use App\Services\Scopes\IdentityTransactionPolicy;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class EmailVerificationService
{
    public function issue(User $user, ?string $targetEmail = null): void
    {
        $ttl = $this->setting('finmanage.identity.verification_ttl_minutes', 1, 10080);
        $cooldown = $this->setting('finmanage.identity.verification_resend_seconds', 0, 86400);
        $maxAttempts = app(InvitationMailDelivery::class)->maxAttempts();

        DB::transaction(function () use ($user, $targetEmail, $ttl, $cooldown, $maxAttempts): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $source = Str::lower(trim($locked->email));
            $target = $targetEmail === null ? $source : Str::lower(trim($targetEmail));
            $purpose = $target === $source ? 'verify' : 'change';
            if ($purpose === 'verify' && $locked->email_verified_at !== null) {
                return;
            }
            if ($purpose === 'change' && User::withTrashed()->where('id', '!=', $locked->id)->whereRaw('LOWER(TRIM(email)) = ?', [$target])->exists()) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => __('lang.email')])]);
            }
            $latest = DB::table('email_verification_deliveries')->where('user_id', $user->id)->latest('id')->first();
            if ($latest && now()->diffInSeconds(Carbon::parse($latest->created_at), true) < $cooldown) {
                throw ValidationException::withMessages(['email' => __('lang.verification_wait')]);
            }
            DB::table('email_verification_deliveries')->where('user_id', $user->id)->whereNull('consumed_at')
                ->whereIn('status', ['pending', 'sending', 'sent', 'failed'])->update(['status' => 'superseded', 'updated_at' => now()]);
            $token = Str::random(80);
            $id = DB::table('email_verification_deliveries')->insertGetId([
                'user_id' => $user->id, 'email' => $target, 'purpose' => $purpose, 'source_email' => $source,
                'locale' => app(MailLanguage::class)->current(),
                'token_digest' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token),
                'expires_at' => now()->addMinutes($ttl), 'status' => 'pending', 'attempts' => 0,
                'max_attempts' => $maxAttempts, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::afterCommit(fn () => $this->deliver($id));
        }, attempts: app(IdentityTransactionPolicy::class)->attempts());
    }

    public function validFor(User $user, string $token): bool
    {
        return $this->challenge($user, $token) !== null;
    }

    public function challenge(User $user, string $token): ?object
    {
        $email = Str::lower(trim($user->email));

        return DB::table('email_verification_deliveries')->where('user_id', $user->id)
            ->where('token_digest', hash('sha256', $token))
            ->where(fn ($q) => $q->where('source_email', $email)->orWhere(fn ($q) => $q->whereNull('source_email')->where('email', $email)))
            ->whereNull('consumed_at')->where('expires_at', '>', now())->where('status', '!=', 'superseded')->first();
    }

    public function confirm(User $user, string $token): void
    {
        try {
            DB::transaction(function () use ($user, $token): void {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $challenge = $this->challenge($locked, $token);
                if (! $challenge) {
                    throw new AuthorizationException(__('lang.verification_link_invalid'));
                }
                $claimed = DB::table('email_verification_deliveries')->where('id', $challenge->id)
                    ->whereNull('consumed_at')->where('expires_at', '>', now())->where('status', '!=', 'superseded')
                    ->update(['consumed_at' => now(), 'updated_at' => now()]);
                if ($claimed !== 1) {
                    throw new AuthorizationException(__('lang.verification_link_invalid'));
                }
                DB::table('users')->where('id', $locked->id)->update(['email' => $challenge->email, 'email_verified_at' => now(), 'updated_at' => now()]);
            }, attempts: app(IdentityTransactionPolicy::class)->attempts());
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['email' => __('lang.verification_email_taken')]);
        }
    }

    public function deliver(int $id): void
    {
        $leaseSeconds = $this->setting('finmanage.mail.delivery_lease_seconds', 1, 86400);
        $lease = (string) Str::uuid();
        $claimed = DB::table('email_verification_deliveries')->where('id', $id)->whereNull('consumed_at')
            ->where('expires_at', '>', now())->whereColumn('attempts', '<', 'max_attempts')
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
            ->update(['status' => 'sending', 'lease_token' => $lease, 'locked_until' => now()->addSeconds($leaseSeconds), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }
        $row = DB::table('email_verification_deliveries')->where('id', $id)->first();
        try {
            $user = User::query()->find($row->user_id);
            if (! $user || ($row->purpose === 'verify' && $user->email_verified_at) || Str::lower(trim($user->email)) !== ($row->source_email ?? $row->email)) {
                $this->finish($id, $lease, 'superseded');

                return;
            }
            $token = Crypt::decryptString($row->encrypted_token);
            if (! hash_equals($row->token_digest, hash('sha256', $token))) {
                throw new \RuntimeException('Invalid verification token.');
            }
            Mail::to($row->email)->locale(app(MailLanguage::class)->normalize($row->locale ?? app(MailLanguage::class)->current()))
                ->send(new EmailVerificationMail(url('/email/verify/'.$token), $user, $row->email, Carbon::parse($row->expires_at), $row->purpose));
            $this->finish($id, $lease, 'sent');
        } catch (Throwable $exception) {
            $this->finish($id, $lease, $row->attempts >= $row->max_attempts ? 'failed' : 'pending');
            Log::warning('Email verification delivery failed.', ['delivery_id' => $id, 'error_type' => get_class($exception)]);
        }
    }

    private function finish(int $id, string $lease, string $status): void
    {
        DB::table('email_verification_deliveries')->where('id', $id)->where('status', 'sending')->where('lease_token', $lease)
            ->update(['status' => $status, 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    }

    private function setting(string $key, int $min, int $max): int
    {
        $value = config($key);
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
            throw new InvalidArgumentException("Invalid configuration: {$key}.");
        }

        return (int) $value;
    }
}
