<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NamedOrganizationTransactionActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_scheduled_payment_accepts_explicit_repeated_midnight(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Payment DST', 'code' => 'PAYMENT-DST']);
        $org->forceFill(['business_timezone' => 'America/Havana'])->save();
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => 'Wallet', 'currency' => 'VND', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Expense']);
        $role = Role::where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $transaction = Transaction::recordForCurrency('VND', ['finance_scope_id' => $org->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'name' => 'Org scheduled DST', 'amount' => 12,
            'type' => 'upcoming_expense', 'status' => 'upcoming', 'transaction_date' => '2020-10-31']);
        $payment = ['account_id' => $account->id, 'payment_date' => '2020-11-01', 'scope_settings_version' => 0,
            'date_resolutions' => ['payment_date' => ['time' => '00:00:00', 'offset_seconds' => -18000]]];
        $this->actingAs($owner)->post('/organizations/'.$org->code.'/transactions/'.$transaction->id.'/pay', $payment)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $org->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'transaction_date', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -18000, 'instant_utc' => '2020-11-01 05:00:00.000000']);
    }

    public function test_organization_export_rechecks_revoked_permission_before_streaming(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Export permission', 'code' => 'ORG-EXPORT-PERMISSION']);
        $response = $this->actingAs($owner)->get('/organizations/'.$org->code.'/transactions/export')->assertOk();
        Role::query()->where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail()
            ->revokePermissionTo('transactions.export');
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('Revoked permission must prevent the export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(403, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    public function test_organization_export_waits_if_scope_is_already_changing(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Export fence', 'code' => 'ORG-EXPORT-FENCE']);
        $this->startOrganizationChange((int) $org->id);
        $this->actingAs($owner)->getJson('/organizations/'.$org->code.'/transactions/export')->assertStatus(409);
    }

    public function test_organization_export_rechecks_scope_before_streaming(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Export race', 'code' => 'ORG-EXPORT-RACE']);
        $response = $this->actingAs($owner)->get('/organizations/'.$org->code.'/transactions/export')->assertOk();
        $this->startOrganizationChange((int) $org->id);
        $level = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('A changing organization must not stream a partial export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $inner = $exception->getInnerException();
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $inner);
            $this->assertSame(409, $inner->getStatusCode());
            $this->assertSame('', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
        }
    }

    private function startOrganizationChange(int $scopeId): void
    {
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId([
            'run_key' => (string) \Illuminate\Support\Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $scopeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $scopeId)->update(['active_change_id' => $run]);
    }

    public function test_unscoped_transaction_endpoints_are_retired(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'old-transaction-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.view', 'transactions.create', 'transactions.update', 'transactions.delete', 'transactions.pay', 'transactions.export']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $scope, $role->id);
        $this->actingAs($user)->get('/transactions')->assertNotFound();
        $this->get('/transactions/export')->assertNotFound();
        $this->postJson('/transactions', [])->assertStatus(405);
        $this->putJson('/transactions/123', [])->assertStatus(405);
        $this->deleteJson('/transactions/123')->assertStatus(405);
        $this->postJson('/transactions/123/pay', [])->assertStatus(405);
    }

    public function test_unscoped_import_endpoints_are_retired_and_template_uses_organization_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'old-import-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.import', 'transactions.create']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $scope, $role->id);
        $this->actingAs($user)->get('/transactions/import-template')->assertNotFound();
        $this->postJson('/transactions/import/preview', [])->assertStatus(405);
        $this->app->bind(\App\Http\Controllers\TransactionController::class, fn () => throw new \RuntimeException('Retired transaction controller must not be used'));
        $response = $this->get('/organizations/default-organization/transactions/import-template')->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description', $response->streamedContent());
    }

    public function test_old_unscoped_transaction_type_pages_are_retired(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'old-types-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        foreach (['/income', '/expense', '/upcoming-income', '/upcoming-expense', '/income/index', '/expense/index', '/upcomingincome', '/upcomingexpense'] as $path) {
            $this->actingAs($user)->get($path)->assertNotFound();
        }
        $this->get('/organizations/default-organization/transactions?type=upcoming_income')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.type', 'upcoming_income'));
    }

    public function test_transaction_summary_separates_currencies_excludes_voided_and_obeys_category_grants(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Summary', 'code' => 'ORG-SUMMARY']);
        $role = Role::where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        $org->update(['currency_code' => null]); // Legacy mixed-currency data.
        foreach ([['VND', 'Allowed VND', '100', true, false], ['USD', 'Allowed USD', '3.25', true, false],
            ['VND', 'Voided', '900', true, true], ['VND', 'Hidden', '800', false, false]] as [$currency, $name, $amount, $allowed, $voided]) {
            $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => $name, 'currency' => $currency]);
            $category = Category::create(['finance_scope_id' => $org->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => $name]);
            if ($allowed) RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
            $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $org->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'created_by_user_id' => $owner->id, 'name' => $name, 'amount' => $amount, 'type' => 'expense',
                'status' => 'settled', 'transaction_date' => '2026-12-01']);
            if ($voided) $transaction->delete();
        }
        $this->actingAs($owner)->get('/organizations/ORG-SUMMARY/transactions')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 3)
                ->where('summary_by_currency.VND.expense_total', '100.000')
                ->where('summary_by_currency.USD.expense_total', '3.250'));
    }

    public function test_organization_transaction_filters_apply_within_current_category_grants(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Filters', 'code' => 'TRANSACTION-FILTERS']);
        $role = Role::where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => 'Filter wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Filter expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Allowed']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        foreach ([['Relevant invoice', '2026-12-03'], ['Other invoice', '2026-12-04'], ['Relevant older', '2026-11-03']] as [$name, $date]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $org->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'created_by_user_id' => $owner->id, 'name' => $name, 'amount' => 100, 'currency_snapshot' => 'VND',
                'type' => 'expense', 'status' => 'settled', 'transaction_date' => $date]);
        }
        $base = '/organizations/TRANSACTION-FILTERS/transactions';
        $this->actingAs($owner)->get($base.'?search=Relevant&date_from=2026-12-01&date_to=2026-12-31&type=expense&account_id='.$account->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('items.data', 1)->where('items.data.0.name', 'Relevant invoice')
                ->where('filters.search', 'Relevant')->where('filters.account_id', (string) $account->id)
                ->where('summary_by_currency.VND.expense_total', '100.000'));
        $this->getJson($base.'?date_from=2026-12-31&date_to=2026-12-01')->assertUnprocessable();
        $csv = $this->get($base.'/export?search=Relevant&date_from=2026-12-01')->assertOk()->streamedContent();
        $this->assertStringContainsString('Relevant invoice', $csv);
        $this->assertStringNotContainsString('Other invoice', $csv);
        $this->assertStringNotContainsString('Relevant older', $csv);
    }

    public function test_view_only_member_cannot_validate_or_perform_write_actions(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $viewer = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Limited', 'code' => 'limited-actions']);
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'transaction-viewer', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $viewer->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($viewer, $org, $role->id);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Supplies']);
        $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $org->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'created_by_user_id' => $owner->id, 'name' => 'Recorded', 'amount' => 100, 'currency_snapshot' => 'VND',
            'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01']);
        $base = '/organizations/'.$org->code.'/transactions/'.$transaction->id;
        $this->actingAs($viewer)->putJson($base, [])->assertForbidden();
        $this->get('/organizations/'.$org->code.'/transactions/export')->assertForbidden();
        $this->postJson($base.'/pay', [])->assertForbidden();
        $this->deleteJson($base)->assertForbidden();
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'name' => 'Recorded', 'deleted_at' => null]);
    }

    public function test_export_respects_category_grants_and_includes_visible_archived_categories(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Export', 'code' => 'EXPORT-CATEGORIES']);
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'transaction-exporter', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.view', 'transactions.export']);
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $reader->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($reader, $org, $role->id);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => 'Wallet', 'currency' => 'VND']);
        foreach (['Visible historical', 'Hidden secret'] as $name) {
            $category = Category::create(['finance_scope_id' => $org->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => $name]);
            if ($name === 'Visible historical') {
                RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
                $leaf->delete();
            }
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $org->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'created_by_user_id' => $owner->id, 'name' => $name, 'amount' => 100, 'currency_snapshot' => 'VND',
                'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01']);
        }
        $csv = $this->actingAs($reader)->get('/organizations/EXPORT-CATEGORIES/transactions/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('Visible historical', $csv);
        $this->assertStringNotContainsString('Hidden secret', $csv);
    }

    public function test_detach_receipt_requires_scoped_update_and_keeps_object(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $viewer = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Receipt', 'code' => 'ORG-RECEIPT']);
        $ownerRole = Role::where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        $viewerRole = Role::create(['finance_scope_id' => $org->id, 'name' => 'receipt-reader', 'guard_name' => 'web']);
        $viewerRole->givePermissionTo('transactions.view');
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $viewer->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($viewer, $org, $viewerRole->id);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $category->id]);
        $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $org->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'created_by_user_id' => $owner->id, 'name' => 'Receipt transaction', 'amount' => 100, 'currency_snapshot' => 'VND',
            'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01']);
        $transaction->forceFill(['receipt_path' => 'receipt-staging/objects/test-receipt.pdf', 'receipt_original_name' => 'test.pdf',
            'receipt_mime' => 'application/pdf', 'receipt_size' => 10])->save();
        \Illuminate\Support\Facades\DB::table('receipt_objects')->insert(['id' => 'c6348994-271e-4f34-a290-b5d026611468',
            'finance_scope_id' => $org->id, 'transaction_id' => $transaction->id, 'storage_path' => $transaction->receipt_path,
            'file_digest' => str_repeat('a', 64), 'file_size' => 10, 'mime' => 'application/pdf', 'original_name' => 'test.pdf',
            'expires_at' => now()->addDays(2), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $path = '/organizations/ORG-RECEIPT/transactions/'.$transaction->id.'/receipt';
        $this->actingAs($viewer)->deleteJson($path)->assertForbidden();
        $this->assertNotNull($transaction->fresh()->receipt_path);
        $other = app(OrganizationScopeService::class)->create($owner, ['name' => 'Other receipt', 'code' => 'OTHER-RECEIPT']);
        $this->actingAs($owner)->deleteJson('/organizations/'.$other->code.'/transactions/'.$transaction->id.'/receipt')->assertNotFound();
        $lifecycle = app(\App\Services\Organizations\OrganizationLifecycleService::class);
        $lifecycle->update($owner, $org, $org->name, 'archived', $lifecycle->version($org));
        $this->deleteJson($path)->assertNotFound();
        $this->assertNotNull($transaction->fresh()->receipt_path);
        $lifecycle->update($owner, $org->fresh(), $org->name, 'active', $lifecycle->version($org->fresh()));
        $this->actingAs($owner)->delete($path)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($transaction->fresh()->receipt_path);
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => 'receipt-staging/objects/test-receipt.pdf']);
    }

    public function test_edit_pay_and_void_use_route_scope_and_current_grants(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $org = $service->create($owner, ['name' => 'One', 'code' => 'actions-one']);
        $other = $service->create($owner, ['name' => 'Two', 'code' => 'actions-two']);
        $role = Role::query()->where('finance_scope_id', $org->id)->firstOrFail();
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $org->id, 'created_by_user_id' => $owner->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expenses', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Supplies', 'depth' => 1, 'is_active' => true]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        $grant = RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $base = '/organizations/'.$org->code.'/transactions';
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Initial', 'amount' => 100, 'transaction_date' => '2026-12-01'];
        $this->actingAs($owner)->post($base, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::query()->where('name', 'Initial')->firstOrFail();
        $this->put($base.'/'.$transaction->id, [...$payload, 'name' => 'Edited'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'name' => 'Edited']);
        $this->putJson('/organizations/'.$other->code.'/transactions/'.$transaction->id, $payload)->assertNotFound();
        $this->deleteJson('/organizations/'.$other->code.'/transactions/'.$transaction->id)->assertNotFound();
        $this->post($base, [...$payload, 'type' => 'upcoming_expense', 'name' => 'Scheduled'])->assertRedirect()->assertSessionHasNoErrors();
        $scheduled = Transaction::query()->where('name', 'Scheduled')->firstOrFail();
        $paymentDate = now()->subDays(2)->toDateString();
        $this->postJson($base.'/'.$scheduled->id.'/pay', ['payment_date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_date');
        $this->assertSame('upcoming', $scheduled->fresh()->status);
        $this->post($base.'/'.$scheduled->id.'/pay', ['payment_date' => $paymentDate])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('settled', $scheduled->refresh()->status);
        $this->assertSame($paymentDate, $scheduled->transaction_date->toDateString());
        $this->post($base.'/'.$scheduled->id.'/pay', ['payment_date' => $paymentDate])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Transaction::query()->whereKey($scheduled->id)->count());
        $grant->delete();
        $this->deleteJson($base.'/'.$transaction->id)->assertNotFound();
        $this->assertNull($transaction->refresh()->deleted_at);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $this->delete($base.'/'.$transaction->id)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
    }
}
