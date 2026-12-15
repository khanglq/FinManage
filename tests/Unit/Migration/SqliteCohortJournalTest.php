<?php

namespace Tests\Unit\Migration;

use PHPUnit\Framework\TestCase;

class SqliteCohortJournalTest extends TestCase
{
    public function test_obsolete_sqlite_cohort_classes_are_not_available(): void
    {
        $this->assertFalse(class_exists('App\\Services\\Migration\\SqliteCohortJournal'));
        $this->assertFalse(class_exists('App\\Services\\Migration\\SqliteCohortVerifier'));
        $this->assertFalse(class_exists('App\\Http\\Middleware\\EnforceSqliteCohortWriter'));
    }
}
