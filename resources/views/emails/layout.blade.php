<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $title }}</title></head>
<body style="margin:0;padding:0;background:#f3f6f9;color:#212529;font-family:Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f6f9;"><tr><td align="center" style="padding:32px 12px;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border:1px solid #dce2e8;border-radius:8px;">
<tr><td style="padding:26px 32px;background:#33416e;color:#ffffff;font-size:19px;font-weight:bold;letter-spacing:0.2px;">FinManage</td></tr>
<tr><td style="padding:32px;font-size:15px;line-height:1.6;">
<h1 style="margin:0 0 20px;font-size:23px;line-height:1.3;color:#212529;">{{ $title }}</h1>
<p style="margin:0 0 12px;">{{ __('mail.greeting') }}</p><p style="margin:0 0 24px;">{{ $intro }}</p>
@if (count(array_filter($details)))
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 24px;border-collapse:collapse;">
@foreach ($details as $label => $value)
@if ($value)<tr><td style="padding:8px 12px;border-bottom:1px solid #e3e8ef;color:#465368;vertical-align:top;width:38%;">{{ $label }}</td><td style="padding:8px 12px;border-bottom:1px solid #e3e8ef;font-weight:bold;overflow-wrap:anywhere;">{{ $value }}</td></tr>@endif
@endforeach
</table>
@endif
<p style="margin:0 0 24px;"><a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 22px;border-radius:6px;background:#405189;color:#ffffff;text-decoration:none;font-weight:bold;">{{ $actionLabel }}</a></p>
<p style="margin:0 0 16px;color:#465368;font-size:14px;">{{ __('mail.security') }}</p>
<p style="margin:0;color:#465368;font-size:13px;">{{ __('mail.link_help') }}<br><a href="{{ $actionUrl }}" style="color:#33416e;overflow-wrap:anywhere;word-break:break-all;">{{ $actionUrl }}</a></p>
</td></tr>
<tr><td style="padding:20px 32px;border-top:1px solid #e3e8ef;color:#465368;font-size:13px;line-height:1.5;">{{ __('mail.sent_by', ['owner' => config('finmanage.mail.owner_name', 'FinManage')]) }}@if (config('finmanage.mail.owner_email'))<br><a href="mailto:{{ config('finmanage.mail.owner_email') }}" style="color:#33416e;">{{ __('mail.contact') }}: {{ config('finmanage.mail.owner_email') }}</a>@endif</td></tr>
</table></td></tr></table>
</body></html>
