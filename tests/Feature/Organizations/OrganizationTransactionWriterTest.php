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
use App\Services\Receipts\ReceiptStagingFeature;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\TransactionReceiptService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationTransactionWriterTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_transaction_accepts_explicit_local_time_when_midnight_is_skipped(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($user, ['name' => 'DST organization', 'code' => 'dst-org', 'business_timezone' => 'America/Sao_Paulo']);
        $role = Role::query()->where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        $role->givePermissionTo(['transactions.create', 'transactions.view']);
        $account = Account::create(['finance_scope_id' => $org->id, 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Leaf', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Org DST gap', 'amount' => '100', 'transaction_date' => '2018-11-04', 'scope_settings_version' => 0,
            'date_resolutions' => ['transaction_date' => ['time' => '01:00:00', 'offset_seconds' => -7200]]];
        $params = ['date' => '2018-11-04', 'time' => '01:00:00', 'scope_settings_version' => 0];
        $this->actingAs($user)->getJson('/organizations/'.$org->code.'/date-resolution?'.http_build_query($params))
            ->assertOk()->assertJsonPath('timezone', 'America/Sao_Paulo')->assertJsonCount(1, 'candidates');
        $this->getJson('/organizations/'.$org->code.'/date-resolution?'.http_build_query([...$params, 'scope_settings_version' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->actingAs($user)->postJson('/organizations/'.$org->code.'/transactions', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $transaction = Transaction::query()->where('finance_scope_id', $org->id)->where('name', 'Org DST gap')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $org->id, 'entity_type' => 'transaction',
            'entity_id' => $transaction->id, 'field_key' => 'transaction_date', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -7200, 'instant_utc' => '2018-11-04 03:00:00.000000']);
        $outsider = User::factory()->create(['status' => 'active']);
        $this->actingAs($outsider)->getJson('/organizations/'.$org->code.'/date-resolution?'.http_build_query($params))->assertNotFound();
    }

    public function test_organization_transaction_forms_reject_obsolete_scope_settings(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $org = app(OrganizationScopeService::class)->create($user, ['name' => 'Timezone test', 'code' => 'tz-org']);
        $role = Role::query()->where('finance_scope_id', $org->id)->where('name', 'organization-owner')->firstOrFail();
        $role->givePermissionTo(['transactions.create', 'transactions.update', 'transactions.view', 'transactions.pay']);
        $account = Account::create(['finance_scope_id' => $org->id, 'created_by_user_id' => $user->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Leaf', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Old organization form', 'amount' => '100', 'transaction_date' => '2026-12-01'];
        $url = '/organizations/'.$org->code.'/transactions';
        $this->actingAs($user)->post($url, $payload)->assertSessionHasNoErrors();
        $transaction = Transaction::where('name', 'Old organization form')->firstOrFail();
        $this->post($url, [...$payload, 'type' => 'upcoming_expense', 'name' => 'Organization scheduled'])->assertSessionHasNoErrors();
        $scheduled = Transaction::where('name', 'Organization scheduled')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $org->id)->update(['settings_version' => 1]);
        $this->postJson($url, [...$payload, 'name' => 'Rejected organization create', 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($url.'/'.$transaction->id, [...$payload, 'name' => 'Rejected organization edit', 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('Old organization form', $transaction->fresh()->name);
        $payment = ['account_id' => $account->id, 'payment_date' => '2026-12-01'];
        $this->postJson($url.'/'.$scheduled->id.'/pay', [...$payment, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('upcoming', $scheduled->fresh()->status);
        $this->post($url.'/'.$scheduled->id.'/pay', [...$payment, 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->post($url.'/'.$scheduled->id.'/pay', [...$payment, 'scope_settings_version' => 0])->assertSessionHasNoErrors();
        $injected = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$injected, $org): void {
            if ($injected || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            if (! collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame) => ($frame['class'] ?? null) === \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class)) return;
            $active = \Inertia\Inertia::getShared('activeScope');
            if (! is_array($active) || ($active['kind'] ?? null) !== 'organization' || (int) ($active['id'] ?? 0) !== (int) $org->id) return;
            $active['settingsVersion'] = 0;
            \Inertia\Inertia::share('activeScope', $active);
            $injected = true;
        });
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('activeScope.settingsVersion', 1));
        $this->assertTrue($injected);
        $this->put($url.'/'.$transaction->id, [...$payload, 'name' => 'Fresh organization form', 'scope_settings_version' => 1])->assertSessionHasNoErrors();
        $this->assertSame('Fresh organization form', $transaction->fresh()->name);
    }

    public function test_system_role_alone_cannot_access_default_organization_finance(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => 0,
            'name' => 'system-finance-test',
            'guard_name' => 'web',
            'slug' => 'system-finance-test',
            'is_system' => false,
        ]);
        $role->givePermissionTo(['projects.view', 'transactions.view', 'transactions.create']);
        app(PermissionProvider::class)->runInSystem(fn () => $user->assignRole($role));

        $this->actingAs($user)->get("/organizations/{$organization->code}/transactions")->assertForbidden();
        $this->postJson("/organizations/{$organization->code}/transactions", [])->assertForbidden();
    }

    public function test_default_organization_target_accepts_scoped_writer_and_category_grant(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'default-org-recorder',
            'guard_name' => 'web',
            'slug' => 'default-org-recorder',
            'is_system' => false,
        ]);
        $role->givePermissionTo(['transactions.create', 'transactions.view']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        $systemRole = Role::create([
            'name' => 'system-project-viewer',
            'guard_name' => 'web',
            'finance_scope_id' => 0,
            'slug' => 'system-project-viewer',
            'is_system' => false,
        ]);
        $systemRole->givePermissionTo('projects.view');
        app(PermissionProvider::class)->runInSystem(fn () => $user->assignRole($systemRole));
        FinanceScopeMember::create([
            'finance_scope_id' => $organization->id,
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $account = Account::create([
            'finance_scope_id' => $organization->id,
            'created_by_user_id' => $user->id,
            'name' => 'Default wallet',
            'currency' => 'VND',
            'opening_balance' => '0',
            'is_active' => true,
        ]);
        $category = Category::create([
            'finance_scope_id' => $organization->id,
            'name' => 'Default expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $leaf = SubCategory::create([
            'finance_scope_id' => $organization->id,
            'category_id' => $category->id,
            'name' => 'Default supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        config(['finmanage.organization_writer_scope_ids' => []]);

        $this->actingAs($user)->post("/organizations/{$organization->code}/transactions", [
            'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'type' => 'expense',
            'name' => 'Default organization expense',
            'amount' => '100000',
            'transaction_date' => '2026-12-01',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', [
            'finance_scope_id' => $organization->id,
            'name' => 'Default organization expense',
        ]);
        $this->get("/organizations/{$organization->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Transactions')
                ->where('organization.id', $organization->id)
                ->where('organizationTransactionsEnabled', true)
                ->where('activeScope.capabilities', fn ($permissions) => collect($permissions)->contains('transactions.view'))
                ->where('items.data.0.type', 'expense')
                ->where('items.data.0.status', 'settled')
                ->where('items.data.0.name', 'Default organization expense'));
    }

    public function test_named_organization_records_the_transaction_in_the_route_scope(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $first = app(OrganizationScopeService::class)->create($user, ['name' => 'First', 'code' => 'first-org']);
        $second = app(OrganizationScopeService::class)->create($user, ['name' => 'Second', 'code' => 'second-org']);
        $this->assertTrue(app(ReceiptStagingFeature::class)->enabled($second->id));
        $role = Role::query()->where('finance_scope_id', $second->id)->where('name', 'organization-owner')->firstOrFail();
        $role->givePermissionTo(['transactions.create', 'transactions.view']);

        $account = Account::create([
            'finance_scope_id' => $second->id,
            'created_by_user_id' => $user->id,
            'name' => 'Second wallet',
            'currency' => 'VND',
            'opening_balance' => '0',
            'is_active' => true,
        ]);
        $category = Category::create([
            'finance_scope_id' => $second->id,
            'name' => 'Second expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $leaf = SubCategory::create([
            'finance_scope_id' => $second->id,
            'category_id' => $category->id,
            'name' => 'Supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        config(['finmanage.organization_writer_scope_ids' => []]);

        $payload = [
            'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'type' => 'expense',
            'name' => 'Named organization expense',
            'amount' => '100000',
            'transaction_date' => '2026-12-01',
        ];

        $this->actingAs($user)->post("/organizations/{$second->code}/transactions", $payload)
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'finance_scope_id' => $second->id,
            'account_id' => $account->id,
            'sub_category_id' => $leaf->id,
            'name' => 'Named organization expense',
            'amount' => '100000',
        ]);
        $this->assertSame(0, Transaction::query()->where('finance_scope_id', $first->id)->count());
        $this->assertSame(1, Transaction::query()->where('name', 'Named organization expense')->count());
        $this->get("/organizations/{$second->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Transactions')
                ->where('organization.id', $second->id)
                ->has('items.data', 1)
                ->where('items.data.0.name', 'Named organization expense'));
        $record = Transaction::query()->where('name', 'Named organization expense')->firstOrFail();
        $receiptId = (string) \Illuminate\Support\Str::uuid();
        $receiptPath = 'receipt-staging/objects/'.$receiptId.'.bin';
        $root = sys_get_temp_dir().'/org-receipt-'.$receiptId;
        mkdir($root.'/receipt-staging/objects', 0777, true);
        file_put_contents($root.'/'.$receiptPath, 'organization receipt');
        config(['filesystems.disks.local.root' => $root]);
        \Illuminate\Support\Facades\Storage::forgetDisk('local');
        $record->update(['receipt_path' => $receiptPath, 'receipt_original_name' => 'test.png']);
        \Illuminate\Support\Facades\DB::table('receipt_objects')->insert([
            'id' => $receiptId, 'finance_scope_id' => $second->id, 'transaction_id' => $record->id,
            'storage_path' => $receiptPath, 'file_digest' => hash_file('sha256', $root.'/'.$receiptPath),
            'file_size' => filesize($root.'/'.$receiptPath), 'mime' => 'image/png', 'original_name' => 'test.png',
            'expires_at' => now()->addHours(48), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get("/organizations/{$second->code}/transactions/{$record->id}/receipt")->assertOk();
        Role::query()->where('finance_scope_id', $first->id)->where('name', 'organization-owner')
            ->firstOrFail()->givePermissionTo('transactions.view');
        $this->get("/organizations/{$first->code}/transactions/{$record->id}/receipt")->assertNotFound();

        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Forged owner',
            'finance_scope_id' => $first->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('finance_scope_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Forged owner']);

        $foreignAccount = Account::create([
            'finance_scope_id' => $first->id,
            'created_by_user_id' => $user->id,
            'name' => 'First wallet',
            'currency' => 'VND',
            'opening_balance' => '0',
            'is_active' => true,
        ]);
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Foreign account',
            'account_id' => $foreignAccount->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Foreign account']);

        $foreignCategory = Category::create([
            'finance_scope_id' => $first->id,
            'name' => 'First expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $foreignLeaf = SubCategory::create([
            'finance_scope_id' => $first->id,
            'category_id' => $foreignCategory->id,
            'name' => 'Other supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Foreign category',
            'sub_category_id' => $foreignLeaf->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Foreign category']);

        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Wrong currency',
            'expected_account_currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Wrong currency']);

        $membership = FinanceScopeMember::query()
            ->where('finance_scope_id', $second->id)->where('user_id', $user->id)->firstOrFail();
        $membership->update(['status' => 'inactive']);
        $this->get("/organizations/{$second->code}/transactions")->assertForbidden();
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Inactive member',
        ])->assertForbidden();
        $this->assertDatabaseMissing('transactions', ['name' => 'Inactive member']);
        $membership->update(['status' => 'active']);

        $account->update(['is_active' => false]);
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Archived account',
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Archived account']);
        $account->update(['is_active' => true]);

        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Wrong category direction',
            'type' => 'income',
        ])->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Wrong category direction']);

        SubCategory::create([
            'finance_scope_id' => $second->id,
            'category_id' => $category->id,
            'parent_id' => $leaf->id,
            'name' => 'Child',
            'depth' => 2,
            'path' => "/{$leaf->id}/999/",
            'is_active' => true,
        ]);
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Parent category',
        ])->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->assertDatabaseMissing('transactions', ['name' => 'Parent category']);
        $this->get("/organizations/{$second->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('sub_categories.1')
                ->where('sub_categories.0.name', 'Child'));

        $reader = User::factory()->create(['status' => 'active']);
        $readerRole = Role::create([
            'finance_scope_id' => $second->id,
            'name' => 'organization-reader',
            'guard_name' => 'web',
            'slug' => 'second-org-reader',
            'is_system' => false,
        ]);
        $readerRole->givePermissionTo(['projects.view', 'transactions.view']);
        app(PermissionProvider::class)->assignRole($reader, $second, $readerRole->id);
        FinanceScopeMember::create([
            'finance_scope_id' => $second->id,
            'user_id' => $reader->id,
            'status' => 'active',
        ]);
        $this->actingAs($reader)->get("/organizations/{$second->code}/transactions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_create', false));
        $this->actingAs($reader)->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'name' => 'Reader cannot write',
        ])->assertForbidden();
        $this->assertDatabaseMissing('transactions', ['name' => 'Reader cannot write']);
        $this->postJson("/organizations/{$second->code}/transactions", [
            ...$payload,
            'account_id' => 99999999,
        ])->assertForbidden();

        $this->actingAs($user)->get("/organizations/{$second->code}/transactions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('organizationTransactionsEnabled', true));
    }
}
