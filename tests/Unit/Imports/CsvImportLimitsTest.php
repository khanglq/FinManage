<?php

namespace Tests\Unit\Imports;

use App\Services\Import\CsvImportLimits;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CsvImportLimitsTest extends TestCase
{
    public function test_converts_configured_kibibytes_and_preserves_ttl_and_row_limit(): void
    {
        $limits = CsvImportLimits::fromConfig(['max_file_kib' => 5120, 'max_data_rows' => 2, 'preview_ttl_hours' => 24, 'staging_retention_hours' => 48]);
        self::assertSame(5242880, $limits->maxBytes);
        self::assertSame(2, $limits->maxRows);
        self::assertSame(24, $limits->ttlHours);
    }

    public function test_rejects_missing_or_non_positive_limits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CsvImportLimits::fromConfig(['max_file_kib' => 5120, 'max_data_rows' => 0, 'preview_ttl_hours' => 24, 'staging_retention_hours' => 48]);
    }

    public function test_rejects_staging_retention_shorter_than_preview_lifetime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CsvImportLimits::fromConfig(['max_file_kib' => 5120, 'max_data_rows' => 2, 'preview_ttl_hours' => 24, 'staging_retention_hours' => 23]);
    }
}
