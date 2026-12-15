@php
    $scope = $invitation->financeScope;
    $details = [
        __('mail.workspace') => $scope->name,
        __('mail.recipient') => $invitation->email,
        __('mail.inviter') => $invitation->invitedBy?->name,
        __('mail.scope_owner') => $scope->owner?->name,
        __('mail.role') => $invitation->role?->display_name ?? $invitation->role_key,
        __('mail.expires') => $invitation->expires_at?->copy()->timezone(config('finmanage.mail.timezone'))->format('d/m/Y H:i T'),
    ];
    $payload = ['title' => __('mail.'.$kind.'_subject', ['name' => $scope->name]), 'intro' => __('mail.'.$kind.'_intro'), 'details' => $details, 'actionUrl' => $inviteUrl, 'actionLabel' => __('mail.review_invitation')];
@endphp
@include('emails.layout', $payload)
