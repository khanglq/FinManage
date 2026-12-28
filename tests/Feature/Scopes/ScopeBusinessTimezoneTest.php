<?php

namespace Tests\Feature\Scopes;

use App\Models\Project;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ScopeBusinessTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_family_connections_request_repeatable_read_for_report_snapshots(): void
    {
        $this->assertSame('REPEATABLE READ', config('database.connections.mysql.isolation_level'));
        $this->assertSame('REPEATABLE READ', config('database.connections.mariadb.isolation_level'));
    }

    public function test_fresh_migrations_initialize_default_organization_timezone_without_a_seeder(): void
    {
        $this->assertDatabaseHas('finance_scopes', [
            'type' => 'organization', 'code' => 'default-organization',
            'business_timezone' => config('finmanage.business_timezone_default'),
        ]);
    }

    public function test_timezone_migration_does_not_guess_the_origin_of_an_existing_organization(): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $scope->forceFill(['business_timezone' => null, 'metadata' => ['system_default' => true]])->save();
        $migration = require database_path('migrations/2026_12_23_000000_initialize_fresh_default_scope_timezone.php');
        $migration->up();
        $this->assertNull($scope->fresh()->business_timezone);
    }

    public function test_timezone_inventory_lists_unknown_and_invalid_scopes_without_modifying_them(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $unknown = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $unknown->forceFill(['business_timezone' => null])->save();
        $invalid = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Legacy team']);
        $invalid->forceFill(['business_timezone' => 'Invalid/Zone'])->save();

        $items = app(\App\Services\Scopes\BusinessTimezoneInventory::class)->exceptions();
        $this->assertContains(['scope_id' => $unknown->id, 'type' => 'personal', 'reason' => 'missing'], $items);
        $this->assertContains(['scope_id' => $invalid->id, 'type' => 'team', 'reason' => 'invalid'], $items);
        $this->artisan('finmanage:timezones:inventory')
            ->expectsOutput(json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->assertExitCode(0);
        $this->assertNull($unknown->fresh()->business_timezone);
        $this->assertSame('Invalid/Zone', $invalid->fresh()->business_timezone);
    }

    public function test_personal_page_shares_the_scope_date_at_a_utc_day_boundary(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 17:30:00', 'UTC'));
        try {
            config(['finmanage.business_timezone_default' => 'Asia/Ho_Chi_Minh']);
            $this->actingAs(User::factory()->create())->get('/personal/finance')->assertOk()
                ->assertInertia(fn ($page) => $page->where('activeScope.businessTimezone', 'Asia/Ho_Chi_Minh')
                    ->where('activeScope.businessToday', '2027-01-01'));
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_new_scopes_record_their_own_iana_timezone_and_defaults_do_not_change_existing_scopes(): void
    {
        $this->seed(PermissionSeeder::class);
        config(['finmanage.business_timezone_default' => 'Asia/Ho_Chi_Minh']);
        $owner = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $organization = app(OrganizationScopeService::class)->create($owner, [
            'name' => 'Time organization', 'code' => 'TIME-ORG', 'business_timezone' => 'America/Los_Angeles',
        ]);
        $team = app(TeamScopeService::class)->createTeam($owner, [
            'name' => 'Time team', 'business_timezone' => 'Asia/Tokyo',
        ]);
        $this->actingAs($owner)->post('/projects', [
            'organization_id' => $organization->id, 'name' => 'Time project', 'code' => 'TIME-PROJECT', 'status' => 'active',
        ])->assertRedirect();
        $project = Project::query()->where('code', 'TIME-PROJECT')->firstOrFail();

        $this->assertSame('Asia/Ho_Chi_Minh', $personal->business_timezone);
        $this->assertSame('America/Los_Angeles', $organization->business_timezone);
        $this->assertSame('America/Los_Angeles', $project->financeScope->business_timezone);
        $this->assertSame('Asia/Tokyo', $team->business_timezone);

        config(['finmanage.business_timezone_default' => 'Europe/London']);
        $next = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $this->assertSame('Europe/London', $next->business_timezone);
        $this->assertSame('Asia/Ho_Chi_Minh', $personal->fresh()->business_timezone);

        $this->actingAs($owner)->post('/projects', [
            'organization_id' => $organization->id, 'name' => 'Explicit timezone project', 'code' => 'TIME-EXPLICIT',
            'status' => 'active', 'business_timezone' => 'Europe/Paris',
        ])->assertRedirect();
        $this->assertSame('Europe/Paris', Project::query()->where('code', 'TIME-EXPLICIT')->firstOrFail()->financeScope->business_timezone);
    }

    public function test_invalid_iana_timezone_is_rejected_on_organization_creation(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->create())->post('/organizations', [
            'name' => 'Invalid time organization', 'code' => 'BAD-TIME', 'description' => 'Organization profile', 'business_timezone' => 'UTC+07:00',
        ])->assertSessionHasErrors('business_timezone');
        $this->post('/teams', ['name' => 'Invalid time team', 'business_timezone' => 'UTC+07:00'])
            ->assertSessionHasErrors('business_timezone');
    }

    public function test_invalid_default_configuration_fails_without_creating_personal_scope(): void
    {
        config(['finmanage.business_timezone_default' => 'UTC+07:00']);
        $user = User::factory()->create();
        try {
            app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
            $this->fail('An invalid default timezone must not silently create a scope.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Invalid default business timezone', $exception->getMessage());
            $this->assertDatabaseMissing('finance_scopes', ['type' => 'personal', 'owner_user_id' => $user->id]);
        }

        $this->expectException(\RuntimeException::class);
        app(\App\Services\Scopes\BusinessTimezone::class)->forNewScope('Europe/Paris');
    }

    public function test_project_creation_requires_an_explicit_timezone_when_parent_has_no_known_timezone(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Legacy timezone', 'code' => 'LEGACY-TZ']);
        $organization->forceFill(['business_timezone' => null])->save();
        $payload = ['organization_id' => $organization->id, 'name' => 'Project', 'code' => 'LEGACY-P', 'status' => 'active'];
        $this->actingAs($owner)->post('/projects', $payload)->assertSessionHasErrors('business_timezone');
        $this->assertDatabaseMissing('projects', ['code' => 'LEGACY-P']);
        $this->post('/projects', [...$payload, 'business_timezone' => 'Europe/Paris'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Europe/Paris', Project::where('code', 'LEGACY-P')->firstOrFail()->financeScope->business_timezone);
    }

    public function test_organization_and_team_creation_pages_expose_the_same_server_iana_options(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/organizations/create')->assertOk()->assertInertia(fn ($page) => $page
            ->where('default_timezone', config('finmanage.business_timezone_default'))
            ->where('timezone_options', fn ($zones) => in_array('America/Los_Angeles', $zones->all(), true)));
        $this->get('/teams')->assertOk()->assertInertia(fn ($page) => $page
            ->where('default_timezone', config('finmanage.business_timezone_default'))
            ->where('timezone_options', fn ($zones) => in_array('Asia/Tokyo', $zones->all(), true)));
    }

    public function test_documented_environment_setting_controls_the_default_timezone(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'config:show', 'finmanage.business_timezone_default', '--no-ansi'], base_path(), [
            'APP_ENV' => 'testing', 'FINMANAGE_DEFAULT_BUSINESS_TIMEZONE' => 'Europe/Paris',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'CACHE_STORE' => 'array',
        ]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertStringContainsString('Europe/Paris', $process->getOutput());
    }
}
