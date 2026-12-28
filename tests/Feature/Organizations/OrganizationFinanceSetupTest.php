<?php

namespace Tests\Feature\Organizations;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationFinanceSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_prepare_account_and_leaf_then_record_in_new_organization(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'New Org', 'code' => 'NEW-ORG']);
        $base = '/organizations/'.$organization->code;

        $this->actingAs($owner)->get($base.'/transactions')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_setup', true));
        $this->postJson($base.'/finance-setup/accounts', [
            'name' => 'Spoofed account', 'currency' => 'VND', 'opening_balance' => '0',
            'finance_scope_id' => $organization->id + 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('finance_scope_id');

        $this->actingAs($owner)->post($base.'/finance-setup/accounts', [
            'name' => 'Operating account', 'currency' => 'VND', 'opening_balance' => '1000000',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($base.'/finance-setup/categories', [
            'category_name' => 'Operating costs', 'leaf_name' => 'Supplies', 'type' => 'expense',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $account = Account::query()->where('finance_scope_id', $organization->id)->where('name', 'Operating account')->firstOrFail();
        $category = Category::query()->where('finance_scope_id', $organization->id)->where('name', 'Operating costs')->firstOrFail();
        $leaf = SubCategory::query()->where('category_id', $category->id)->where('name', 'Supplies')->firstOrFail();
        $this->postJson($base.'/finance-setup/categories', [
            'category_name' => 'Operating costs', 'leaf_name' => 'Duplicate', 'type' => 'expense',
        ])->assertUnprocessable()->assertJsonValidationErrors('category_name');
        $this->post($base.'/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Supplies expense', 'amount' => '100000', 'transaction_date' => '2026-12-02',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('transactions', [
            'finance_scope_id' => $organization->id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'name' => 'Supplies expense',
        ]);
        $this->postJson($base.'/transactions', [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'name' => 'Planned supplies', 'amount' => '100', 'due_date' => '2026-12-03', 'scope_settings_version' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $planned = \App\Models\Transaction::where('finance_scope_id', $organization->id)->where('name', 'Planned supplies')->firstOrFail();
        $this->assertNull($planned->transaction_date);
        $this->getJson($base.'/calendar/events?start=2026-12-03&end=2026-12-03')->assertOk()
            ->assertJsonFragment(['id' => $planned->id, 'start' => '2026-12-03']);
        $this->postJson($base.'/transactions/'.$planned->id.'/pay', [
            'account_id' => $account->id, 'payment_date' => '2026-12-04', 'scope_settings_version' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-12-04', $planned->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-03', $planned->fresh()->due_date->toDateString());

        $stranger = User::factory()->create(['status' => 'active']);
        $this->actingAs($stranger)->postJson($base.'/finance-setup/accounts', [
            'name' => 'Foreign account', 'currency' => 'VND', 'opening_balance' => '0',
        ])->assertNotFound();
        $this->assertDatabaseMissing('accounts', ['name' => 'Foreign account']);
        $this->actingAs($owner)->get($base.'/transactions')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_setup', true));
        $this->postJson($base.'/finance-setup/accounts', [
            'name' => 'Another account', 'currency' => 'VND', 'opening_balance' => '0',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }
}
