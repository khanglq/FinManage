<?php

namespace Tests\Feature\Teams;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TeamContributionSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_contribution_schema_exists(): void
    {
        $this->assertTrue(Schema::hasColumns('finance_operations', [
            'type',
            'status',
            'reference',
            'idempotency_key',
            'initiated_by_user_id',
            'confirmed_by_user_id',
            'rejected_by_user_id',
            'occurred_at',
            'confirmed_at',
            'rejected_at',
            'rejection_reason',
        ]));

        $this->assertTrue(Schema::hasColumns('finance_operation_transactions', [
            'finance_operation_id',
            'transaction_id',
            'role',
        ]));

        $this->assertTrue(Schema::hasColumns('team_contributions', [
            'finance_operation_id',
            'finance_scope_id',
            'contributor_user_id',
            'entry_mode',
            'amount',
            'contributed_at',
        ]));

        $this->assertTrue(Schema::hasColumns('team_finance_settings', [
            'finance_scope_id',
            'default_contribution_account_id',
            'default_contribution_sub_category_id',
            'updated_by_user_id',
        ]));
    }
}
