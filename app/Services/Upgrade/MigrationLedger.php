<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

/** Classifies a migration ledger without executing a migration or writing data. */
final class MigrationLedger
{
    /**
     * @param list<string> $available Migration filenames without .php
     * @param list<string> $applied Names from the existing migrations table
     * @return array{state: string, pending: list<string>, issues: list<string>}
     */
    public function inspect(array $available, array $applied, bool $hasUserTables): array
    {
        $issues = [];
        if ($available === [] || count(array_unique($available)) !== count($available)) {
            $issues[] = 'invalid_migration_files';
        }
        if (count(array_unique($applied)) !== count($applied)) {
            $issues[] = 'duplicate_migration_ledger';
        }
        if (array_diff($applied, $available) !== []) {
            $issues[] = 'migration_file_missing';
        }

        sort($available, SORT_STRING);
        $recorded = array_values(array_unique($applied));
        sort($recorded, SORT_STRING);
        $pending = array_values(array_diff($available, $recorded));

        if ($recorded === [] && $hasUserTables) {
            $issues[] = 'unrecognized_database';
        } elseif ($recorded !== [] && array_slice($available, 0, count($recorded)) !== $recorded) {
            $issues[] = 'non_contiguous_migration_history';
        }

        return [
            'state' => $issues !== [] ? 'blocked' : ($recorded === [] ? 'fresh' : ($pending === [] ? 'current' : 'upgrade')),
            'pending' => $pending,
            'issues' => $issues,
        ];
    }
}
