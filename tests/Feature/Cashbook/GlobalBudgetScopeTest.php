<?php

namespace Tests\Feature\Cashbook;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Account;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalBudgetScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_budget_form_rejects_stale_scope_settings_version(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Stale category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Stale leaf']);
        $budget = Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '500']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '600', 'currency_snapshot' => 'VND'];
        $this->actingAs($owner)->postJson('/personal/finance/budgets', [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson('/personal/finance/budgets/'.$budget->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('500.000', $budget->fresh()->amount);
        $this->putJson('/personal/finance/budgets/'.$budget->id, [...$payload, 'scope_settings_version' => 1])->assertRedirect();
        $this->assertSame('600.000', $budget->fresh()->amount);
    }

    public function test_personal_budget_store_reuses_a_projected_period_in_the_same_month(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Los_Angeles']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Projected category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Projected leaf']);
        $source = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-01', 'Asia/Ho_Chi_Minh');
        $budget = Budget::createWithDateAnchor('period_start', $source, ['finance_scope_id' => $scope->id,
            'created_by_user_id' => $owner->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '500']);
        \Illuminate\Support\Facades\DB::table('budgets')->where('id', $budget->id)->update(['scope_key' => 'stale-personal-key']);
        $anchor = \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first();

        $this->actingAs($owner)->post('/personal/finance/budgets', ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '600', 'currency_snapshot' => 'VND'])->assertSessionHasNoErrors();

        $this->assertSame(1, Budget::where('finance_scope_id', $scope->id)->where('sub_category_id', $leaf->id)->count());
        $this->assertSame('600.000', $budget->fresh()->amount);
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchor, \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
    }

    public function test_organization_budget_rejects_a_projected_period_in_the_same_month(): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->update(['business_timezone' => 'America/Los_Angeles']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Projected org category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Projected org leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $source = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-01', 'Asia/Ho_Chi_Minh');
        $budget = Budget::createWithDateAnchor('period_start', $source, ['finance_scope_id' => $scope->id,
            'created_by_user_id' => $actor->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '500']);
        $other = Budget::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id,
            'sub_category_id' => $leaf->id, 'period_start' => '2026-12-01', 'amount' => '400']);
        \Illuminate\Support\Facades\DB::table('budgets')->where('id', $budget->id)->update(['scope_key' => 'stale-org-key']);

        $this->actingAs($actor)->post('/organizations/default-organization/budgets', ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '600'])->assertSessionHasErrors('sub_category_id');
        $this->put('/organizations/default-organization/budgets/'.$other->id, ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '600'])->assertSessionHasErrors('sub_category_id');
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-01', $other->fresh()->period_start->toDateString());
    }

    public function test_organization_budget_resolves_repeated_midnight_for_normalized_month(): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->update(['business_timezone' => 'America/Havana']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'DST org expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'DST org leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $base = '/organizations/default-organization/budgets';
        $this->actingAs($actor)->getJson($base.'/date-resolution?date=2020-11-01&time=00%3A00%3A00&scope_settings_version=0')
            ->assertOk()->assertJsonCount(2, 'candidates');
        $this->getJson($base.'/date-resolution?date=2020-11-01&time=00%3A00%3A00&scope_settings_version=1')
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs(User::factory()->create())->getJson($base.'/date-resolution?date=2020-11-01&time=00%3A00%3A00&scope_settings_version=0')
            ->assertNotFound();
        $this->actingAs($actor);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2020-11-15', 'amount' => '500',
            'currency_snapshot' => 'VND', 'scope_settings_version' => 0,
            'date_resolutions' => ['period_start' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $invalid = $payload;
        $invalid['date_resolutions']['period_start']['offset_seconds'] = 0;
        $this->postJson($base, $invalid)->assertUnprocessable()->assertJsonValidationErrors('period_start');
        $this->assertDatabaseMissing('budgets', ['finance_scope_id' => $scope->id]);
        $this->postJson($base, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $budget = Budget::query()->where('finance_scope_id', $scope->id)->firstOrFail();
        $this->assertSame('2020-11-01', $budget->period_start->toDateString());
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'budget',
            'entity_id' => $budget->id, 'field_key' => 'period_start', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -18000, 'instant_utc' => '2020-11-01 05:00:00.000000']);
        $this->putJson($base.'/'.$budget->id, [...$payload, 'period_start' => '2020-11-01', 'amount' => '600'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_resolution');
        $this->assertSame('500.000', $budget->fresh()->amount);
    }

    public function test_personal_budget_resolves_repeated_midnight_for_normalized_month(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Havana']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'DST expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'DST leaf']);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2020-11-15', 'amount' => '500',
            'currency_snapshot' => 'VND', 'scope_settings_version' => 0,
            'date_resolutions' => ['period_start' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];

        $invalid = $payload;
        $invalid['date_resolutions']['period_start']['offset_seconds'] = 0;
        $this->actingAs($owner)->postJson('/personal/finance/budgets', $invalid)->assertUnprocessable()->assertJsonValidationErrors('period_start');
        $this->assertDatabaseMissing('budgets', ['finance_scope_id' => $scope->id]);
        $this->postJson('/personal/finance/budgets', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $budget = Budget::query()->where('finance_scope_id', $scope->id)->firstOrFail();
        $this->assertSame('2020-11-01', $budget->period_start->toDateString());
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $scope->id, 'entity_type' => 'budget',
            'entity_id' => $budget->id, 'field_key' => 'period_start', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -18000, 'instant_utc' => '2020-11-01 05:00:00.000000']);
        $this->putJson('/personal/finance/budgets/'.$budget->id, [...$payload, 'period_start' => '2020-11-01', 'amount' => '600'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_resolution');
        $this->assertSame('500.000', $budget->fresh()->amount);
    }

    public function test_personal_budget_amount_edit_preserves_projected_date_and_anchor(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['business_timezone' => 'America/Los_Angeles']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Projected expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Projected leaf']);
        $source = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-01', 'Asia/Ho_Chi_Minh');
        $budget = Budget::createWithDateAnchor('period_start', $source, ['created_by_user_id' => $owner->id,
            'finance_scope_id' => $scope->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '500']);
        $anchor = \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first();

        $this->actingAs($owner)->put('/personal/finance/budgets/'.$budget->id, ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-30', 'amount' => '600', 'currency_snapshot' => 'VND'])->assertSessionHasNoErrors();

        $this->assertSame('600.000', $budget->fresh()->amount);
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchor, \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
    }

    public function test_organization_budget_amount_edit_preserves_projected_date_and_anchor(): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->update(['business_timezone' => 'America/Los_Angeles']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Projected organization expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Projected organization leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $source = \App\Services\Scopes\LocalDateAnchor::fromDate('2026-12-01', 'Asia/Ho_Chi_Minh');
        $budget = Budget::createWithDateAnchor('period_start', $source, ['created_by_user_id' => $actor->id,
            'finance_scope_id' => $scope->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-30', 'amount' => '500']);
        $anchor = \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first();

        $this->actingAs($actor)->put('/organizations/default-organization/budgets/'.$budget->id, ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-30', 'amount' => '600', 'currency_snapshot' => 'VND'])->assertSessionHasNoErrors();

        $this->assertSame('600.000', $budget->fresh()->amount);
        $this->assertSame('2026-11-30', $budget->fresh()->period_start->toDateString());
        $this->assertEquals($anchor, \Illuminate\Support\Facades\DB::table('scope_time_anchors')->where('entity_type', 'budget')->where('entity_id', $budget->id)->first());
    }

    public function test_inactive_global_budget_category_cannot_be_newly_assigned_but_existing_can_be_kept(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Archived expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Archived leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $budget = Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $actor->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '500', 'is_active' => true]);
        $leaf->update(['is_active' => false]);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '500'];
        $this->actingAs($actor)->post('/organizations/default-organization/budgets', [...$payload, 'period_start' => '2026-12-01'])->assertSessionHasErrors('sub_category_id');
        $this->put('/organizations/default-organization/budgets/'.$budget->id, $payload)->assertSessionHasNoErrors();
        $leaf->update(['is_active' => true]);
        $category->update(['is_active' => false]);
        $this->post('/organizations/default-organization/budgets', [...$payload, 'period_start' => '2026-12-01'])->assertSessionHasErrors('sub_category_id');
        $this->put('/organizations/default-organization/budgets/'.$budget->id, $payload)->assertSessionHasNoErrors();
    }

    public function test_budget_used_counts_only_settled_expense_through_the_last_day(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Shared expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Shared leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $actor->id, 'name' => 'Global wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $actor->id, 'sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '500', 'is_active' => true]);
        foreach ([['settled', '2026-11-30', '100'], ['pending', '2026-11-29', '30'], ['settled', '2026-12-01', '50']] as [$status, $date, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $actor->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => $status,
                'name' => 'Budget test', 'amount' => $amount, 'transaction_date' => $date]);
        }
        $this->actingAs($actor)->get('/organizations/default-organization/budgets')->assertOk()->assertInertia(
            fn (\Inertia\Testing\AssertableInertia $page) => $page->where('budgets.0.used', '100.000')
                ->where('budgets.0.remaining', '400.000')
        );
    }

    public function test_personal_budget_ignores_unsettled_expenses(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $category = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Personal expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Wallet', 'currency' => 'VND']);
        Budget::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '500', 'is_active' => true]);
        foreach ([['settled', '100'], ['pending_confirmation', '30'], ['rejected', '50']] as [$status, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => $status, 'name' => 'Expense', 'amount' => $amount, 'transaction_date' => '2026-11-30']);
        }
        $this->actingAs($owner)->get('/personal/finance/budgets')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('budgets.0.used', '100.000')->where('budgets.0.remaining', '400.000'));
    }

    public function test_personal_budget_does_not_combine_different_or_unknown_currencies(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $category = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $scope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'USD Wallet', 'currency' => 'USD']);
        $budget = \Tests\Support\LegacyCurrencyFixture::budget(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'currency_snapshot' => 'VND', 'amount' => '500', 'is_active' => true]);
        \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'account_id' => $usd->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'USD expense', 'amount' => '100', 'transaction_date' => '2026-11-30']);
        $this->actingAs($owner)->get('/personal/finance/budgets')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('budgets.0.currency', 'VND')->where('budgets.0.used', null)->where('budgets.0.remaining', null)->where('budgets.0.progress_available', false));
        $this->assertSame('VND', $budget->fresh()->currency_snapshot);
    }

    public function test_personal_budget_currency_is_recorded_and_cannot_be_silently_changed(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $category = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '500', 'currency_snapshot' => 'USD'];
        $this->actingAs($owner)->post('/personal/finance/budgets', $payload)->assertSessionHasNoErrors();
        $budget = Budget::where('finance_scope_id', $scope->id)->firstOrFail();
        $this->assertSame('USD', $budget->currency_snapshot);
        $this->put('/personal/finance/budgets/'.$budget->id, [...$payload, 'currency_snapshot' => 'VND'])->assertSessionHasErrors('currency_snapshot');
        $this->assertSame('USD', $budget->fresh()->currency_snapshot);
    }

    public function test_budget_rejects_amounts_smaller_than_currency_precision(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $category = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $payload = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '1.001', 'currency_snapshot' => 'VND'];
        $this->actingAs($owner)->post('/personal/finance/budgets', $payload)->assertSessionHasErrors('amount');
        $scope->update(['currency_code' => 'USD']);
        $this->post('/personal/finance/budgets', [...$payload, 'currency_snapshot' => 'USD'])->assertSessionHasErrors('amount');
        $this->post('/personal/finance/budgets', [...$payload, 'currency_snapshot' => 'USD', 'amount' => '1.01'])->assertSessionHasNoErrors();
    }

    public function test_personal_budget_does_not_assign_archived_or_income_categories_but_can_keep_existing(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $expense = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $income = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'name' => 'Income', 'type' => 'income', 'is_active' => true]);
        $old = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $expense->id, 'name' => 'Old', 'is_active' => false]);
        $incomeLeaf = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'category_id' => $income->id, 'name' => 'Salary', 'is_active' => true]);
        $budget = Budget::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'sub_category_id' => $old->id, 'period_start' => '2026-11-01', 'amount' => '500']);
        $payload = ['sub_category_id' => $old->id, 'period_start' => '2026-11-01', 'amount' => '600', 'currency_snapshot' => 'VND'];
        $this->actingAs($owner)->get('/personal/finance/budgets')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('sub_categories', 0));
        $this->post('/personal/finance/budgets', [...$payload, 'period_start' => '2026-12-01'])->assertSessionHasErrors('sub_category_id');
        $this->post('/personal/finance/budgets', [...$payload, 'sub_category_id' => $incomeLeaf->id])->assertSessionHasErrors('sub_category_id');
        $this->put('/personal/finance/budgets/'.$budget->id, $payload)->assertSessionHasNoErrors();
        $this->assertSame('600.000', $budget->fresh()->amount);
        $old->delete();
        $expense->delete();
        $this->put('/personal/finance/budgets/'.$budget->id, [...$payload, 'amount' => '700'])->assertSessionHasNoErrors();
        $this->assertSame('700.000', $budget->fresh()->amount);
    }

    public function test_organization_budget_routes_reject_personal_budget_and_allow_independent_budget(): void
    {
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Shared category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Shared leaf']);
        $actor = $this->authorizeAsAdmin(User::factory()->create());
        $this->grantOrganizationBudget($actor, $leaf);
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $personalCategory = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Personal category', 'type' => 'expense']);
        $personalLeaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $personalCategory->id, 'name' => 'Personal leaf']);
        $budget = Budget::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'sub_category_id' => $personalLeaf->id, 'period_start' => '2026-11-01', 'amount' => '100', 'is_active' => true]);
        $this->actingAs($actor)->put('/organizations/default-organization/budgets/'.$budget->id, ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '200'])->assertNotFound();
        $this->delete('/organizations/default-organization/budgets/'.$budget->id)->assertNotFound();
        $this->post('/organizations/default-organization/budgets', ['sub_category_id' => $leaf->id,
            'period_start' => '2026-11-01', 'amount' => '200'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('budgets', ['id' => $budget->id, 'deleted_at' => null]);
        $this->assertSame('100.000', $budget->fresh()->amount);
    }

    private function grantOrganizationBudget(User $user, SubCategory $leaf): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $scope->id, 'name' => 'budget-org-tester', 'guard_name' => 'web']);
        $role->givePermissionTo(['budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $scope, $role->id);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
    }
}
