<?php

namespace App\Services\Import;

use InvalidArgumentException;

final class CsvImportLimits
{
    private function __construct(
        public readonly int $maxBytes,
        public readonly int $maxRows,
        public readonly int $ttlHours,
    ) {}

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $positive = static function (string $key, int $max) use ($config): int {
            $value = $config[$key] ?? null;
            if ((! is_int($value) && ! is_string($value))
                || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) === false) {
                throw new InvalidArgumentException("Invalid CSV import setting: {$key}.");
            }
            return (int) $value;
        };

        $ttlHours = $positive('preview_ttl_hours', 87600);
        if ($positive('staging_retention_hours', 87600) < $ttlHours) {
            throw new InvalidArgumentException('CSV staging retention cannot be shorter than preview TTL.');
        }

        return new self(
            $positive('max_file_kib', intdiv(PHP_INT_MAX, 1024)) * 1024,
            $positive('max_data_rows', 2147483647),
            $ttlHours,
        );
    }
}
