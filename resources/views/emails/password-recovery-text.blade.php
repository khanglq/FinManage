@php
    $payload = ['title' => __('mail.recovery_subject'), 'intro' => __('mail.recovery_intro'),
        'details' => [__('mail.recipient') => $targetEmail, __('mail.expires') => $expiresAt->copy()->timezone(config('finmanage.mail.timezone'))->format('d/m/Y H:i T')],
        'actionUrl' => $recoveryUrl, 'actionLabel' => __('mail.recovery_button')];
@endphp
@include('emails.mail-text', $payload)
