<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

/** Allows only migrations reviewed for the supported legacy upgrade path. */
final class MigrationSafetyPolicy
{
    /** @param array<string, string> $approved SHA-256 of each approved migration file */
    public function __construct(private readonly array $approved) {}

    public static function forV014(): self
    {
        return new self([
            '2026_12_23_000000_initialize_fresh_default_scope_timezone' => '23039b1f249eb4d9c5139671e7d84548e540f2dc7d211be2d01d22a9907949e2',
            '2026_12_23_000001_create_scope_time_anchors' => 'c7fc7c7dfae050d63a9cbecc1ee8159e8180a86ecf861b86812371fdf503966c',
            '2026_12_23_000002_add_anchor_history_revision' => '6b99cf7243771340d4a7eb0f3a7e9fa6cc67b9758b3670221ce2b75093afab2e',
            '2026_12_23_000003_add_scope_change_coordination' => 'fbf4e0f4cb931d18f6cbd3070c99ffba957d96ac0961c7b59c8bbc46b2c72d71',
            '2026_12_23_000004_add_period_key_v2' => '0ca4fed9d1c7a6a70ffddc49d1d7596acbcd32de963fccf79a9c52d7b5e4d8d4',
            '2026_12_23_000005_allow_planned_transaction_without_actual_date' => '4b733dbccef211caa1bc7446addb3d6b2641ec867f5cc578123ba78910b1648a',
            '2026_12_24_000001_add_global_settings_currency_catalog' => '20f900ea41c8bf48726d4f7341057880e86490c00aa54c5c5256177018c4779c',
            '2026_12_24_000002_add_scope_currency_code' => 'b71e420cfc1d96cf74a02878f0e630800335b4d988297cd17bca4416b5163f27',
            '2026_12_24_000003_add_team_settlement_currency_basis' => 'ced4d743c7787df1b5f98208b69668d84ddd574ecf375877f89d1d8421eb2e5e',
            '2026_12_24_000004_allow_absent_settlement_zero_leg' => 'f3c4a6d332467c310e33bf0ff5c88205c5012c0abeb6782ecc6948f935ec1506',
            '2026_12_25_000001_add_team_split_currency_basis' => 'd461c07047e7e52eed82828ab181580569970c4d987651f03421da4caa98e59e',
            '2026_12_25_000002_version_team_split_currency_history' => '17f69679ba41f56096acc99808185d5af6c18881983f823165d192dbe69195cb',
            '2026_12_25_000003_create_team_settlement_manual_rates' => 'f2f01c75c9c9658d65d97f9b4548f2d6106a6e25d2a29b422888442c7f073477',
            '2026_12_25_000004_add_manual_settlement_components' => '7d0147ee6223000ad745faab3978544c9033dfc9837fec8280067b2df90cce52',
            '2026_12_25_000005_add_organization_profile_permission' => '6a16182d352b2dc557235c62147e678a9d129b5a045aaa863bf5558a14ffe53c',
            '2026_12_26_000001_add_team_owner_report_export_permission' => '5dc9dc386bbc58cedfff30dc2178edfa0fe45c3bf82cd169bf353816258aa3e4',
            '2026_12_26_010000_create_scope_creation_requests' => '1dee92a46e8b4ce3ca7f7fcd5ca8710c5ac7998e27030224cf545b2ba9115f50',
        ]);
    }

    /** @param list<string> $pending @param array<string, string> $hashes @return list<string> */
    public function issues(array $pending, array $hashes): array
    {
        $issues = [];
        foreach ($pending as $name) {
            if (! isset($this->approved[$name])) {
                $issues[] = 'unreviewed_pending_migration';
            } elseif (! isset($hashes[$name]) || ! hash_equals($this->approved[$name], $hashes[$name])) {
                $issues[] = 'pending_migration_content_changed';
            }
        }

        return array_values(array_unique($issues));
    }
}
