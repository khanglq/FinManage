{{ $title }}

{{ __('mail.greeting') }}

{{ $intro }}

@foreach ($details as $label => $value)
@if ($value){{ $label }}: {{ $value }}
@endif
@endforeach

{{ $actionLabel }}: {{ $actionUrl }}

{{ __('mail.security') }}

{{ __('mail.sent_by', ['owner' => config('finmanage.mail.owner_name', 'FinManage')]) }}
@if (config('finmanage.mail.owner_email')){{ __('mail.contact') }}: {{ config('finmanage.mail.owner_email') }}@endif
