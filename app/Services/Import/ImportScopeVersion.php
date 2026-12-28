<?php

namespace App\Services\Import;

use App\Models\FinanceScope;
use App\Models\Project;

/** Captured while all affected scope rows are locked. */
final class ImportScopeVersion
{
    /** @return array<string, array{settings_version: int, business_timezone: string|null}> */
    public function capture(FinanceScope $scope, ?Project $project): array
    {
        $scopes = [$scope];
        if ($project !== null) {
            $scopes[] = FinanceScope::query()->findOrFail($scope->parent_scope_id);
        }
        $versions = [];
        foreach ($scopes as $item) {
            $versions[(string) $item->id] = [
                'settings_version' => (int) $item->settings_version,
                'business_timezone' => $item->business_timezone,
            ];
        }
        ksort($versions, SORT_NUMERIC);

        return $versions;
    }

    public function matches(mixed $snapshot, FinanceScope $scope, ?Project $project): bool
    {
        $current = $this->capture($scope, $project);
        if (! is_array($snapshot) || count($snapshot) !== count($current)) {
            return false;
        }
        foreach ($current as $id => $expected) {
            $stored = $snapshot[$id] ?? null;
            if (! is_array($stored) || count($stored) !== 2
                || ! array_key_exists('settings_version', $stored) || ! array_key_exists('business_timezone', $stored)
                || $stored['settings_version'] !== $expected['settings_version']
                || $stored['business_timezone'] !== $expected['business_timezone']) {
                return false;
            }
        }

        return true;
    }
}
