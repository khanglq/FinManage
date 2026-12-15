@php
    $changing = $purpose === 'change';
    $details = [__('mail.recipient') => $targetEmail, __('mail.expires') => $expiresAt?->copy()->timezone(config('finmanage.mail.timezone'))->format('d/m/Y H:i T')];
    $payload = ['title' => __($changing ? 'mail.change_subject' : 'mail.verify_subject'), 'intro' => __($changing ? 'mail.change_intro' : 'mail.verify_intro'), 'details' => $details, 'actionUrl' => $verificationUrl, 'actionLabel' => __($changing ? 'mail.change_button' : 'mail.verify_button')];
@endphp
@include('emails.mail-text', $payload)
