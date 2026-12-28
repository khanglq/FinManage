<?php

$profilePath = env('FINMANAGE_OPERATIONAL_PROFILE');
$profile = null;
$identityRates = [
    'registration_rate_per_minute' => env('FINMANAGE_REGISTRATION_RATE_PER_MINUTE', 6),
    'verification_send_rate_per_minute' => env('FINMANAGE_VERIFICATION_SEND_RATE_PER_MINUTE', 6),
    'verification_view_rate_per_minute' => env('FINMANAGE_VERIFICATION_VIEW_RATE_PER_MINUTE', 30),
    'verification_confirm_rate_per_minute' => env('FINMANAGE_VERIFICATION_CONFIRM_RATE_PER_MINUTE', 10),
    'login_rate_per_minute' => env('FINMANAGE_LOGIN_RATE_PER_MINUTE', 10),
    'invitation_view_rate_per_minute' => env('FINMANAGE_INVITATION_VIEW_RATE_PER_MINUTE', 30),
    'invitation_action_rate_per_minute' => env('FINMANAGE_INVITATION_ACTION_RATE_PER_MINUTE', 10),
    'password_recovery_rate_per_minute' => env('FINMANAGE_PASSWORD_RECOVERY_RATE_PER_MINUTE', 6),
];
foreach ($identityRates as $key => $value) {
    if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]) === false) {
        throw new RuntimeException("Invalid identity rate setting: {$key}.");
    }
}
if (is_string($profilePath) && $profilePath !== '') {
    if (! is_file($profilePath) || ! is_readable($profilePath)) {
        throw new RuntimeException('FinManage operational profile is missing or unreadable.');
    }
    try {
        $profile = json_decode(file_get_contents($profilePath), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('FinManage operational profile contains invalid JSON.', previous: $exception);
    }
    $ttl = $profile['invitation']['ttl_hours'] ?? null;
    $retries = $profile['mail']['max_retries_after_first_attempt'] ?? null;
    if (($profile['version'] ?? null) !== '1.1.0' || ! is_int($ttl) || $ttl < 1 || ! is_int($retries) || $retries < 0 || $retries > 100) {
        throw new RuntimeException('FinManage operational profile has invalid invitation or mail settings.');
    }
}

$receiptMaxFileKib = $profile === null
    ? env('FINMANAGE_RECEIPT_MAX_FILE_KIB', 5120)
    : ($profile['receipts']['max_file_kib'] ?? null);
$receiptAllowedTypes = $profile === null
    ? array_map('trim', explode(',', (string) env('FINMANAGE_RECEIPT_ALLOWED_TYPES', 'image/jpeg,image/png,application/pdf')))
    : ($profile['receipts']['allowed_types'] ?? null);
$supportedReceiptTypes = ['image/jpeg', 'image/png', 'application/pdf'];
if (($profile !== null && ! is_int($receiptMaxFileKib))
    || (! is_int($receiptMaxFileKib) && ! is_string($receiptMaxFileKib))
    || filter_var($receiptMaxFileKib, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
    || ! is_array($receiptAllowedTypes) || $receiptAllowedTypes === []
    || array_filter($receiptAllowedTypes, fn ($type) => ! is_string($type) || ! in_array($type, $supportedReceiptTypes, true)) !== []) {
    throw new RuntimeException('Invalid FinManage receipt configuration.');
}

return [
    'business_timezone_default' => env('FINMANAGE_DEFAULT_BUSINESS_TIMEZONE', 'Asia/Ho_Chi_Minh'),
    'timezone_change_enabled' => env('FINMANAGE_TIMEZONE_CHANGE_ENABLED', false),
    'currency_change_enabled' => env('FINMANAGE_CURRENCY_CHANGE_ENABLED', false),
    'fresh_period_schema_v2' => env('FINMANAGE_FRESH_PERIOD_SCHEMA_V2', false),
    'vite_build_directory' => env('FINMANAGE_VITE_BUILD_DIRECTORY', 'build'),
    'currency' => env('APPCONFIG_DEFAULT_CURRENCY', 'VND'),
    'amount_decimals' => (int) env('APPCONFIG_CURRENCY_DECIMALS', 3),
    'import_csv' => [
        'max_file_kib' => $profile === null ? env('FINMANAGE_IMPORT_MAX_FILE_KIB', 5120) : ($profile['import_csv']['max_file_kib'] ?? null),
        'max_data_rows' => $profile === null ? env('FINMANAGE_IMPORT_MAX_DATA_ROWS', 1000) : ($profile['import_csv']['max_data_rows'] ?? null),
        'preview_ttl_hours' => $profile === null ? env('FINMANAGE_IMPORT_PREVIEW_TTL_HOURS', 24) : ($profile['import_csv']['preview_ttl_hours'] ?? null),
        'staging_retention_hours' => $profile === null ? env('FINMANAGE_STAGING_RETENTION_HOURS', 48) : ($profile['staging']['uncommitted_retention_hours'] ?? null),
    ],
    'receipts' => [
        'max_file_kib' => (int) $receiptMaxFileKib,
        'allowed_types' => array_values(array_unique($receiptAllowedTypes)),
    ],
    'invitation' => [
        'ttl_hours' => $profile === null ? env('FINMANAGE_INVITATION_TTL_HOURS', 168) : $ttl,
    ],
    'identity' => [
        'transaction_attempts' => env('FINMANAGE_IDENTITY_TRANSACTION_ATTEMPTS', 5),
        'verification_ttl_minutes' => env('FINMANAGE_EMAIL_VERIFICATION_TTL_MINUTES', 60),
        'verification_resend_seconds' => env('FINMANAGE_EMAIL_VERIFICATION_RESEND_SECONDS', 60),
        'password_recovery_ttl_minutes' => env('FINMANAGE_PASSWORD_RECOVERY_TTL_MINUTES', 60),
        'password_recovery_resend_seconds' => env('FINMANAGE_PASSWORD_RECOVERY_RESEND_SECONDS', 60),
        ...$identityRates,
    ],
    'organization_lifecycle_enabled' => (bool) env('FINMANAGE_ORGANIZATION_LIFECYCLE_ENABLED', true),
    'team_lifecycle_enabled' => (bool) env('FINMANAGE_TEAM_LIFECYCLE_ENABLED', false),
    'mail' => [
        'owner_name' => env('FINMANAGE_MAIL_OWNER_NAME', 'FinManage'),
        'owner_email' => env('FINMANAGE_MAIL_OWNER_EMAIL'),
        'timezone' => env('FINMANAGE_MAIL_TIMEZONE', config('app.timezone')),
        'max_retries_after_first_attempt' => $profile === null ? env('FINMANAGE_MAIL_MAX_RETRIES_AFTER_FIRST_ATTEMPT', 3) : $retries,
        'delivery_lease_seconds' => env('FINMANAGE_MAIL_DELIVERY_LEASE_SECONDS', 120),
        'delivery_batch_size' => env('FINMANAGE_MAIL_DELIVERY_BATCH_SIZE', 100),
    ],
];
