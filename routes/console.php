<?php

use App\Services\Identity\EmailVerificationService;
use App\Services\Identity\PasswordRecoveryService;
use App\Services\Invitations\InvitationMailDelivery;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('invitations:deliver', function (InvitationMailDelivery $delivery): void {
    $failed = DB::table('invitation_mail_deliveries')->where('status', 'sending')->where('locked_until', '<=', now())
        ->whereColumn('attempts', '>=', 'max_attempts')
        ->update(['status' => 'failed', 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    if ($failed > 0) {
        Log::warning('Invitation delivery leases expired after the final attempt.', ['count' => $failed]);
    }
    $ids = DB::table('invitation_mail_deliveries')->whereColumn('attempts', '<', 'max_attempts')
        ->where(fn ($q) => $q->where('status', 'pending')
            ->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
        ->orderBy('id')->limit($delivery->batchSize())->pluck('id');
    foreach ($ids as $id) {
        $delivery->deliver($id);
    }
})->purpose('Retry pending invitation email deliveries');

Artisan::command('invitations:delivery-status', function (): int {
    $counts = DB::table('invitation_mail_deliveries')->selectRaw('status, COUNT(*) AS total')
        ->groupBy('status')->pluck('total', 'status');
    foreach (['pending', 'sending', 'sent', 'failed', 'superseded'] as $status) {
        $this->line($status.': '.($counts[$status] ?? 0));
    }

    return ($counts['failed'] ?? 0) > 0 ? 1 : 0;
})->purpose('Report invitation email delivery status for monitoring');

Schedule::command('invitations:deliver')->everyMinute();

Artisan::command('email-verifications:deliver', function (EmailVerificationService $delivery, InvitationMailDelivery $policy): void {
    DB::table('email_verification_deliveries')->where('status', 'pending')->where('expires_at', '<=', now())
        ->update(['status' => 'expired', 'updated_at' => now()]);
    DB::table('email_verification_deliveries')->where('status', 'sending')->where('locked_until', '<=', now())
        ->where('expires_at', '<=', now())->update(['status' => 'expired', 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    $failed = DB::table('email_verification_deliveries')->where('status', 'sending')->where('locked_until', '<=', now())
        ->whereColumn('attempts', '>=', 'max_attempts')
        ->update(['status' => 'failed', 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    if ($failed > 0) {
        Log::warning('Email verification delivery leases expired after the final attempt.', ['count' => $failed]);
    }
    $ids = DB::table('email_verification_deliveries')->whereNull('consumed_at')->where('expires_at', '>', now())
        ->whereColumn('attempts', '<', 'max_attempts')
        ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
        ->orderBy('id')->limit($policy->batchSize())->pluck('id');
    foreach ($ids as $id) {
        $delivery->deliver($id);
    }
})->purpose('Retry pending email verification deliveries');

Schedule::command('email-verifications:deliver')->everyMinute();

Artisan::command('password-recoveries:deliver', function (PasswordRecoveryService $delivery, InvitationMailDelivery $policy): void {
    DB::table('password_recovery_deliveries')->where('status', 'pending')->where('expires_at', '<=', now())
        ->update(['status' => 'expired', 'updated_at' => now()]);
    DB::table('password_recovery_deliveries')->where('status', 'sending')->where('locked_until', '<=', now())
        ->where('expires_at', '<=', now())->update(['status' => 'expired', 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    DB::table('password_recovery_deliveries')->where('status', 'sending')->where('locked_until', '<=', now())
        ->whereColumn('attempts', '>=', 'max_attempts')->update(['status' => 'failed', 'lease_token' => null, 'locked_until' => null, 'updated_at' => now()]);
    $ids = DB::table('password_recovery_deliveries')->whereNull('consumed_at')->where('expires_at', '>', now())
        ->whereColumn('attempts', '<', 'max_attempts')
        ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($q) => $q->where('status', 'sending')->where('locked_until', '<=', now())))
        ->orderBy('id')->limit($policy->batchSize())->pluck('id');
    foreach ($ids as $id) $delivery->deliver($id);
})->purpose('Retry pending password recovery deliveries');

Schedule::command('password-recoveries:deliver')->everyMinute();

Artisan::command('password-recoveries:delivery-status', function (): int {
    $counts = DB::table('password_recovery_deliveries')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
    foreach (['pending', 'sending', 'sent', 'failed', 'expired', 'superseded'] as $status) $this->line($status.': '.($counts[$status] ?? 0));
    return ($counts['failed'] ?? 0) > 0 ? 1 : 0;
})->purpose('Report password recovery delivery status for monitoring');

Artisan::command('email-verifications:delivery-status', function (): int {
    $counts = DB::table('email_verification_deliveries')->selectRaw('status, COUNT(*) AS total')
        ->groupBy('status')->pluck('total', 'status');
    foreach (['pending', 'sending', 'sent', 'failed', 'expired', 'superseded'] as $status) {
        $this->line($status.': '.($counts[$status] ?? 0));
    }

    return ($counts['failed'] ?? 0) > 0 ? 1 : 0;
})->purpose('Report email verification delivery status for monitoring');
