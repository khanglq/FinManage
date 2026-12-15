<?php

namespace App\Services\Invitations;

use App\Enums\FinanceScopeType;
use App\Mail\OrganizationInvitationMail;
use App\Mail\ProjectInvitationMail;
use App\Mail\TeamInvitationMail;
use App\Models\FinanceScopeInvitation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class InvitationMailDelivery
{
    public function maxAttempts(): int
    {
        $this->integerSetting('finmanage.mail.delivery_lease_seconds', 1, 86400);

        return $this->integerSetting('finmanage.mail.max_retries_after_first_attempt', 0, 100) + 1;
    }

    public function batchSize(): int
    {
        return $this->integerSetting('finmanage.mail.delivery_batch_size', 1, 10000);
    }

    public function enqueue(FinanceScopeInvitation $invitation, string $token, int $maxAttempts): void
    {
        $id = DB::table('invitation_mail_deliveries')->insertGetId([
            'invitation_id' => $invitation->id,
            'token_hash_snapshot' => $invitation->token_hash,
            'encrypted_token' => Crypt::encryptString($token),
            'locale' => app(MailLanguage::class)->current(),
            'status' => 'pending', 'attempts' => 0, 'max_attempts' => $maxAttempts,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::afterCommit(fn () => $this->deliver($id));
    }

    public function resend(FinanceScopeInvitation $invitation): void
    {
        $delivery = DB::table('invitation_mail_deliveries')
            ->where('invitation_id', $invitation->id)->where('token_hash_snapshot', $invitation->token_hash)->latest('id')->first();
        if (! $delivery || $invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_unavailable')]);
        }
        if ($delivery->attempts >= $delivery->max_attempts || ! in_array($delivery->status, ['pending', 'sent'], true)) {
            throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_busy')]);
        }
        if ($delivery->status === 'sent') {
            $claimed = DB::table('invitation_mail_deliveries')->where('id', $delivery->id)
                ->where('status', 'sent')->whereColumn('attempts', '<', 'max_attempts')
                ->update(['status' => 'pending', 'updated_at' => now()]);
            if ($claimed !== 1) {
                throw ValidationException::withMessages(['invitation' => __('lang.invitation_resend_busy')]);
            }
        }
        DB::afterCommit(fn () => $this->deliver($delivery->id));
    }

    public function deliver(int $id): void
    {
        $leaseSeconds = $this->integerSetting('finmanage.mail.delivery_lease_seconds', 1, 86400);
        $lease = (string) Str::uuid();
        $claimed = DB::table('invitation_mail_deliveries')->where('id', $id)
            ->whereColumn('attempts', '<', 'max_attempts')
            ->where(fn ($query) => $query->where('status', 'pending')
                ->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
            ->update(['status' => 'sending', 'lease_token' => $lease, 'locked_until' => now()->addSeconds($leaseSeconds),
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $delivery = DB::table('invitation_mail_deliveries')->where('id', $id)->first();
        $invitation = FinanceScopeInvitation::query()->with('financeScope')->find($delivery->invitation_id);
        if (! $invitation || $invitation->status !== 'pending' || $invitation->expires_at->lessThanOrEqualTo(now()) || $invitation->token_hash !== $delivery->token_hash_snapshot) {
            $this->finish($id, $lease, 'superseded');

            return;
        }
        try {
            $token = Crypt::decryptString($delivery->encrypted_token);
            if (! Hash::check($token, $invitation->token_hash)) {
                throw new \RuntimeException('Invitation delivery token does not match.');
            }
            $type = $invitation->financeScope->type;
            $type = $type instanceof FinanceScopeType ? $type->value : (string) $type;
            $mail = match ($type) {
                FinanceScopeType::Organization->value => new OrganizationInvitationMail($invitation, $token),
                FinanceScopeType::Team->value => new TeamInvitationMail($invitation, $token),
                FinanceScopeType::Project->value => new ProjectInvitationMail($invitation, $token),
                default => throw new \RuntimeException('Unsupported invitation scope.'),
            };
            Mail::to($invitation->email)->locale(app(MailLanguage::class)->normalize($delivery->locale ?? app(MailLanguage::class)->current()))->send($mail);
            $this->finish($id, $lease, 'sent');
        } catch (Throwable $exception) {
            $terminal = $delivery->attempts >= $delivery->max_attempts;
            $this->finish($id, $lease, $terminal ? 'failed' : 'pending');
            Log::warning('Invitation mail delivery failed.', [
                'delivery_id' => $id,
                'attempts' => $delivery->attempts,
                'terminal' => $terminal,
                'error_type' => get_class($exception),
            ]);
        }
    }

    private function finish(int $id, string $lease, string $status): void
    {
        DB::table('invitation_mail_deliveries')->where('id', $id)->where('status', 'sending')->where('lease_token', $lease)
            ->update(['status' => $status, 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    }

    private function integerSetting(string $key, int $min, int $max): int
    {
        $value = config($key);
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
            throw new InvalidArgumentException("Invalid integer configuration: {$key}.");
        }

        return (int) $value;
    }
}
