<?php

namespace Tests\Feature\Phase1;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Identity\EmailVerificationService;
use App\Contracts\Auth\PermissionProvider;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PhaseOneParityTest extends TestCase
{
    use RefreshDatabase;

    private function authorizeDefaultOrganization(User $user): void
    {
        $this->seed(PermissionSeeder::class);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        FinanceScopeMember::firstOrCreate([
            'finance_scope_id' => $organization->id,
            'user_id' => $user->id,
        ], ['status' => 'active']);
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'phase-one-finance-owner',
            'slug' => 'phase-one-finance-owner',
            'guard_name' => 'web',
            'is_system' => false,
        ]);
        $role->givePermissionTo(OrganizationScopeService::OWNER_PERMISSIONS);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        foreach (Category::query()->where('finance_scope_id', $organization->id)->get() as $category) {
            RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
    }

    public function test_phase_one_legacy_parity_pages_are_available(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->authorizeDefaultOrganization($user);

        foreach ([
            '/organizations/default-organization/calendar',
            '/organizations/default-organization/reports/income',
            '/organizations/default-organization/reports/expense',
            '/organizations/default-organization/reports/upcoming-income',
            '/organizations/default-organization/reports/upcoming-expense',
            '/organizations/default-organization/reports/income-vs-expense',
            '/organizations/default-organization/reports/monthly',
        ] as $path) {
            $this->actingAs($user)->get($path)->assertOk();
        }
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $this->actingAs($admin)->get('/settings/users')->assertOk();
    }

    public function test_seeded_accounts_are_shared_master_data(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class);
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $account = Account::query()->firstOrFail();
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $this->assertNotNull($account->created_by_user_id);

        $this->actingAs($user)->get('/organizations/default-organization/accounts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounts/Index')
                ->has('accounts', 2));

        $this->actingAs($user)->put('/organizations/default-organization/accounts/'.$account->id, [
            'name' => 'Shared wallet',
            'account_number' => $account->account_number,
            'opening_balance' => $account->opening_balance,
            'type' => $account->type,
            'currency' => $account->currency,
            'description' => 'Shared master data',
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('accounts', [
            'id' => $account->id,
            'created_by_user_id' => $account->created_by_user_id,
            'name' => 'Shared wallet',
        ]);
    }

    public function test_new_accounts_are_created_as_shared_master_data(): void
    {
        $user = User::factory()->create();
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $this->actingAs($user)->post('/organizations/default-organization/accounts', [
            'name' => 'Shared bank',
            'account_number' => 'SHARED-001',
            'opening_balance' => '100.000',
            'type' => 'bank',
            'currency' => 'VND',
            'description' => 'Shared account',
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('accounts', [
            'created_by_user_id' => $user->id,
            'account_number' => 'SHARED-001',
        ]);
    }

    public function test_core_resources_can_be_updated_and_soft_deleted(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '10.000']);
        $incomeCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $incomeSubCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $incomeCategory->id, 'name' => 'Salary']);
        $expenseCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Expense', 'type' => 'expense']);
        $expenseSubCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $expenseCategory->id, 'name' => 'Food']);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $incomeSubCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Salary',
            'amount' => '100.000',
            'transaction_date' => '2026-01-10',
        ]);
        $budget = Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'sub_category_id' => $expenseSubCategory->id,
            'period_start' => '2026-01-01',
            'amount' => '500.000',
        ]);
        $goal = Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'name' => 'Emergency fund',
            'opening_amount' => '50.000',
            'target_amount' => '1000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $this->actingAs($user)->put('/organizations/default-organization/accounts/'.$account->id, [
            'name' => 'Main wallet',
            'account_number' => 'ACC-001',
            'opening_balance' => '20.000',
            'type' => 'cash',
            'currency' => 'VND',
            'description' => 'Updated account',
            'is_active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('accounts', ['id' => $account->id, 'name' => 'Main wallet']);

        $this->actingAs($user)->put('/organizations/default-organization/transactions/'.$transaction->id, [
            'account_id' => $account->id,
            'sub_category_id' => $expenseSubCategory->id,
            'type' => 'expense',
            'name' => 'Lunch',
            'amount' => '25.000',
            'transaction_date' => '2026-01-11',
            'due_date' => null,
            'reference' => 'R-1',
            'description' => 'Updated transaction',
        ])->assertRedirect();
        $this->assertDatabaseHas('transactions', ['id' => $transaction->id, 'type' => 'expense', 'name' => 'Lunch']);

        $this->actingAs($user)->put('/organizations/default-organization/budgets/'.$budget->id, [
            'sub_category_id' => $expenseSubCategory->id,
            'period_start' => '2026-02-01',
            'amount' => '600.000',
            'is_active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('budgets', ['id' => $budget->id, 'amount' => '600.000']);

        $this->actingAs($user)->put('/organizations/default-organization/goals/'.$goal->id, [
            'account_id' => $account->id,
            'name' => 'Emergency fund updated',
            'opening_amount' => '75.000',
            'target_amount' => '1500.000',
            'deposit_amount' => '0.000',
            'target_date' => '2026-12-31',
            'status' => 'active',
            'description' => 'Updated goal',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('goals', ['id' => $goal->id, 'name' => 'Emergency fund updated']);

        $this->actingAs($user)->delete('/organizations/default-organization/transactions/'.$transaction->id)->assertRedirect();
        $this->actingAs($user)->delete('/organizations/default-organization/budgets/'.$budget->id)->assertRedirect();
        $this->actingAs($user)->delete('/organizations/default-organization/goals/'.$goal->id)->assertRedirect();

        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->assertSoftDeleted('budgets', ['id' => $budget->id]);
        $this->assertSoftDeleted('goals', ['id' => $goal->id]);
    }

    public function test_category_and_subcategory_can_be_updated_and_deleted(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Old income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Old sub']);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $this->actingAs($user)->put('/organizations/default-organization/categories/'.$category->id, [
            'name' => 'New income',
            'type' => 'income',
            'description' => 'Updated',
            'color' => '#198754',
            'icon' => 'wallet',
            'is_active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'New income']);

        $this->actingAs($user)->put('/organizations/default-organization/sub-categories/'.$subCategory->id, [
            'category_id' => $category->id,
            'name' => 'New sub',
            'description' => 'Updated sub',
            'color' => '#0d6efd',
            'icon' => 'tag',
            'is_active' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('sub_categories', ['id' => $subCategory->id, 'name' => 'New sub']);

        $this->actingAs($user)->delete('/organizations/default-organization/sub-categories/'.$subCategory->id)->assertRedirect();
        $this->actingAs($user)->delete('/organizations/default-organization/categories/'.$category->id)->assertRedirect();

        $this->assertSoftDeleted('sub_categories', ['id' => $subCategory->id]);
        $this->assertSoftDeleted('categories', ['id' => $category->id]);
    }

    public function test_account_detail_contains_monthly_activity_report(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-30 12:00:00'));
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Salary']);
        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Salary',
            'amount' => '100.000',
            'transaction_date' => now()->toDateString(),
        ]);
        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'pending',
            'name' => 'Pending payment',
            'amount' => '30.000',
            'transaction_date' => now()->toDateString(),
        ]);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $this->actingAs($user)->get('/organizations/default-organization/accounts/'.$account->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounts/Show')
                ->where('account.current_balance', '100.000')
                ->has('monthly_activity', 6)
                ->where('monthly_activity.5.income', '100.000')
                ->where('monthly_activity.5.expense', '0.000'));
    }

    public function test_csv_import_export_and_calendar_events_work(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Salary']);
        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'status' => 'settled',
            'name' => 'Existing income',
            'amount' => '100.000',
            'transaction_date' => '2026-01-10',
        ]);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        $csv = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n"
            .$account->id.','.$subCategory->id.",income,Imported salary,125.000,2026-01-11,,CSV-1,Imported row\n";

        $batch = $this->actingAs($user)->postJson('/organizations/default-organization/transactions/import/preview', [
            'csvfile' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ])->assertCreated()->assertJsonPath('status', 'ready');
        $this->postJson('/organizations/default-organization/transactions/import/'.$batch->json('id').'/commit', ['digest' => $batch->json('digest')])
            ->assertOk()->assertJsonPath('status', 'committed');
        $this->assertDatabaseHas('transactions', ['name' => 'Imported salary', 'reference' => 'CSV-1']);

        $this->actingAs($user)->get('/organizations/default-organization/transactions/export?type=income')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->actingAs($user)->get('/organizations/default-organization/calendar/events')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Imported salary', 'start' => '2026-01-11']);
    }

    public function test_csv_import_rejects_invalid_rows_and_rolls_back_the_file(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Salary']);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);
        $csv = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n"
            .$account->id.','.$subCategory->id.",income,Valid row,125.000,2026-01-11,,CSV-VALID,Valid row\n"
            .$account->id.','.$subCategory->id.",income,Invalid row,-10.000,2026-01-12,,CSV-INVALID,Invalid row\n";

        $batch = $this->actingAs($user)->postJson('/organizations/default-organization/transactions/import/preview', [
            'csvfile' => UploadedFile::fake()->createWithContent('transactions.csv', $csv),
        ])->assertCreated()->assertJsonPath('status', 'invalid');
        $this->postJson('/organizations/default-organization/transactions/import/'.$batch->json('id').'/commit', ['digest' => $batch->json('digest')])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('transactions', ['reference' => 'CSV-VALID']);
        $this->assertDatabaseMissing('transactions', ['reference' => 'CSV-INVALID']);
    }

    public function test_transaction_report_can_search_by_name_or_reference(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Income', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Salary']);
        $this->authorizeAsAdmin($user);
        $this->authorizeDefaultOrganization($user);

        foreach ([
            ['name' => 'Needle salary', 'reference' => 'REF-NEEDLE'],
            ['name' => 'Other income', 'reference' => 'REF-OTHER'],
        ] as $row) {
            Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
                'created_by_user_id' => $user->id,
                'account_id' => $account->id,
                'sub_category_id' => $subCategory->id,
                'type' => 'income',
                'status' => 'settled',
                'name' => $row['name'],
                'reference' => $row['reference'],
                'amount' => '100.000',
                'transaction_date' => now()->toDateString(),
            ]);
        }

        $this->actingAs($user)->get('/organizations/default-organization/reports/transactions?search=NEEDLE')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.name', 'Needle salary'));
    }

    public function test_settings_profile_and_user_management_work(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $this->authorizeAsAdmin($admin);
        $role = Role::create([
            'name' => 'manager',
            'slug' => 'manager',
            'guard_name' => 'web',
            'display_name' => 'Manager',
        ]);
        Setting::create(['key' => 'application', 'value' => ['company' => 'Old Company', 'currency' => 'USD']]);

        $this->actingAs($admin)->patch('/settings/application', [
            'catalog_version' => 1,
            'company' => 'New Company',
            'currency' => 'VND',
            'date_format' => 'Y-m-d',
            'language' => 'vi',
        ])->assertRedirect();
        $this->assertDatabaseHas('settings', ['key' => 'application']);
        $this->assertSame('New Company', Setting::where('key', 'application')->firstOrFail()->value['company']);

        $this->actingAs($admin)->patch('/settings/profile', [
            'name' => 'Admin Updated',
            'email' => 'admin-updated@example.test',
            'phone' => '0900000000',
            'password' => '',
            'current_password' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin@example.test']);
        $delivery = DB::table('email_verification_deliveries')->where('user_id', $admin->id)->latest('id')->first();
        app(EmailVerificationService::class)->confirm($admin, Crypt::decryptString($delivery->encrypted_token));
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => 'admin-updated@example.test']);

        $this->actingAs($admin)->post('/settings/users', [
            'name' => 'Managed User',
            'email' => 'managed@example.test',
            'phone' => '0911111111',
            'status' => 'active',
            'password' => 'password',
            'roles' => [$role->id],
        ])->assertRedirect();

        $managed = User::where('email', 'managed@example.test')->firstOrFail();
        $this->assertTrue($managed->roles()->whereKey($role->id)->exists());

        $this->actingAs($admin)->patch('/settings/users/'.$managed->id, [
            'name' => 'Managed User Updated',
            'email' => 'managed-updated@example.test',
            'phone' => '0922222222',
            'status' => 'inactive',
            'password' => '',
            'roles' => [],
        ])->assertRedirect();
        $this->assertDatabaseHas('users', ['id' => $managed->id, 'status' => 'inactive']);

        $this->actingAs($admin)->delete('/settings/users/'.$managed->id)->assertRedirect();
        $this->assertSoftDeleted('users', ['id' => $managed->id]);
    }

    public function test_application_settings_can_update_legacy_logo(): void
    {
        $admin = User::factory()->create(['name' => 'Admin']);
        $this->authorizeAsAdmin($admin);

        $this->actingAs($admin)->patch('/settings/application', [
            'catalog_version' => 1,
            'company' => 'CVN Finance',
            'currency' => 'VND',
            'date_format' => 'd/m/Y',
            'language' => 'vi',
            'logo' => UploadedFile::fake()->image('legacy-logo.png'),
        ])->assertRedirect();

        $application = Setting::where('key', 'application')->firstOrFail()->value;

        $this->assertArrayHasKey('logo', $application);
        $this->assertStringStartsWith('logo_', $application['logo']);
        $this->assertTrue(File::exists(public_path('upload/'.$application['logo'])));

        $this->actingAs($admin)->get('/settings/profile')->assertOk();

        File::delete(public_path('upload/'.$application['logo']));
    }

    public function test_application_without_a_configured_logo_uses_default_brand_mark(): void
    {
        $user = User::factory()->create();
        $this->authorizeAsAdmin($user);

        Setting::create([
            'user_id' => null,
            'key' => 'application',
            'value' => [
                'company' => 'Legacy Finance',
                'currency' => 'VND',
                'language' => 'vi',
            ],
        ]);

        $this->actingAs($user)->get('/personal/finance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('app.logo', null)
                ->where('app.logo_url', null));
    }
}
