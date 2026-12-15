<?php

namespace Tests\Feature\Projects;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\TransactionReceiptService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTransactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_transaction_requires_local_category_with_localized_message(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        $url = '/projects/'.$fixture['project']->code.'/transactions';
        $payload = $this->payload($fixture, ['sub_category_id' => null]);

        foreach (['vi', 'en'] as $locale) {
            $this->actingAs($fixture['user'])->withSession(['language' => $locale])->postJson($url, $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['sub_category_id' => __("lang.project_local_category_required", [], $locale)]);
        }
    }

    public function test_project_writer_direct_call_rejects_obsolete_category_field(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        $payload = $this->payload($fixture, ['name' => 'Direct obsolete contract',
            'sub_category_id' => $fixture['allowedProject']->id,
            'project_sub_category_id' => $fixture['allowedProject']->id]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Modules\Cashbook\Application\RecordTransaction::class)
            ->handleProject($fixture['user'], $fixture['project'], $payload);
    }

    public function test_project_writer_accepts_only_the_shared_local_category_field(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        $url = '/projects/'.$fixture['project']->code.'/transactions';
        $payload = $this->payload($fixture, ['name' => 'Canonical local category']);
        unset($payload['global_sub_category_id'], $payload['project_sub_category_id']);
        $payload['sub_category_id'] = $fixture['allowedProject']->id;
        $this->actingAs($fixture['user'])->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['name' => 'Canonical local category',
            'sub_category_id' => $fixture['allowedProject']->id]);
        $this->postJson($url, [...$payload, 'project_sub_category_id' => $fixture['allowedProject']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('project_sub_category_id');
    }

    public function test_project_writer_rejects_direct_organization_classification(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        $url = '/projects/'.$fixture['project']->code.'/transactions';
        $payload = $this->payload($fixture, [
            'name' => 'Direct organization category',
            'sub_category_id' => $fixture['allowedProject']->id,
            'global_sub_category_id' => $fixture['allowedCommon']->id,
        ]);

        $this->actingAs($fixture['user'])->postJson($url, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('global_sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Direct organization category']);

        $this->post($url, [...$payload, 'name' => 'Local category only', 'global_sub_category_id' => null])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', [
            'name' => 'Local category only',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]);
    }

    public function test_target_writer_requires_project_account_and_local_leaf(): void
    {
        $fixture = $this->projectTransactionFixture(['accounts.global.use', 'transactions.create', 'transactions.update', 'transactions.pay', 'transactions.view']);
        $membership = FinanceScopeMember::firstOrCreate([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'user_id' => $fixture['user']->id,
        ], [
            'status' => 'active',
            'joined_at' => now(),
        ]);
        // Every Project uses the target writer and batch import without a cohort allowlist.
        config(['finmanage.project_writer_scope_ids' => [], 'finmanage.import_batch_scope_ids' => []]);
        $url = '/projects/'.$fixture['project']->code.'/transactions';
        $this->actingAs($fixture['user'])->postJson($url, $this->payload($fixture, [
            'name' => 'Target common only',
            'global_sub_category_id' => $fixture['allowedCommon']->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('global_sub_category_id');

        $this->postJson($url, $this->payload($fixture, [
            'name' => 'Target parent account',
            'account_id' => $fixture['globalAccount']->id,
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->post($url, $this->payload($fixture, [
            'name' => 'Target local transaction',
            'amount' => '300000',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'name' => 'Target local transaction',
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'project_id' => $fixture['project']->id,
            'account_id' => $fixture['projectAccount']->id,
            'sub_category_id' => $fixture['allowedProject']->id,
        ]);
        $this->assertDatabaseMissing('transactions', ['name' => 'Target common only']);
        $this->assertDatabaseMissing('transactions', ['name' => 'Target parent account']);
        $transaction = Transaction::query()->where('name', 'Target local transaction')->firstOrFail();
        $this->putJson($url.'/'.$transaction->id, $this->payload($fixture, [
            'name' => 'Target update parent',
            'account_id' => $fixture['globalAccount']->id,
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->putJson($url.'/'.$transaction->id, $this->payload($fixture, [
            'name' => 'Target update common only',
            'global_sub_category_id' => $fixture['allowedCommon']->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('global_sub_category_id');
        $this->assertSame('Target local transaction', $transaction->fresh()->name);
        $this->put($url.'/'.$transaction->id, $this->payload($fixture, [
            'name' => 'Target updated locally',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Target updated locally', $transaction->fresh()->name);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('accounts', 1)
            ->where('requires_project_category', true)
            ->where('batch_import_enabled', true)
            ->where('accounts.0.id', $fixture['projectAccount']->id));
        $this->post($url, $this->payload($fixture, [
            'name' => 'Target upcoming',
            'type' => 'upcoming_expense',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $upcoming = Transaction::query()->where('name', 'Target upcoming')->firstOrFail();
        $this->postJson($url.'/'.$upcoming->id.'/pay', [
            'account_id' => $fixture['globalAccount']->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertSame('upcoming', $upcoming->fresh()->status);
        $this->assertSame($fixture['projectAccount']->id, $upcoming->fresh()->account_id);
        $this->post($url.'/'.$upcoming->id.'/pay')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('settled', $upcoming->fresh()->status);
        $this->post($url.'/'.$upcoming->id.'/pay')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($fixture['projectAccount']->id, $upcoming->fresh()->schedule_paid_account_id);
        $membership->update(['status' => 'inactive']);
        $this->postJson($url, $this->payload($fixture, [
            'name' => 'Inactive project member',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]))->assertNotFound();
        $this->assertDatabaseMissing('transactions', ['name' => 'Inactive project member']);
    }

    public function test_target_writer_rejects_project_with_missing_or_inactive_parent(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        FinanceScopeMember::firstOrCreate([
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'user_id' => $fixture['user']->id,
        ], [
            'status' => 'active',
        ]);
        config(['finmanage.project_writer_scope_ids' => [$fixture['project']->finance_scope_id]]);
        $scope = $fixture['project']->financeScope;
        $parent = $scope->parent;
        $url = '/projects/'.$fixture['project']->code.'/transactions';
        $payload = $this->payload($fixture, [
            'name' => 'Invalid parent transaction',
            'sub_category_id' => $fixture['allowedProject']->id,
        ]);
        $before = Transaction::query()->count();
        $parent->update(['status' => 'paused']);
        $this->actingAs($fixture['user'])->postJson($url, $payload)->assertNotFound();
        $this->assertSame($before, Transaction::query()->count());
        $parent->update(['status' => 'active']);
        $scope->update(['parent_scope_id' => null]);
        $this->postJson($url, $payload)->assertNotFound();
        $this->assertSame($before, Transaction::query()->count());
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid parent transaction']);
    }

    public function test_inactive_member_cannot_read_project_transactions_export_or_receipt(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.view', 'transactions.export']);
        $transaction = Transaction::query()->where('project_id', $fixture['project']->id)->firstOrFail();
        FinanceScopeMember::query()
            ->where('finance_scope_id', $fixture['project']->finance_scope_id)
            ->where('user_id', $fixture['user']->id)->update(['status' => 'inactive']);
        $base = '/projects/'.$fixture['project']->code.'/transactions';
        $this->actingAs($fixture['user'])->get($base)->assertNotFound();
        $this->get($base.'/export')->assertNotFound();
        $this->get($base.'/'.$transaction->id.'/receipt')->assertNotFound();
    }

    public function test_project_accounts_and_transactions_reject_parent_organization_accounts(): void
    {
        $fixture = $this->projectTransactionFixture(['accounts.global.use', 'accounts.view', 'transactions.create', 'transactions.view']);
        $organization = FinanceScope::create([
            'type' => 'organization', 'name' => 'Second Organization', 'code' => 'SECOND-ORG',
            'owner_user_id' => $fixture['user']->id, 'created_by_user_id' => $fixture['user']->id, 'status' => 'active',
        ]);
        $fixture['project']->financeScope->update(['parent_scope_id' => $organization->id]);
        $parentAccount = Account::create([
            'created_by_user_id' => $fixture['user']->id, 'finance_scope_id' => $organization->id,
            'name' => 'Parent organization wallet', 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true,
        ]);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/accounts')
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 1)->where('accounts.0.id', $fixture['projectAccount']->id));
        $this->get('/projects/'.$fixture['project']->code.'/transactions')
            ->assertInertia(fn (Assert $page) => $page->has('accounts', 1)->where('accounts.0.id', $fixture['projectAccount']->id));
        $payload = $this->payload($fixture, ['account_id' => $parentAccount->id, 'sub_category_id' => $fixture['allowedProject']->id, 'name' => 'Parent scope transaction']);
        $this->postJson('/projects/'.$fixture['project']->code.'/transactions', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Parent scope transaction']);
        $this->postJson('/projects/'.$fixture['project']->code.'/transactions', [...$payload, 'account_id' => $fixture['globalAccount']->id])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
    }

    public function test_project_void_rejects_review_and_rejected_transactions(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.delete', 'transactions.view']);
        foreach (['pending_confirmation', 'rejected'] as $status) {
            $transaction = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Protected '.$status, '100', null, $fixture['allowedProject']);
            $transaction->update(['status' => $status]);
            $this->actingAs($fixture['user'])->deleteJson('/projects/'.$fixture['project']->code.'/transactions/'.$transaction->id)
                ->assertUnprocessable()->assertJsonValidationErrors('transaction');
            $this->assertNotSoftDeleted('transactions', ['id' => $transaction->id]);
        }
    }

    public function test_project_cashbook_keeps_currency_totals_separate_inside_category_scope(): void
    {
        $fixture = $this->projectTransactionFixture();
        $fixture['projectAccount']->update(['currency' => 'VND']);
        $fixture['globalAccount']->update(['currency' => 'VND']);
        $usd = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'Dollar wallet', 'currency' => 'USD', 'opening_balance' => '0']);
        $this->transaction($fixture['project'], $usd, 'USD expense', '5.25', null, $fixture['allowedProject']);
        $this->transaction($fixture['project'], $usd, 'USD blocked', '99', null, $fixture['blockedProject']);
        $this->actingAs($fixture['user'])->get('/projects/'.$fixture['project']->code.'/transactions')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary', null)->has('summary_by_currency', 2)
            ->where('summary_by_currency.VND.expense_total', '400.000')
            ->where('summary_by_currency.USD.expense_total', '5.250')
            ->has('items.data', 3));
    }

    public function test_project_account_balance_preserves_decimal_precision_for_large_integer_amounts(): void
    {
        $fixture = $this->projectTransactionFixture();
        $account = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'Fully visible large account', 'opening_balance' => '10000000000000000', 'currency' => 'VND']);
        $this->transaction($fixture['project'], $account, 'Visible expense', '400', null, $fixture['allowedProject']);
        $this->transaction($fixture['project'], $account, 'One dong', '1', null, $fixture['allowedProject']);
        $this->assertNull($account->projectBalanceFor($fixture['user'], $fixture['project']));
        Role::query()->where('name', 'project-transaction-reader')->firstOrFail()->givePermissionTo('accounts.balance.view');
        $this->assertSame('9999999999999599.000', $account->projectBalanceFor($fixture['user'], $fixture['project']));
    }

    public function test_project_create_and_edit_roll_back_when_receipt_storage_fails(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.update', 'transactions.view']);
        $transaction = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Receipt original', '100', null, $fixture['allowedProject']);
        $this->mock(TransactionReceiptService::class)->shouldReceive('store')->twice()->andThrow(new \RuntimeException('simulated file failure'));
        $payload = $this->payload($fixture, ['name' => 'Receipt changed', 'sub_category_id' => $fixture['allowedProject']->id]);
        $this->actingAs($fixture['user'])->postJson('/projects/'.$fixture['project']->code.'/transactions', $payload)->assertStatus(500);
        $this->assertDatabaseMissing('transactions', ['name' => 'Receipt changed']);
        $this->putJson('/projects/'.$fixture['project']->code.'/transactions/'.$transaction->id, $payload)->assertStatus(500);
        $this->assertSame('Receipt original', $transaction->fresh()->name);
    }

    public function test_project_crud_cannot_turn_upcoming_into_settled(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.update', 'transactions.view']);
        $transaction = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Upcoming state', '100', null, $fixture['allowedProject']);
        $transaction->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);
        $payload = $this->payload($fixture, ['type' => 'expense', 'sub_category_id' => $fixture['allowedProject']->id]);
        $this->actingAs($fixture['user'])->putJson('/projects/'.$fixture['project']->code.'/transactions/'.$transaction->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('transaction');
        $this->assertSame('upcoming', $transaction->fresh()->status);
    }

    public function test_project_cashbook_rejects_fractional_vnd(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.create', 'transactions.view']);
        $payload = $this->payload($fixture, ['name' => 'Invalid project precision', 'amount' => '10.5',
            'sub_category_id' => $fixture['allowedProject']->id]);
        $this->actingAs($fixture['user'])->postJson('/projects/'.$fixture['project']->code.'/transactions', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid project precision']);
    }

    public function test_project_account_balance_excludes_pending_rejected_and_voided_transactions(): void
    {
        $fixture = $this->projectTransactionFixture();
        $account = Account::create(['created_by_user_id' => $fixture['user']->id, 'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'Fully visible account', 'opening_balance' => '0', 'currency' => 'VND']);
        Role::query()->where('name', 'project-transaction-reader')->firstOrFail()->givePermissionTo('accounts.balance.view');
        $this->transaction($fixture['project'], $account, 'Visible first', '100', null, $fixture['allowedProject']);
        $this->transaction($fixture['project'], $account, 'Visible second', '300', null, $fixture['allowedProject']);
        foreach (['pending', 'rejected'] as $status) {
            $row = $this->transaction($fixture['project'], $account, $status, '1000.000', null, $fixture['allowedProject']);
            $row->update(['status' => $status]);
        }
        $voided = $this->transaction($fixture['project'], $account, 'Voided', '1000.000', null, $fixture['allowedProject']);
        $voided->delete();
        $this->assertSame('-400.000', $account->projectBalanceFor($fixture['user'], $fixture['project']));
        $this->assertSame(4, $account->projectTransactionsCountFor($fixture['user'], $fixture['project']));
    }

    public function test_project_transaction_index_only_returns_active_project_rows_inside_effective_category_scope(): void
    {
        $fixture = $this->projectTransactionFixture();

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Transactions')
                ->where('project.id', $fixture['project']->id)
                ->has('items.data', 2)
                ->where('items.data.0.name', 'Both category transaction')
                ->where('items.data.1.name', 'Project only transaction')
                ->where('summary.expense_total', '400.000'));
    }

    public function test_project_history_shows_voided_entries_but_totals_include_only_settled(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.delete', 'transactions.view']);
        $voided = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Voided project expense', '125.000', null, $fixture['allowedProject']);
        $upcoming = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Upcoming project expense', '75.000', null, $fixture['allowedProject']);
        $upcoming->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);
        $this->actingAs($fixture['user'])->delete("/projects/{$fixture['project']->code}/transactions/{$voided->id}")->assertSessionHasNoErrors();

        $this->get("/projects/{$fixture['project']->code}/transactions?search=Voided%20project%20expense")
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 1)
                ->where('items.data.0.id', $voided->id)->where('items.data.0.is_voided', true)
                ->where('summary.expense_total', '0.000'));
        $this->get("/projects/{$fixture['project']->code}/transactions?search=Upcoming%20project%20expense")
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 1)
                ->where('summary.expense_total', '0.000'));
    }

    public function test_project_list_excludes_records_without_a_local_project_category(): void
    {
        $fixture = $this->projectTransactionFixture();

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions?search=Common%20only%20transaction")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 0)
                ->where('summary.expense_total', '0.000'));
    }

    public function test_project_transaction_index_exposes_only_local_category_options(): void
    {
        $fixture = $this->projectTransactionFixture();
        $this->transaction($fixture['project'], $fixture['projectAccount'], 'Local row', '100.000', null, $fixture['allowedProject']);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions")
            ->assertInertia(fn (Assert $page) => $page
                ->has('accounts', 1)
                ->where('accounts.0.name', 'Project Wallet')
                ->missing('common_sub_categories')
                ->has('project_sub_categories', 1)
                ->where('project_sub_categories.0.id', $fixture['allowedProject']->id)
                ->missing('items.data.0.common_sub_category'));
    }

    public function test_project_transaction_mutations_use_route_project_and_local_category(): void
    {
        $fixture = $this->projectTransactionFixture([
            'accounts.global.use',
            'transactions.create',
            'transactions.delete',
            'transactions.pay',
            'transactions.update',
            'transactions.view',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'name' => 'Created project only',
                'sub_category_id' => $fixture['allowedProject']->id,
                'project_id' => 999999,
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $projectOnly = Transaction::where('name', 'Created project only')->firstOrFail();

        $this->assertSame($fixture['project']->id, (int) $projectOnly->project_id);
        $this->assertSame($fixture['allowedProject']->id, (int) $projectOnly->sub_category_id);
        $this->assertNull($projectOnly->project_sub_category_id);
        $this->assertNull($projectOnly->global_sub_category_id);

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/transactions/{$projectOnly->id}", $this->payload($fixture, [
                'name' => 'Updated project only',
                'sub_category_id' => $fixture['allowedProject']->id,
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $projectOnly->refresh();
        $this->assertSame('Updated project only', $projectOnly->name);
        $this->assertSame($fixture['allowedProject']->id, (int) $projectOnly->sub_category_id);
        $this->assertNull($projectOnly->project_sub_category_id);
        $this->assertNull($projectOnly->global_sub_category_id);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'name' => 'Upcoming project expense',
                'type' => 'upcoming_expense',
                'sub_category_id' => $fixture['allowedProject']->id,
            ]))
            ->assertRedirect();
        $upcoming = Transaction::where('name', 'Upcoming project expense')->firstOrFail();

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay")
            ->assertRedirect();

        $this->assertSame('expense', $upcoming->fresh()->type);
        $this->assertSame($fixture['allowedProject']->id, (int) $upcoming->fresh()->sub_category_id);
        $this->assertNull($upcoming->fresh()->project_sub_category_id);

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/transactions/{$projectOnly->id}")
            ->assertRedirect();

        $this->assertSoftDeleted('transactions', ['id' => $projectOnly->id]);
    }

    public function test_project_transaction_mutations_reject_missing_out_of_scope_or_foreign_dimensions(): void
    {
        $fixture = $this->projectTransactionFixture([
            'accounts.global.use',
            'transactions.create',
            'transactions.view',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture))
            ->assertSessionHasErrors('sub_category_id');

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'global_sub_category_id' => $fixture['blockedCommon']->id,
            ]))
            ->assertSessionHasErrors('global_sub_category_id');

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'sub_category_id' => $fixture['blockedProject']->id,
            ]))
            ->assertSessionHasErrors('sub_category_id');

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'account_id' => $fixture['otherProjectAccount']->id,
                'sub_category_id' => $fixture['allowedProject']->id,
            ]))
            ->assertSessionHasErrors('account_id');
    }

    public function test_project_cannot_use_another_scope_or_an_archived_account_for_new_transactions(): void
    {
        $fixture = $this->projectTransactionFixture(['accounts.global.use', 'transactions.create', 'transactions.update', 'transactions.view']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($fixture['user']);
        $foreign = Account::create(['created_by_user_id' => $fixture['user']->id, 'finance_scope_id' => $personal->id,
            'name' => 'Personal wallet', 'opening_balance' => '0', 'is_active' => true]);
        $data = $this->payload($fixture, ['sub_category_id' => $fixture['allowedProject']->id]);
        $this->actingAs($fixture['user'])->post("/projects/{$fixture['project']->code}/transactions", [...$data, 'account_id' => $foreign->id])
            ->assertSessionHasErrors('account_id');
        $historical = Transaction::where('name', 'Project only transaction')->firstOrFail();
        $fixture['projectAccount']->delete();
        $this->post("/projects/{$fixture['project']->code}/transactions", $data)->assertSessionHasErrors('account_id');
        $this->put("/projects/{$fixture['project']->code}/transactions/{$historical->id}", [...$data, 'name' => 'Historical updated'])
            ->assertSessionHasErrors('account_id');
        $this->assertSame('Project only transaction', $historical->fresh()->name);
    }

    public function test_project_transaction_mutations_require_every_populated_dimension_in_scope(): void
    {
        $fixture = $this->projectTransactionFixture([
            'transactions.delete',
            'transactions.pay',
            'transactions.update',
            'transactions.view',
        ]);
        $blockedDual = Transaction::where('name', 'Blocked project transaction')->firstOrFail();

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/transactions/{$blockedDual->id}", $this->payload($fixture, [
                'sub_category_id' => $fixture['allowedProject']->id,
            ]))
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/transactions/{$blockedDual->id}")
            ->assertNotFound();

        $upcomingBlockedDual = $this->transaction(
            $fixture['project'],
            $fixture['projectAccount'],
            'Upcoming blocked dual transaction',
            '125.000',
            $fixture['allowedCommon'],
            $fixture['blockedProject'],
        );
        $upcomingBlockedDual->update([
            'type' => 'upcoming_expense',
            'status' => 'upcoming',
        ]);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$upcomingBlockedDual->id}/pay")
            ->assertNotFound();
    }

    public function test_project_upcoming_payment_is_idempotent_and_respects_project_permission_boundary(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.pay', 'transactions.view']);
        $upcoming = $this->transaction(
            $fixture['project'],
            $fixture['projectAccount'],
            'Upcoming idempotent payment',
            '125.000',
            null,
            $fixture['allowedProject'],
        );
        $upcoming->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);
        $transactionCount = Transaction::count();
        $paymentDate = now()->subDays(2)->toDateString();

        $this->actingAs($fixture['user'])
            ->postJson("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay", ['payment_date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->assertSame('upcoming', $upcoming->fresh()->status);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay", ['payment_date' => $paymentDate])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('expense', $upcoming->fresh()->type);
        $this->assertSame('settled', $upcoming->fresh()->status);
        $this->assertSame($paymentDate, $upcoming->fresh()->transaction_date->toDateString());
        $this->assertSame($transactionCount, Transaction::count());

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay", ['payment_date' => $paymentDate])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertSame((int) $fixture['projectAccount']->id, (int) $upcoming->fresh()->schedule_paid_account_id);
        $this->assertSame('expense', $upcoming->fresh()->type);
        $this->assertSame($transactionCount, Transaction::count());

        $this->post("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay", ['account_id' => $fixture['globalAccount']->id])
            ->assertSessionHasErrors('transaction');
        $this->assertSame((int) $fixture['projectAccount']->id, (int) $upcoming->fresh()->account_id);

        $otherProjectTransaction = Transaction::where('name', 'Other project transaction')->firstOrFail();
        $otherProjectTransaction->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);
        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$otherProjectTransaction->id}/pay")
            ->assertNotFound();

        $viewer = User::factory()->create();
        $viewerRole = Role::create([
            'project_id' => $fixture['project']->id, 'finance_scope_id' => $fixture['project']->finance_scope_id,
            'name' => 'project-payment-viewer',
            'guard_name' => 'web',
        ]);
        $viewerRole->givePermissionTo('transactions.view');
        $viewer->roles()->attach($viewerRole->id, [
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
        ]);
        FinanceScopeMember::create(['finance_scope_id' => $fixture['project']->finance_scope_id,
            'user_id' => $viewer->id, 'status' => 'active']);

        $this->actingAs($viewer)
            ->post("/projects/{$fixture['project']->code}/transactions/{$otherProjectTransaction->id}/pay")
            ->assertForbidden();
    }

    public function test_project_cancelled_upcoming_payment_cannot_be_settled(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.pay', 'transactions.view']);
        $upcoming = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Cancelled payment', '125.000', null, $fixture['allowedProject']);
        $upcoming->update(['type' => 'upcoming_expense', 'status' => 'cancelled']);

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions/{$upcoming->id}/pay")
            ->assertSessionHasErrors('transaction');
        $this->assertSame('cancelled', $upcoming->fresh()->status);
        $this->assertSame('upcoming_expense', $upcoming->fresh()->type);
    }

    public function test_project_cashbook_cannot_modify_or_void_an_operation_leg(): void
    {
        $fixture = $this->projectTransactionFixture(['transactions.update', 'transactions.delete', 'transactions.view']);
        $transaction = $this->transaction($fixture['project'], $fixture['projectAccount'], 'Linked project leg', '125.000', null, $fixture['allowedProject']);
        $operation = DB::table('finance_operations')->insertGetId([
            'type' => 'team_contribution', 'status' => 'confirmed',
            'initiated_by_user_id' => $fixture['user']->id, 'occurred_at' => now(),
        ]);
        DB::table('finance_operation_transactions')->insert([
            'finance_operation_id' => $operation, 'transaction_id' => $transaction->id, 'role' => 'team_inflow',
        ]);

        $this->actingAs($fixture['user'])->put("/projects/{$fixture['project']->code}/transactions/{$transaction->id}",
            $this->payload($fixture, ['sub_category_id' => $fixture['allowedProject']->id, 'amount' => '200.000']))
            ->assertSessionHasErrors('transaction');
        $this->delete("/projects/{$fixture['project']->code}/transactions/{$transaction->id}")
            ->assertSessionHasErrors('transaction');
        $this->assertSame('125.000', $transaction->fresh()->amount);
        $this->assertNotSoftDeleted('transactions', ['id' => $transaction->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectTransactionFixture(array $permissions = ['accounts.global.use', 'transactions.view']): array
    {
        $this->seed(PermissionSeeder::class);
        // Simulate an obsolete grant to verify it cannot cross scope boundaries.
        \App\Models\Permission::findOrCreate('accounts.global.use', 'web');
        $owner = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        $otherProject = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $user = User::factory()->create();
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-transaction-reader',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        [, $allowedCommon] = $this->categoryTree('Allowed Common');
        [, $blockedCommon] = $this->categoryTree('Blocked Common');
        [, $allowedProject] = $this->categoryTree('Allowed Project', $project);
        [, $blockedProject] = $this->categoryTree('Blocked Project', $project);
        [, $otherProjectSub] = $this->categoryTree('Other Project', $otherProject);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowedCommon->id],
            ['type' => 'sub_category', 'id' => $allowedProject->id],
        ]);

        $globalAccount = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => 'Global Wallet',
            'opening_balance' => '0.000',
        ]);
        $projectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
            'opening_balance' => '0.000',
        ]);
        $otherProjectAccount = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $otherProject->id,
            'finance_scope_id' => $otherProject->finance_scope_id,
            'name' => 'Other Wallet',
            'opening_balance' => '0.000',
        ]);

        $this->transaction($project, $projectAccount, 'Both category transaction', '100.000', null, $allowedProject);
        $this->transaction($project, $globalAccount, 'Common only transaction', '200.000', $allowedCommon);
        $this->transaction($project, $projectAccount, 'Project only transaction', '300.000', null, $allowedProject);
        $this->transaction($project, $projectAccount, 'Blocked common transaction', '400.000', null, $blockedProject);
        $this->transaction($project, $projectAccount, 'Blocked project transaction', '500.000', null, $blockedProject);
        $this->transaction($otherProject, $otherProjectAccount, 'Other project transaction', '600.000', null, $otherProjectSub);

        return [
            'user' => $user,
            'project' => $project,
            'otherProject' => $otherProject,
            'allowedCommon' => $allowedCommon,
            'blockedCommon' => $blockedCommon,
            'allowedProject' => $allowedProject,
            'blockedProject' => $blockedProject,
            'globalAccount' => $globalAccount,
            'projectAccount' => $projectAccount,
            'otherProjectAccount' => $otherProjectAccount,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $fixture, array $overrides = []): array
    {
        return [
            'account_id' => $fixture['projectAccount']->id,
            'global_sub_category_id' => null,
            'sub_category_id' => null,
            'type' => 'expense',
            'name' => 'Project transaction payload',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
            'due_date' => null,
            'reference' => null,
            'description' => null,
            ...$overrides,
        ];
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name.' Sub',
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(
        Project $project,
        Account $account,
        string $name,
        string $amount,
        ?SubCategory $commonSubCategory = null,
        ?SubCategory $projectSubCategory = null,
    ): Transaction {
        return Transaction::create([
            'created_by_user_id' => $account->created_by_user_id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $commonSubCategory?->id ?? $projectSubCategory?->id,
            'global_sub_category_id' => $commonSubCategory?->id,
            'project_sub_category_id' => $projectSubCategory?->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => '2026-07-10',
        ]);
    }
}
