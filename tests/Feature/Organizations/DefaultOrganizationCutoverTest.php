<?php

namespace Tests\Feature\Organizations;

use App\Actions\Transactions\CreateTransaction;
use App\Actions\Transactions\UpdateTransaction;
use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DefaultOrganizationCutoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_explicit_organization_and_personal_reads_do_not_create_the_default_organization(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('type', 'organization')
            ->where('code', DefaultOrganizationScopeService::CODE)->delete();
        $actor = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\OrganizationScopeService::class)->create($actor, [
            'name' => 'Explicit organization', 'code' => 'EXPLICIT-ORG', 'description' => 'Test organization',
        ]);
        $this->assertDatabaseMissing('finance_scopes', ['type' => 'organization', 'code' => DefaultOrganizationScopeService::CODE]);
        $this->actingAs($actor)->get('/organizations/'.$organization->code.'/transactions')->assertOk();
        $this->get('/personal/finance')->assertOk();
        $this->assertDatabaseMissing('finance_scopes', ['type' => 'organization', 'code' => DefaultOrganizationScopeService::CODE]);
    }

    public function test_default_organization_transaction_routes_enforce_permission_before_validation(): void
    {
        foreach (['transactions.view', 'transactions.create', 'transactions.import'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $actor = User::factory()->create(['status' => 'active']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'view-only-cutover', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);

        $this->actingAs($actor)->get('/organizations/default-organization/transactions')->assertOk();
        $this->postJson('/organizations/default-organization/transactions', [])->assertForbidden();
        $this->get('/organizations/default-organization/transactions/import-template')->assertForbidden();
    }

    public function test_active_scoped_member_can_write_default_organization(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        foreach (['transactions.create', 'transactions.view', 'transactions.update', 'transactions.pay', 'projects.view'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'b06-scoped-'.$tag, 'slug' => 'b06-scoped-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.create', 'transactions.view', 'transactions.update', 'transactions.pay']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active', 'joined_at' => now()]);
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id, 'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $tag, 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $tag, 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $leaf->update(['path' => '/'.$leaf->id.'/']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $url = '/organizations/'.$scope->code.'/transactions';
        $this->actingAs($actor)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('can_create', true));
        $this->get('/transactions')->assertNotFound();
        $this->post($url, ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'name' => $tag, 'amount' => '1000', 'transaction_date' => '2026-11-20'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', ['name' => $tag, 'finance_scope_id' => $scope->id]);
        $data = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'name' => $tag.' global', 'amount' => '1000', 'transaction_date' => '2026-11-20'];
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $record = Transaction::where('name', $data['name'])->firstOrFail();
        $this->deleteJson($url.'/'.$record->id)->assertForbidden();
        $this->assertDatabaseHas('transactions', ['id' => $record->id, 'deleted_at' => null]);
        $this->put($url.'/'.$record->id, [...$data, 'amount' => '2000'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2000.000', $record->fresh()->amount);
        $scheduled = [...$data, 'name' => $tag.' upcoming', 'type' => 'upcoming_expense', 'due_date' => '2026-12-20'];
        $this->post($url, $scheduled)->assertRedirect()->assertSessionHasNoErrors();
        $upcoming = Transaction::where('name', $scheduled['name'])->firstOrFail();
        $this->post($url.'/'.$upcoming->id.'/pay', ['account_id' => $account->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('settled', $upcoming->fresh()->status);
        $this->post($url.'/'.$upcoming->id.'/pay', ['account_id' => $account->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('settled', $upcoming->fresh()->status);
        $wrapped = app(CreateTransaction::class)->handle($actor, $scope, [...$data, 'name' => $tag.' direct']);
        $wrapped = app(UpdateTransaction::class)->handle($actor, $scope, $wrapped, [...$data, 'name' => $tag.' direct', 'amount' => '3000']);
        $this->assertSame('3000.000', $wrapped->amount);

        $other = app(\App\Services\Scopes\OrganizationScopeService::class)->create($actor,
            ['name' => 'Other scope', 'code' => 'OTHER-'.strtoupper(Str::random(8))]);
        try {
            app(UpdateTransaction::class)->handle($actor, $other, $wrapped, [...$data, 'amount' => '9000']);
            $this->fail('Updating a transaction through another organization must fail.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('3000.000', $wrapped->fresh()->amount);
        }
        try {
            app(\App\Actions\Transactions\PayUpcomingTransaction::class)->handle($actor, $other, $upcoming);
            $this->fail('Paying a transaction through another organization must fail.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('settled', $upcoming->fresh()->status);
            $this->assertSame($scope->id, $upcoming->fresh()->finance_scope_id);
        }
    }

    public function test_system_role_does_not_grant_default_organization_finance_access(): void
    {
        foreach (['transactions.create', 'transactions.view', 'transactions.update', 'transactions.pay', 'projects.view'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $role = Role::create(['finance_scope_id' => 0, 'name' => 'b06-isolation-'.$tag, 'slug' => 'b06-isolation-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.create', 'transactions.view', 'projects.view']);
        app(PermissionProvider::class)->runInSystem(fn () => $actor->assignRole($role));
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();

        // The organization context hides workspaces from non-members with 404;
        // a system role alone must not bypass that membership boundary.
        $this->actingAs($actor)->get('/organizations/'.$scope->code.'/transactions')->assertNotFound();
        $this->get('/transactions')->assertNotFound();
        $this->expectException(HttpException::class);
        app(RecordTransaction::class)->authorize($actor, $scope);
    }
}
