<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_scheduled_payment_automatically_anchors_repeated_midnight_and_replays(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $scope->update(['business_timezone' => 'America/Havana']);
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'Automatic scheduled fold', 'amount' => '100', 'due_date' => '2020-10-31']);
        $url = '/personal/finance/transactions/'.$transaction->id.'/pay';
        $payload = ['account_id' => $account->id, 'payment_date' => '2020-11-01', 'scope_settings_version' => 0];
        $this->actingAs($user)->postJson($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field_key' => 'transaction_date', 'source_kind' => 'auto_local', 'instant_utc' => '2020-11-01 04:00:00.000000']);
        $this->postJson($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_planned_transaction_has_only_a_due_date_until_it_is_settled(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'name' => 'Planned expense', 'amount' => '100', 'due_date' => '2026-12-17', 'scope_settings_version' => 0];
        $this->actingAs($user)->postJson('/personal/finance/transactions', $payload)->assertRedirect();
        $transaction = Transaction::where('name', 'Planned expense')->firstOrFail();
        $this->assertNull($transaction->transaction_date);
        $this->assertSame('2026-12-17', $transaction->due_date->toDateString());
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'transaction_date']);
        $this->get('/personal/finance/calendar')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('calendar_events.0.start', '2026-12-17'));
        $this->get('/personal/finance/transactions?search=Planned%20expense&date_from=2026-12-17&date_to=2026-12-17')
            ->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('items.total', 1));
        $this->postJson('/personal/finance/transactions/'.$transaction->id.'/pay', [
            'account_id' => $account->id, 'payment_date' => '2026-12-18', 'scope_settings_version' => 0,
        ])->assertRedirect();
        $this->assertSame('2026-12-18', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-17', $transaction->fresh()->due_date->toDateString());
    }

    public function test_planned_entries_are_sorted_by_their_planned_date(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $common = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'amount' => '100', 'scope_settings_version' => 0];
        $this->actingAs($user)->postJson('/personal/finance/transactions', [...$common,
            'name' => 'Earlier actual', 'type' => 'expense', 'transaction_date' => '2026-12-16'])->assertRedirect();
        $this->postJson('/personal/finance/transactions', [...$common,
            'name' => 'Later planned', 'type' => 'upcoming_expense', 'due_date' => '2026-12-17'])->assertRedirect();
        $this->get('/personal/finance/transactions')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('items.data.0.name', 'Later planned'));
        $this->get('/personal/finance')->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('recent_transactions.0.name', 'Later planned'));
    }

    public function test_planned_date_converts_with_timezone_without_creating_an_actual_date(): void
    {
        config(['finmanage.timezone_change_enabled' => true]);
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $this->actingAs($user)->postJson('/personal/finance/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'name' => 'Planned timezone conversion', 'amount' => '100', 'due_date' => '2026-12-17', 'scope_settings_version' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::where('name', 'Planned timezone conversion')->firstOrFail();
        $url = '/scope-settings/'.$scope->id.'/timezone';
        $preview = $this->postJson($url.'/preview', ['timezone' => 'America/Los_Angeles'])->assertOk()->json();
        $this->postJson($url.'/confirm', ['preview_id' => $preview['preview_id'], 'run_key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        $this->assertNull($transaction->fresh()->transaction_date);
        $this->assertSame('2026-12-16', $transaction->fresh()->due_date->toDateString());
        $this->assertDatabaseMissing('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id, 'field_key' => 'transaction_date']);
    }

    public function test_scheduled_payment_resolves_repeated_midnight_and_checks_replay_choice(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $scope->update(['business_timezone' => 'America/Havana']);
        $transaction = \App\Models\Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'DST scheduled payment', 'amount' => '100', 'transaction_date' => '2020-10-31']);
        $url = '/personal/finance/transactions/'.$transaction->id.'/pay';
        $data = ['account_id' => $account->id, 'payment_date' => '2020-11-01', 'scope_settings_version' => 0,
            'date_resolutions' => ['payment_date' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $this->actingAs($user)->postJson($url, $data)->assertRedirect();
        $this->assertSame('2020-11-01 05:00:00.000000', $transaction->fresh()->transactionDateAnchor->getRawOriginal('instant_utc'));
        $this->postJson($url, $data)->assertRedirect();
        $data['date_resolutions']['payment_date']['offset_seconds'] = -14400;
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('transaction');
    }

    public function test_scheduled_payment_replay_remains_idempotent_after_timezone_change(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-23 12:00:00', 'UTC'));
        try {
            config(['finmanage.timezone_change_enabled' => true]);
            [$user, $scope, $account, $leaf] = $this->personalFixture();
            $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
            $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
                'status' => 'upcoming', 'name' => 'Replay after zone change', 'amount' => '100', 'transaction_date' => '2026-12-17']);
            $url = '/personal/finance/transactions/'.$transaction->id.'/pay';
            $payload = ['account_id' => $account->id, 'payment_date' => '2026-12-17', 'scope_settings_version' => 0];
            $this->actingAs($user)->postJson($url, $payload)->assertRedirect();
            $zoneUrl = '/scope-settings/'.$scope->id.'/timezone';
            $preview = $this->postJson($zoneUrl.'/preview', ['timezone' => 'America/Los_Angeles'])->assertOk()->json();
            $this->postJson($zoneUrl.'/confirm', ['preview_id' => $preview['preview_id'], 'run_key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
            $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
            $this->postJson($url, $payload)->assertRedirect();
            $this->postJson($url, [...$payload, 'payment_date' => '2026-12-15'])->assertUnprocessable()->assertJsonValidationErrors('transaction');
            $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_personal_scheduled_payment_rejects_stale_form_before_settling(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'Scheduled stale form', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $url = '/personal/finance/transactions/'.$transaction->id.'/pay';
        $payload = ['account_id' => $account->id, 'payment_date' => '2026-11-29'];
        $this->actingAs($user)->postJson($url, [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('upcoming', $transaction->fresh()->status);
        $this->postJson($url, [...$payload, 'scope_settings_version' => 1])->assertRedirect();
        $this->assertSame('settled', $transaction->fresh()->status);
        $this->postJson($url, [...$payload, 'scope_settings_version' => 0])->assertRedirect();
    }

    public function test_personal_transaction_resolves_missing_midnight_from_an_explicit_valid_choice(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $scope->update(['business_timezone' => 'America/Sao_Paulo']);
        $this->actingAs($user)->getJson('/personal/finance/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertOk()->assertJsonPath('timezone', 'America/Sao_Paulo')->assertJsonPath('date_exists', true)
            ->assertJsonPath('midnight_candidates', [])->assertJsonPath('candidates.0.offset_seconds', -7200);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'DST choice', 'amount' => '100', 'transaction_date' => '2018-11-04', 'scope_settings_version' => 0,
            'date_resolutions' => ['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -7200]]];
        $this->postJson('/personal/finance/transactions', $payload)->assertRedirect();
        $id = Transaction::where('name', 'DST choice')->value('id');
        $this->assertNotNull($id);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $id,
            'field_key' => 'transaction_date', 'instant_utc' => '2018-11-04 03:00:00.000000', 'source_kind' => 'explicit_local']);
        $this->postJson('/personal/finance/transactions', [...$payload, 'name' => 'Invalid DST choice',
            'date_resolutions' => ['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -10800]]])
            ->assertUnprocessable()->assertJsonValidationErrors('transaction_date');
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid DST choice']);
        config(['finmanage.timezone_change_enabled' => true]);
        $zoneUrl = '/scope-settings/'.$scope->id.'/timezone';
        $preview = $this->postJson($zoneUrl.'/preview', ['timezone' => 'America/Los_Angeles'])->assertOk()->json();
        $this->postJson($zoneUrl.'/confirm', ['preview_id' => $preview['preview_id'],
            'run_key' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        $this->assertSame('2018-11-03', Transaction::findOrFail($id)->transaction_date->toDateString());
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $id,
            'field_key' => 'transaction_date', 'instant_utc' => '2018-11-04 03:00:00.000000', 'source_kind' => 'explicit_local']);
        $this->getJson('/personal/finance/date-resolution?date=2018-11-04&time=01:00:00&scope_settings_version=0')
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
    }

    public function test_personal_transaction_update_resolves_repeated_midnight_without_guessing(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $scope->update(['business_timezone' => 'America/Havana']);
        $entry = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Repeated midnight edit', 'amount' => '100', 'transaction_date' => '2020-10-31']);
        $this->actingAs($user)->getJson('/personal/finance/date-resolution?date=2020-11-01&time=00:00:00&scope_settings_version=0')
            ->assertOk()->assertJsonPath('date_exists', true)->assertJsonCount(2, 'midnight_candidates')->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.offset_seconds', -14400)->assertJsonPath('candidates.1.offset_seconds', -18000);
        $this->getJson('/personal/finance/date-resolution?date=2020-11-01&time=01:00:00&scope_settings_version=0')
            ->assertUnprocessable()->assertJsonValidationErrors('time');
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Repeated midnight edit', 'amount' => '100', 'transaction_date' => '2020-11-01', 'scope_settings_version' => 0,
            'date_resolutions' => ['transaction_date' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $this->putJson('/personal/finance/transactions/'.$entry->id, $payload)->assertRedirect();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $entry->id,
            'field_key' => 'transaction_date', 'instant_utc' => '2020-11-01 05:00:00.000000',
            'origin_offset_seconds' => -18000, 'source_kind' => 'explicit_local']);
        $this->assertDatabaseHas('scope_time_anchor_history', ['entity_type' => 'transaction', 'entity_id' => $entry->id, 'field_key' => 'transaction_date']);
        $this->putJson('/personal/finance/transactions/'.$entry->id, [...$payload, 'name' => 'Must not overwrite'])
            ->assertUnprocessable()->assertJsonValidationErrors('date_resolution');
        $this->assertSame('Repeated midnight edit', $entry->fresh()->name);
    }

    public function test_date_resolution_identifies_a_completely_skipped_local_date(): void
    {
        [$user, $scope] = $this->personalFixture();
        $scope->update(['business_timezone' => 'Pacific/Apia']);
        $this->actingAs($user)->getJson('/personal/finance/date-resolution?date=2011-12-30&time=12:00:00&scope_settings_version=0')
            ->assertOk()->assertJsonPath('date_exists', false)->assertJsonPath('candidates', []);
    }

    public function test_personal_transaction_form_requires_current_scope_settings_after_timezone_change(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'Before',
            'amount' => '100', 'transaction_date' => '2026-11-29',
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['settings_version' => 1]);
        $url = '/personal/finance/transactions/'.$transaction->id;
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'After', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        $this->actingAs($user)->putJson($url, [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->postJson('/personal/finance/transactions', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($url, [...$payload, 'scope_settings_version' => ['1']])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'name' => 'Before']);
        $this->putJson($url, [...$payload, 'scope_settings_version' => 1])->assertRedirect();
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'name' => 'After']);
        $this->postJson('/personal/finance/transactions', [...$payload, 'name' => 'Fresh form', 'scope_settings_version' => '1'])->assertRedirect();
        $this->assertDatabaseHas('transactions', ['finance_scope_id' => $scope->id, 'name' => 'Fresh form']);
        $this->get('/personal/finance/transactions')->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('activeScope.settingsVersion', 1));
    }

    public function test_personal_transaction_mutations_wait_during_scope_change(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'Preserved',
            'amount' => '100', 'transaction_date' => '2026-11-29', 'receipt_path' => 'synthetic/no-file',
        ]);
        $revision = $scope->fresh()->data_revision;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scope->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $run]);
        $url = '/personal/finance/transactions/'.$transaction->id;
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Must not change', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        $this->actingAs($user)->putJson($url, $payload)->assertStatus(409);
        $this->deleteJson($url.'/receipt')->assertStatus(409);
        $this->deleteJson($url)->assertStatus(409);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'name' => 'Preserved',
            'receipt_path' => 'synthetic/no-file', 'deleted_at' => null]);
        $this->assertEquals($revision, $scope->fresh()->data_revision);
    }

    public function test_personal_transaction_mutations_lock_scope_before_transaction_on_mysql(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row lock ordering requires MySQL.');
        }
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled', 'name' => 'Lock order',
            'amount' => '100', 'transaction_date' => '2026-11-29', 'receipt_path' => 'synthetic/no-file',
        ]);
        $locks = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$locks): void {
            $sql = strtolower(str_replace('`', '', $query->sql));
            if (! str_contains($sql, 'for update')) return;
            if (str_contains($sql, 'from finance_scopes')) $locks[] = 'scope';
            if (str_contains($sql, 'from transactions')) $locks[] = 'transaction';
        });
        $this->actingAs($user);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Lock order updated', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        foreach (['update', 'detach', 'void'] as $operation) {
            $locks = [];
            $revision = $scope->fresh()->data_revision;
            $url = '/personal/finance/transactions/'.$transaction->id;
            $response = match ($operation) {
                'update' => $this->put($url, $payload),
                'detach' => $this->delete($url.'/receipt'),
                'void' => $this->delete($url),
            };
            $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertContains('transaction', $locks, $operation);
            $this->assertSame('scope', $locks[0] ?? null, $operation.' must lock the scope first');
            $this->assertEquals($revision + 1, $scope->fresh()->data_revision, $operation.' must increment revision once');
        }
    }

    public function test_scheduled_payment_accepts_scope_today_at_utc_midnight_boundary(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 17:30:00', 'UTC'));
        try {
            [$user, $scope, $account, $leaf] = $this->personalFixture();
            $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
            $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
                'status' => 'upcoming', 'name' => 'Scope payment', 'amount' => '50', 'transaction_date' => '2026-12-31']);
            $this->actingAs($user)->post("/personal/finance/transactions/{$transaction->id}/pay", [
                'payment_date' => '2027-01-01',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('2027-01-01', $transaction->fresh()->transaction_date->toDateString());
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_personal_transactions_exclude_archived_categories_from_new_entries_and_preserve_history(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Historical purchase', 'amount' => '100', 'transaction_date' => '2026-11-29']);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Updated history', 'amount' => '100', 'transaction_date' => '2026-11-29'];
        $leaf->delete();
        $this->actingAs($user)->get('/personal/finance/transactions')
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('sub_categories', 0)
                ->where('items.data.0.sub_category.name', $leaf->name));
        $this->post('/personal/finance/transactions', $payload)->assertSessionHasErrors('sub_category_id');
        $this->put('/personal/finance/transactions/'.$transaction->id, $payload)->assertSessionHasNoErrors();
        $leaf->restore();
        $leaf->category->update(['is_active' => false]);
        $this->post('/personal/finance/transactions', $payload)->assertSessionHasErrors('sub_category_id');
        $this->get('/personal/finance/transactions')->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('sub_categories', 0));
    }

    public function test_personal_transaction_create_uses_owner_scope_and_ignores_payload_scope(): void
    {
        [$user, $scope, $account, $subCategory] = $this->personalFixture();
        $organizationScope = app(DefaultOrganizationScopeService::class)->getOrCreate();

        $this->actingAs($user)->post('/personal/finance/transactions', [
            'finance_scope_id' => $organizationScope->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Personal lunch',
            'amount' => '75000.000',
            'transaction_date' => '2026-07-05',
            'due_date' => null,
            'reference' => 'P-001',
            'description' => 'Personal expense',
        ])->assertRedirect();

        $this->assertDatabaseHas('transactions', [
            'finance_scope_id' => $scope->id,
            'project_id' => null,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'name' => 'Personal lunch',
            'status' => 'settled',
        ]);
    }

    public function test_personal_transaction_rejects_foreign_account_or_category(): void
    {
        [$userA, , $accountA, $subCategoryA] = $this->personalFixture('User A');
        [$userB, , $accountB, $subCategoryB] = $this->personalFixture('User B');

        $this->actingAs($userA)->post('/personal/finance/transactions', [
            'account_id' => $accountB->id,
            'sub_category_id' => $subCategoryA->id,
            'type' => 'expense',
            'name' => 'Invalid account',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-05',
        ])->assertSessionHasErrors('account_id');

        $this->actingAs($userA)->post('/personal/finance/transactions', [
            'account_id' => $accountA->id,
            'sub_category_id' => $subCategoryB->id,
            'type' => 'expense',
            'name' => 'Invalid category',
            'amount' => '1000.000',
            'transaction_date' => '2026-07-05',
        ])->assertSessionHasErrors('sub_category_id');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertTrue($userB->exists);
    }

    public function test_personal_upcoming_transaction_can_be_marked_paid_by_owner_only(): void
    {
        [$userA, $scopeA, $accountA, $subCategoryA] = $this->personalFixture('User A');
        [$userB] = $this->personalFixture('User B');

        $transaction = Transaction::create([
            'created_by_user_id' => $userA->id,
            'finance_scope_id' => $scopeA->id,
            'account_id' => $accountA->id,
            'sub_category_id' => $subCategoryA->id,
            'global_sub_category_id' => $subCategoryA->id,
            'type' => 'upcoming_expense',
            'status' => 'upcoming',
            'name' => 'Upcoming bill',
            'amount' => '100000.000',
            'transaction_date' => '2026-07-10',
            'due_date' => '2026-07-10',
        ]);

        $this->actingAs($userB)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertNotFound();

        $this->actingAs($userA)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertRedirect();

        $transaction->refresh();

        $this->assertSame('expense', $transaction->type);
        $this->assertSame('settled', $transaction->status);
        $this->assertSame($scopeA->id, $transaction->finance_scope_id);
    }

    public function test_scheduled_payment_records_actual_date_and_rejects_conflicting_replays(): void
    {
        [$user, $scope, $account, $leaf] = $this->personalFixture();
        $transaction = Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'Scheduled', 'amount' => '50000', 'transaction_date' => now()->toDateString()]);
        $url = "/personal/finance/transactions/{$transaction->id}/pay";
        $date = now()->subDays(2)->toDateString();
        $this->actingAs($user)->postJson($url, ['payment_date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->assertSame('upcoming', $transaction->fresh()->status);
        $this->post($url, ['account_id' => $account->id, 'payment_date' => $date])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($date, $transaction->fresh()->transaction_date->toDateString());
        $this->post($url, ['account_id' => $account->id, 'payment_date' => $date])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, ['account_id' => $account->id, 'payment_date' => now()->subDay()->toDateString()])
            ->assertSessionHasErrors('transaction');
        $this->assertSame($date, $transaction->fresh()->transaction_date->toDateString());
    }

    public function test_cancelled_upcoming_item_cannot_be_marked_paid(): void
    {
        [$user, $scope, $account, $category] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'account_id' => $account->id,
            'sub_category_id' => $category->id,
            'type' => 'upcoming_expense',
            'status' => 'cancelled',
            'name' => 'Cancelled bill',
            'amount' => '30000',
            'transaction_date' => '2026-11-29',
        ]);

        $this->actingAs($user)->post("/personal/finance/transactions/{$transaction->id}/pay")
            ->assertSessionHasErrors('transaction');
        $this->assertSame('cancelled', $transaction->fresh()->status);
        $this->assertSame('upcoming_expense', $transaction->fresh()->type);
    }

    public function test_voided_personal_transaction_remains_in_history_but_not_in_totals(): void
    {
        [$user, $scope, $account, $category] = $this->personalFixture();
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $category->id, 'global_sub_category_id' => $category->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Voided purchase',
            'amount' => '1000', 'transaction_date' => '2026-11-29',
        ]);

        $this->actingAs($user)->delete("/personal/finance/transactions/{$transaction->id}")->assertSessionHasNoErrors();
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->get('/personal/finance/transactions')->assertInertia(fn ($page) => $page
            ->where('items.data.0.id', $transaction->id)
            ->where('items.data.0.is_voided', true)
            ->where('summary.expense_total', '0.000'));
        $this->get('/personal/finance/accounts')->assertInertia(fn ($page) => $page
            ->where('accounts.0.current_balance', '100000.000'));
    }

    public function test_voided_receipt_is_readable_only_in_the_owners_scope(): void
    {
        [$owner, $scope, $account, $category] = $this->personalFixture('Receipt owner');
        [$other] = $this->personalFixture('Other user');
        $receiptId = (string) \Illuminate\Support\Str::uuid();
        $path = 'receipt-staging/objects/'.$receiptId.'.bin';
        $root = sys_get_temp_dir().'/personal-receipt-'.$receiptId;
        mkdir($root.'/receipt-staging/objects', 0777, true);
        config(['filesystems.disks.local.root' => $root]);
        \Illuminate\Support\Facades\Storage::forgetDisk('local');
        file_put_contents($root.'/'.$path, '%PDF-1.4 synthetic receipt');
        $transaction = Transaction::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $category->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Receipt',
            'amount' => '1000', 'transaction_date' => '2026-11-29',
            'receipt_path' => $path, 'receipt_mime' => 'application/pdf', 'receipt_original_name' => 'receipt.pdf',
        ]);
        \Illuminate\Support\Facades\DB::table('receipt_objects')->insert([
            'id' => $receiptId, 'finance_scope_id' => $scope->id, 'transaction_id' => $transaction->id,
            'storage_path' => $path, 'file_digest' => hash_file('sha256', $root.'/'.$path),
            'file_size' => filesize($root.'/'.$path), 'mime' => 'application/pdf', 'original_name' => 'receipt.pdf',
            'expires_at' => now()->addHours(48), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($owner)->delete("/personal/finance/transactions/{$transaction->id}")->assertSessionHasNoErrors();
        $this->get("/personal/finance/transactions/{$transaction->id}/receipt")->assertOk();
        $this->actingAs($other)->get("/personal/finance/transactions/{$transaction->id}/receipt")->assertNotFound();
    }

    /**
     * @return array{0: User, 1: FinanceScope, 2: Account, 3: SubCategory}
     */
    private function personalFixture(string $name = 'Personal User'): array
    {
        $user = User::factory()->create(['name' => $name]);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => "{$name} Wallet",
            'opening_balance' => '100000.000',
        ]);
        $category = Category::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Personal Spending',
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'name' => 'Food',
        ]);

        return [$user, $scope, $account, $subCategory];
    }
}
