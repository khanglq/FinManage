<?php

namespace Tests\Feature\Seeders;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Tests\TestCase;

class SeedModesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    public function test_default_seeder_creates_system_data_without_demo_data(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);

        $this->assertDatabaseHas('roles', ['name' => 'admin']);
        $this->assertDatabaseHas('roles', ['name' => 'user']);
        $this->assertGreaterThan(0, Role::where('name', 'admin')->firstOrFail()->permissions()->count());
        $this->assertDatabaseHas('settings', ['key' => 'application']);
        $this->assertSame('logo_finmanage.png', Setting::where('key', 'application')->firstOrFail()->value['logo']);
        $this->assertSame(0, User::count());
        $this->assertSame(0, Account::count());
        $this->assertSame(0, Category::count());
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, Budget::count());
        $this->assertSame(0, Goal::count());
    }

    public function test_demo_seeder_creates_system_and_demo_data(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);

        $this->assertDatabaseHas('roles', ['name' => 'admin']);
        $this->assertDatabaseHas('users', ['email' => 'admin@example.test']);
        $this->assertDatabaseHas('users', ['email' => 'user@example.test']);
        $this->assertSame(6, Account::count());
        $this->assertSame(10, Category::count());
        $this->assertSame(52, Transaction::count());
        $this->assertSame(5, Budget::count());
        $this->assertSame(4, Goal::count());
    }

    public function test_demo_users_can_view_their_own_personal_finance_data(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);

        foreach (['admin@example.test', 'user@example.test'] as $email) {
            $user = User::where('email', $email)->firstOrFail();

            $this->actingAs($user)->get('/personal/finance/accounts')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('accounts', 2));
            $this->get('/personal/finance/transactions')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('items.data', 2));
            $this->get('/personal/finance/budgets')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('budgets', 1));
            $this->get('/personal/finance/goals')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('goals', 1));
        }

        $this->artisan('db:seed', ['--class' => 'PersonalDemoSeeder', '--force' => true])->assertExitCode(0);
        $this->assertSame(6, Account::count());
        $this->assertSame(52, Transaction::count());
    }

    public function test_personal_demo_seeder_preserves_existing_personal_data(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $account = Account::where('account_number', 'DEMO-PERSONAL-CASH-'.$user->id)->firstOrFail();
        $account->update(['name' => 'Tên do người dùng thay đổi']);

        $this->artisan('db:seed', ['--class' => 'PersonalDemoSeeder', '--force' => true])->assertExitCode(0);
        $this->assertSame('Tên do người dùng thay đổi', $account->fresh()->name);
        $this->assertSame(6, Account::count());
    }

    public function test_personal_demo_seeder_skips_a_nonempty_personal_scope(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);
        $this->artisan('db:seed', ['--class' => 'UserSeeder', '--force' => true])->assertExitCode(0);
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Tài khoản đã có',
            'opening_balance' => '100000.000',
            'currency' => 'VND',
        ]);

        $this->artisan('db:seed', ['--class' => 'PersonalDemoSeeder', '--force' => true])->assertExitCode(0);

        $this->assertSame(1, Account::where('finance_scope_id', $scope->id)->count());
        $this->assertSame(0, Transaction::where('finance_scope_id', $scope->id)->count());
        $this->assertDatabaseHas('accounts', ['finance_scope_id' => $scope->id, 'name' => 'Tài khoản đã có']);
        $this->assertSame(3, Account::count());
    }

    public function test_demo_members_can_access_default_organization_with_scoped_roles(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $organization = \App\Models\FinanceScope::where('code', 'default-organization')->firstOrFail();
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $permissions = app(\App\Contracts\Auth\PermissionProvider::class);

        $this->assertSame($admin->id, $organization->owner_user_id);
        foreach ([$admin, $user] as $member) {
            $this->assertDatabaseHas('finance_scope_members', [
                'finance_scope_id' => $organization->id,
                'user_id' => $member->id,
                'status' => 'active',
            ]);
            $this->actingAs($member)->get('/organizations/default-organization/accounts')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('accounts', 2));
            $this->get('/organizations/default-organization/transactions')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('items.total', 48));
        }

        $this->assertTrue($permissions->canInScope($admin, $organization, 'organizations.members.manage'));
        $this->assertTrue($permissions->canInScope($user, $organization, 'transactions.create'));
        $this->assertTrue($permissions->canInScope($user, $organization, 'accounts.balance.view'));
        $this->assertFalse($permissions->canInScope($user, $organization, 'organizations.members.manage'));

        $this->artisan('db:seed', ['--class' => 'DemoOrganizationSeeder', '--force' => true])->assertExitCode(0);
        $this->assertSame(2, $organization->members()->where('status', 'active')->count());
        $this->assertCount(1, $permissions->roleIdsForUserInScope($admin, $organization));
        $this->assertCount(1, $permissions->roleIdsForUserInScope($user, $organization));

        $outsider = User::create([
            'name' => 'Outside user',
            'email' => 'outside@example.test',
            'password' => 'test-password',
            'status' => 'active',
        ]);
        $this->actingAs($outsider)->get('/organizations/default-organization/accounts')->assertNotFound();
    }

    public function test_organization_demo_budgets_have_currency_and_calculable_progress(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $organization = \App\Models\FinanceScope::where('code', 'default-organization')->firstOrFail();
        $budgets = Budget::where('finance_scope_id', $organization->id)->get();

        $this->assertCount(3, $budgets);
        foreach ($budgets as $budget) {
            $this->assertSame('VND', $budget->currency_snapshot);
            $this->assertSame(Budget::scopeKeyFor(null, $budget->sub_category_id), $budget->scope_key);
        }
        foreach (['admin@example.test', 'user@example.test'] as $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->actingAs($user)->get('/organizations/default-organization/budgets')
                ->assertOk()
                ->assertInertia(fn ($page) => $page->has('budgets', 3)
                    ->where('budgets.0.currency', 'VND')
                    ->where('budgets.0.progress_available', true)
                    ->where('budgets.1.progress_available', true)
                    ->where('budgets.2.progress_available', true));
        }
    }

    public function test_demo_organization_seeder_does_not_replace_an_existing_owner(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $organization = \App\Models\FinanceScope::where('code', 'default-organization')->firstOrFail();
        $otherOwner = User::create([
            'name' => 'Existing owner',
            'email' => 'owner@example.test',
            'password' => 'test-password',
            'status' => 'active',
        ]);
        $organization->update(['owner_user_id' => $otherOwner->id]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The default organization already has another owner.');
        app(\Database\Seeders\DemoOrganizationSeeder::class)->run();
    }

    public function test_demo_data_has_verified_users_and_complete_finance_relations(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);

        foreach (['admin@example.test', 'user@example.test'] as $email) {
            $this->assertNotNull(User::where('email', $email)->firstOrFail()->email_verified_at);
        }
        foreach (\App\Models\SubCategory::with('category')->get() as $subcategory) {
            $this->assertSame($subcategory->finance_scope_id, $subcategory->category->finance_scope_id);
            $this->assertSame('/'.$subcategory->id.'/', $subcategory->path);
        }
        foreach (Transaction::with(['account', 'subCategory.category'])->get() as $transaction) {
            $this->assertSame($transaction->finance_scope_id, $transaction->account->finance_scope_id);
            $this->assertSame($transaction->finance_scope_id, $transaction->subCategory->finance_scope_id);
            $this->assertSame($transaction->finance_scope_id, $transaction->subCategory->category->finance_scope_id);
            $this->assertSame($transaction->account->currency, $transaction->currency_snapshot);
        }
        foreach (Budget::with('subCategory')->get() as $budget) {
            $this->assertSame($budget->finance_scope_id, $budget->subCategory->finance_scope_id);
            $this->assertSame('VND', $budget->currency_snapshot);
            $this->assertSame(Budget::scopeKeyFor(null, $budget->sub_category_id), $budget->scope_key);
        }
        foreach (Goal::with('account')->get() as $goal) {
            $this->assertSame($goal->finance_scope_id, $goal->account->finance_scope_id);
        }
    }

    public function test_demo_finance_pages_and_reports_load_for_both_users(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $personalPages = [
            '/personal/finance',
            '/personal/finance/accounts',
            '/personal/finance/transactions',
            '/personal/finance/categories',
            '/personal/finance/budgets',
            '/personal/finance/goals',
            '/personal/finance/calendar',
            '/personal/finance/reports',
        ];
        $organizationPages = [
            '/organizations/default-organization/accounts',
            '/organizations/default-organization/transactions',
            '/organizations/default-organization/categories',
            '/organizations/default-organization/budgets',
            '/organizations/default-organization/goals',
            '/organizations/default-organization/calendar',
            '/organizations/default-organization/reports',
            '/organizations/default-organization/reports/accounts',
            '/organizations/default-organization/reports/categories',
            '/organizations/default-organization/reports/transactions',
            '/organizations/default-organization/reports/monthly',
            '/organizations/default-organization/reports/income-vs-expense',
        ];

        foreach (['admin@example.test', 'user@example.test'] as $email) {
            $user = User::where('email', $email)->firstOrFail();
            $this->actingAs($user);
            foreach ([...$personalPages, ...$organizationPages] as $page) {
                $this->get($page)->assertOk();
            }
            $this->get('/personal/finance/reports')->assertInertia(
                fn ($page) => $page->where('unknown_currency_count', 0)->has('rows', 2),
            );
            $this->get('/organizations/default-organization/transactions')->assertInertia(
                fn ($page) => $page->where('unknown_currency_count', 0)->where('items.total', 48),
            );
        }
    }

    public function test_verified_demo_user_can_accept_an_organization_invitation(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        \Illuminate\Support\Facades\Mail::fake();
        $owner = User::where('email', 'admin@example.test')->firstOrFail();
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $scope = app(\App\Services\Scopes\OrganizationScopeService::class)
            ->create($owner, ['name' => 'Tổ chức thử nghiệm', 'code' => 'DEMO-INVITE']);
        $role = Role::create([
            'finance_scope_id' => $scope->id,
            'name' => 'demo-invited-member',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo('accounts.view');
        $service = app(\App\Services\Organizations\OrganizationInvitationService::class);
        $invitation = $service->invite($scope, $user->email, $role->id, $owner);

        $service->accept($invitation->plainToken, $user);

        $this->assertDatabaseHas('finance_scope_members', [
            'finance_scope_id' => $scope->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
    }

    public function test_demo_subcategory_can_receive_a_child_with_correct_path(): void
    {
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $parent = \App\Models\SubCategory::where('name', 'Lunch')->firstOrFail();

        $this->actingAs($admin)->post('/organizations/default-organization/sub-categories', [
            'category_id' => $parent->category_id,
            'parent_id' => $parent->id,
            'name' => 'Lunch detail',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $child = \App\Models\SubCategory::where('parent_id', $parent->id)->where('name', 'Lunch detail')->firstOrFail();
        $this->assertSame('/'.$parent->id.'/'.$child->id.'/', $child->path);
        $this->assertSame(2, $child->depth);
    }

    public function test_seeding_does_not_mark_existing_unverified_accounts_as_verified(): void
    {
        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);
        $existing = User::create([
            'name' => 'Existing account',
            'email' => 'admin@example.test',
            'password' => 'test-password',
            'status' => 'active',
        ]);

        $this->artisan('db:seed', ['--class' => 'UserSeeder', '--force' => true])->assertExitCode(0);

        $this->assertNull($existing->fresh()->email_verified_at);
        $this->assertNotNull(User::where('email', 'user@example.test')->firstOrFail()->email_verified_at);
    }

    public function test_demo_seeding_does_not_reuse_or_modify_matching_personal_records(): void
    {
        $owner = User::create([
            'name' => 'Existing user', 'email' => 'existing@example.test',
            'password' => 'test-password', 'status' => 'active',
        ]);
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = Account::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Existing account', 'account_number' => 'CASH-001',
            'opening_balance' => '123.000', 'currency' => 'VND',
        ]);
        $category = Category::create([
            'finance_scope_id' => $scope->id, 'name' => 'Food', 'type' => 'expense', 'is_active' => true,
        ]);
        $sub = \App\Models\SubCategory::create([
            'finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Lunch', 'is_active' => true,
        ]);
        app(\App\Services\Categories\CategoryTreeService::class)->finalizePath($sub);
        $transaction = Transaction::recordForCurrency('VND', [
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $sub->id,
            'reference' => 'SEED-SETTLED-0', 'type' => 'expense', 'status' => 'settled',
            'name' => 'Existing transaction', 'amount' => '12.000', 'transaction_date' => now()->toDateString(),
        ]);
        $goal = Goal::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
            'name' => 'Emergency Fund', 'opening_amount' => '0.000', 'target_amount' => '100.000',
            'deposit_amount' => '0.000', 'target_date' => now()->addMonth()->toDateString(), 'status' => 'active',
        ]);

        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);
        $organization = \App\Models\FinanceScope::where('code', 'default-organization')->firstOrFail();

        // Repeating the full demo seed must also keep other scopes intact.
        $this->artisan('db:seed', ['--class' => 'DemoSeeder', '--force' => true])->assertExitCode(0);

        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'finance_scope_id' => $scope->id, 'name' => 'Existing account']);
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'finance_scope_id' => $scope->id]);
        $this->assertDatabaseHas('sub_categories', ['id' => $sub->id, 'finance_scope_id' => $scope->id, 'category_id' => $category->id]);
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'finance_scope_id' => $scope->id, 'name' => 'Existing transaction']);
        $this->assertDatabaseHas('goals', ['id' => $goal->id, 'finance_scope_id' => $scope->id]);
        $this->assertSame(2, Account::where('finance_scope_id', $organization->id)->count());
        $this->assertSame(48, Transaction::where('finance_scope_id', $organization->id)->count());
        foreach (Transaction::where('finance_scope_id', $organization->id)->with(['account', 'subCategory'])->get() as $demo) {
            $this->assertSame($organization->id, $demo->account->finance_scope_id);
            $this->assertSame($organization->id, $demo->subCategory->finance_scope_id);
        }
        foreach (Budget::where('finance_scope_id', $organization->id)->with('subCategory')->get() as $budget) {
            $this->assertSame($organization->id, $budget->subCategory->finance_scope_id);
        }
        $this->assertDatabaseMissing('role_category_permissions', ['category_id' => $category->id]);
    }
}
