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
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_without_an_organization_code_is_retired(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $org = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'old-calendar-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('calendar.view');
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $org, $role->id);
        foreach (['/calendar', '/calendar/events', '/calendar/index'] as $path) {
            $this->actingAs($user)->get($path)->assertNotFound();
        }
    }

    public function test_calendar_shows_only_authorized_categories_in_the_selected_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $org = $service->create($owner, ['name' => 'Calendar', 'code' => 'CALENDAR-ONE']);
        $other = $service->create($owner, ['name' => 'Other', 'code' => 'CALENDAR-TWO']);
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'calendar-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('calendar.view');
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $reader->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($reader, $org, $role->id);

        foreach ([[$org, 'Visible'], [$org, 'Hidden'], [$other, 'Other organization']] as [$scope, $name]) {
            $account = Account::create(['finance_scope_id' => $scope->id, 'name' => $name, 'currency' => 'VND']);
            $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $name]);
            if ($name === 'Visible') {
                RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
                $leaf->delete();
            }
            Transaction::create(['finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'created_by_user_id' => $owner->id, 'name' => $name, 'amount' => 100, 'currency_snapshot' => 'VND',
                'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01']);
        }

        $base = '/organizations/CALENDAR-ONE/calendar';
        $this->actingAs($reader)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Calendar/Index')->has('events', 1)->where('events.0.title', 'Visible')->where('events.0.currency', 'VND'));
        $this->getJson($base.'/events?start=2026-12-02')->assertOk()->assertExactJson([]);
        $this->getJson($base.'/events?start=not-a-date')->assertUnprocessable();
        $this->get('/organizations/CALENDAR-TWO/calendar')->assertNotFound();
        $this->assertSame($base, app(WorkspaceEntryResolver::class)->organization($reader, $org));

        $org->update(['status' => 'archived']);
        $this->get($base)->assertOk();

        $role->revokePermissionTo('calendar.view');
        $this->get($base)->assertForbidden();
        $this->getJson($base.'/events')->assertForbidden();
    }
}
