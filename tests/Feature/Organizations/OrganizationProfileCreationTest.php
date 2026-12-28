<?php

namespace Tests\Feature\Organizations;

use App\Models\FinanceScope;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationProfileCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    public function test_retrying_the_same_creation_request_returns_the_original_organization(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $data = [
            'name' => 'Retry Org', 'code' => 'RETRY-ORG', 'description' => 'Description',
            'creation_request_id' => 'c6083381-937a-48b0-bdc8-36f64b152d09',
        ];

        $first = $this->actingAs($owner)->post('/organizations', $data)->assertRedirect()->assertSessionHasNoErrors();
        $second = $this->actingAs($owner)->post('/organizations', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertSame(1, FinanceScope::query()->where('type', 'organization')->where('code', 'RETRY-ORG')->count());
    }

    public function test_creation_requires_nonblank_description_and_creates_nothing_on_error(): void
    {
        $owner = User::factory()->create(['status' => 'active']);

        foreach ([null, '   ', str_repeat('a', 2001)] as $description) {
            $this->actingAs($owner)->postJson('/organizations', [
                'name' => 'Organization', 'code' => 'PROFILE-REQUIRED', 'description' => $description,
            ])->assertUnprocessable()->assertJsonValidationErrors('description');
        }

        $this->assertDatabaseMissing('finance_scopes', ['code' => 'PROFILE-REQUIRED']);
    }

    public function test_creation_stores_profile_and_owner_membership(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $profile = [
            'description' => str_repeat('ả', 2000), 'address' => '123 Đường Mới',
            'email' => 'org@example.test', 'phone' => '+84901234567',
            'website' => 'https://example.test', 'tax_id' => '0012345678',
        ];

        $this->actingAs($owner)->post('/organizations', [
            'name' => 'Organization', 'code' => 'PROFILE-VALID', ...$profile,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $scope = FinanceScope::query()->where('code', 'PROFILE-VALID')->sole();
        $this->assertSame($profile, $scope->metadata['profile'] ?? null);
        $this->assertDatabaseHas('finance_scope_members', [
            'finance_scope_id' => $scope->id, 'user_id' => $owner->id, 'status' => 'active',
        ]);
        $this->assertDatabaseHas('model_has_roles', [
            'finance_scope_id' => $scope->id, 'model_id' => $owner->id, 'model_type' => $owner->getMorphClass(),
        ]);
    }

    public function test_invalid_contact_fields_do_not_create_scope(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $this->actingAs($owner)->postJson('/organizations', [
            'name' => 'Organization', 'code' => 'PROFILE-CONTACT', 'description' => 'Mô tả',
            'email' => 'not-an-email', 'website' => 'not-a-url', 'phone' => str_repeat('1', 51),
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'website', 'phone']);

        $this->assertDatabaseMissing('finance_scopes', ['code' => 'PROFILE-CONTACT']);
    }
}
