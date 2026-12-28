<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementService;
use App\Services\Teams\TeamTransactionSplitService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamSettlementPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_settlement_http_resolves_midnight_with_management_permission(): void
    {
        [$owner, $team] = $this->fixture();
        $team->update(['business_timezone' => 'America/Havana']);
        $base = '/teams/'.$team->code.'/settlements';
        $query = ['date' => '2020-11-01', 'time' => '00:00:00', 'scope_settings_version' => 0];
        $this->actingAs($owner)->getJson($base.'/date-resolution?'.http_build_query($query))->assertOk()->assertJsonCount(2, 'candidates');
        $this->getJson($base.'/date-resolution?'.http_build_query([...$query, 'scope_settings_version' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $input = ['period_start' => '2020-11-01', 'period_end' => '2020-11-02', 'scope_settings_version' => 0];
        $preview = $this->getJson($base.'/preview?'.http_build_query($input))->assertOk()->json();
        $this->post($base.'/close', ['period_start' => $input['period_start'], 'period_end' => $input['period_end'],
            'expected_preview' => $preview['token']])->assertRedirect()->assertSessionHasNoErrors();
        $batch = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_settlement_batch', 'entity_id' => $batch->id,
            'field_key' => 'period_start', 'source_kind' => 'auto_local', 'instant_utc' => '2020-11-01 04:00:00.000000', 'origin_offset_seconds' => -14400]);
        $this->actingAs(User::factory()->create())->getJson($base.'/date-resolution?'.http_build_query($query))->assertNotFound();
    }

    public function test_stale_settlement_form_cannot_generate_a_fresh_preview(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $this->expense($owner, $team, $account, $leaf, 'Expense', '100', '2026-11-05');
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['settings_version' => 1]);
        $url = "/teams/{$team->code}/settlements/preview?period_start=2026-11-01&period_end=2026-11-30&scope_settings_version=";
        $this->actingAs($owner)->getJson($url.'0')->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs($owner)->getJson($url.'1')->assertOk()->assertJsonPath('total', '100.000');
        $this->assertSame(0, $team->teamSettlementBatches()->count());
    }

    public function test_changed_preview_blocks_close_without_creating_a_batch(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $this->expense($owner, $team, $account, $leaf, 'First', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $this->assertSame('100.000', $preview['total']);
        $this->expense($owner, $team, $account, $leaf, 'Added later', '50', '2026-11-20');
        try {
            $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
            $this->fail('A changed preview must not close the period.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        $this->assertSame(2, $team->teamTransactionSplits()->where('status', 'pending')->count());
        $updated = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $this->assertSame('150.000', $updated['total']);
        $this->assertCount(2, $updated['items']);
    }

    public function test_close_replays_same_preview_and_carries_late_backdated_expense(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $firstExpense = $this->expense($owner, $team, $account, $leaf, 'First', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $batch = $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        $again = $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        $this->assertSame($batch->id, $again->id);
        $this->assertSame('VND', $batch->currency);
        $this->assertSame('100.000', $batch->memberSettlements()->sole()->amount_due);
        $this->assertSame('included', $firstExpense->teamSplits()->sole()->status);
        $this->actingAs($owner)->get("/teams/{$team->code}/settlements")
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('settlements.0.visible_splits.0.transaction_name', 'First')
            ->where('settlements.0.batch.currency', 'VND')
            ->has('settlements.0.batch.closed_at'));

        $late = $this->expense($owner, $team, $account, $leaf, 'Late', '50', '2026-11-12');
        $next = $service->preview($team, '2026-12-01', '2026-12-31', $owner);
        $this->assertSame('50.000', $next['total']);
        $this->assertSame([$late->id], array_column($next['items'], 'transaction_id'));
        $nextBatch = $service->closeBatch($team, '2026-12-01', '2026-12-31', $owner, $next['token']);
        $this->assertSame('50.000', $nextBatch->memberSettlements()->sole()->amount_due);
        $this->assertSame('100.000', $batch->memberSettlements()->sole()->amount_due);
        $this->assertSame(2, $team->teamSettlementBatches()->count());
    }

    public function test_waiving_split_after_preview_invalidates_the_preview(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $expense = $this->expense($owner, $team, $account, $leaf, 'First', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        app(TeamTransactionSplitService::class)->waive($expense->teamSplits()->sole(), $owner);
        try {
            $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
            $this->fail('A waived split must invalidate the preview.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        $this->assertSame('waived', $expense->teamSplits()->sole()->status);
    }

    public function test_overlap_and_untrusted_token_are_rejected(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $this->expense($owner, $team, $account, $leaf, 'First', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        try {
            $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, 'invalid-token');
            $this->fail('A forged preview token must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        try {
            $service->closeBatch($team, '2026-11-01', '2026-12-01', $owner, $preview['token']);
            $this->fail('A preview token must be bound to its original period.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        try {
            $service->preview($team, '2026-11-15', '2026-12-15', $owner);
            $this->fail('Overlapping periods must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('period_start', $error->errors());
        }
        $this->assertSame(1, $team->teamSettlementBatches()->count());
    }

    public function test_manager_without_category_access_cannot_preview_or_see_other_members_debt(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $manager = User::factory()->create(['status' => 'active']);
        $scopes = app(TeamScopeService::class);
        $scopes->addAcceptedMember($team, $manager);
        $scopes->roleForKey($team, 'team-member')->givePermissionTo(['teams.settlements.manage', 'teams.settlements.view']);
        $this->expense($owner, $team, $account, $leaf, 'Hidden closed', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        $this->expense($owner, $team, $account, $leaf, 'Hidden pending', '50', '2026-12-05');

        try {
            $service->preview($team, '2026-12-01', '2026-12-31', $manager);
            $this->fail('A manager without category access must not preview hidden allocations.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $orphanBatch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-10-01',
            'period_end' => '2026-10-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        TeamMemberSettlement::create(['batch_id' => $orphanBatch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '9999', 'amount_paid' => '0', 'status' => 'open']);
        $this->actingAs($manager)->get("/teams/{$team->code}/settlements")
            ->assertOk()->assertInertia(fn ($page) => $page->has('settlements', 0)->has('pending_splits', 0));
    }

    public function test_usd_team_closes_with_cent_precision(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture('USD');
        $this->expense($owner, $team, $account, $leaf, 'USD cents', '1.01', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $this->assertSame('USD', $preview['currency']);
        $this->assertSame('1.010', $preview['total']);
        $batch = $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        $this->assertSame('USD', $batch->currency);
        $this->assertSame('1.010', $batch->memberSettlements()->sole()->amount_due);
    }

    public function test_member_leaving_after_allocation_does_not_erase_their_obligation(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $member = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $expense = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Former member', 'amount' => '100', 'transaction_date' => '2026-11-05']);
        app(TeamTransactionSplitService::class)->replaceSplits($expense, ['enabled' => true, 'mode' => 'equal',
            'participant_ids' => [$member->id]], $owner);
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $member->id)->update(['status' => 'left']);
        $batch = $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        $debt = $batch->memberSettlements()->sole();
        $this->assertSame($member->id, $debt->member_user_id);
        $this->assertSame('100.000', $debt->amount_due);
        $this->assertSame('included', $expense->teamSplits()->sole()->status);
    }

    public function test_manager_who_leaves_after_preview_cannot_close_period(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $manager = User::factory()->create(['status' => 'active']);
        $scopes = app(TeamScopeService::class);
        $scopes->addAcceptedMember($team, $manager);
        $role = $scopes->roleForKey($team, 'team-member');
        $role->givePermissionTo('teams.settlements.manage');
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $leaf->category_id]);
        $this->expense($owner, $team, $account, $leaf, 'Owner expense', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $manager);
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $manager->id)->update(['status' => 'left']);
        try {
            $service->closeBatch($team, '2026-11-01', '2026-11-30', $manager, $preview['token']);
            $this->fail('A former member must not close the Team period.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('actor', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        $this->assertSame('pending', $team->teamTransactionSplits()->sole()->status);
    }

    public function test_period_cannot_skip_an_older_allocation_that_was_already_pending(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $expense = $this->expense($owner, $team, $account, $leaf, 'Earlier expense', '100', '2026-11-05');
        $service = app(TeamSettlementService::class);
        try {
            $service->preview($team, '2026-12-01', '2026-12-31', $owner);
            $this->fail('A period must not strand an older pending allocation.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('period_start', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        $this->assertSame('pending', $expense->teamSplits()->sole()->status);
        $preview = $service->preview($team, '2026-11-01', '2026-12-31', $owner);
        $this->assertSame('100.000', $preview['total']);
    }

    public function test_next_period_cannot_skip_a_preexisting_future_allocation(): void
    {
        [$owner, $team, $account, $leaf] = $this->fixture();
        $this->expense($owner, $team, $account, $leaf, 'November', '100', '2026-11-05');
        $future = $this->expense($owner, $team, $account, $leaf, 'December', '50', '2026-12-05');
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-11-01', '2026-11-30', $owner);
        $service->closeBatch($team, '2026-11-01', '2026-11-30', $owner, $preview['token']);
        try {
            $service->preview($team, '2027-01-01', '2027-01-31', $owner);
            $this->fail('A later period must not skip the allocation pending before the prior cutoff.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('period_start', $error->errors());
        }
        $this->assertSame('pending', $future->teamSplits()->sole()->status);
        $december = $service->preview($team, '2026-12-01', '2026-12-31', $owner);
        $this->assertSame([$future->id], array_column($december['items'], 'transaction_id'));
        $this->assertSame('50.000', $december['total']);
    }

    private function fixture(string $currency = 'VND'): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Preview', 'currency' => $currency]);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => $currency, 'currency' => $currency, 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id,
            'name' => 'Expense', 'depth' => 1, 'path' => '/preview/']);

        return [$owner, $team, $account, $leaf];
    }

    private function expense(User $owner, FinanceScope $team, Account $account, SubCategory $leaf, string $name, string $amount, string $date): Transaction
    {
        $expense = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => $name, 'amount' => $amount, 'transaction_date' => $date]);
        app(TeamTransactionSplitService::class)->replaceSplits($expense, ['enabled' => true, 'mode' => 'equal',
            'participant_ids' => [$owner->id]], $owner);

        return $expense;
    }
}
