<?php

namespace Tests\Feature\Scopes;

use App\Models\Setting;
use App\Models\User;
use App\Services\ApplicationSettings;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CurrencyCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_and_default_change_together_without_replacing_other_settings(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = $this->manager();
        $other = $this->manager();
        $personal = Setting::create(['user_id' => $admin->id, 'key' => 'application', 'value' => ['language' => 'en']]);
        $global = Setting::create(['key' => 'application', 'value' => [
            'logo' => 'keep.png', 'custom' => 17, 'currency' => 'VND', 'amount_decimals' => 2,
        ]]);
        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('catalogVersion', 1)->where('currencyCatalog.0.code', 'VND')->where('currencyCatalog.1.scale', 2));
        $this->patch('/settings/application', $this->data())->assertSessionHasNoErrors();
        $catalog = Setting::whereNull('user_id')->where('key', 'currency_catalog')->sole();
        $this->assertSame([
            ['code' => 'VND', 'scale' => 0, 'enabled' => false],
            ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ], $catalog->value);
        $this->assertSame(2, (int) $catalog->version);
        $this->assertSame(2, (int) $global->fresh()->version);
        $this->seed(SettingSeeder::class);
        $this->assertSame('USD', app(ApplicationSettings::class)->get()['currency']);
        $this->assertSame(17, $global->fresh()->value['custom']);
        $this->assertSame('keep.png', $global->fresh()->value['logo']);
        $this->assertSame(2, $global->fresh()->value['amount_decimals']);
        $this->assertSame(['language' => 'en'], $personal->fresh()->value);
        $this->actingAs($other)->patch('/settings/application', ['company' => 'Stale'] + $this->data())
            ->assertSessionHasErrors('catalog_version');
        $this->assertSame('New', $global->fresh()->value['company']);
        $this->assertSame(2, (int) $catalog->fresh()->version);
    }

    public function test_rejects_unsupported_disabled_tampered_unversioned_and_unauthorized_updates(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->create(['status' => 'active']))
            ->patch('/settings/application', $this->data())->assertForbidden();
        $this->actingAs($this->manager());
        foreach ([
            ['currency' => 'XYZ'], ['currency' => 'VND'], ['catalog_version' => null],
            ['currency_enabled' => ['VND' => true, 'USD' => true, 'EUR' => true]],
            ['currency_enabled' => ['VND' => false]], ['currency_enabled' => ['VND' => 1, 'USD' => 'no']],
        ] as $changes) {
            $this->patch('/settings/application', $changes + $this->data())->assertSessionHasErrors();
        }
        $this->assertDatabaseMissing('settings', ['key' => 'application']);
        $this->assertDatabaseHas('settings', ['key' => 'currency_catalog', 'version' => 1]);
    }

    public function test_only_one_global_entry_per_key_is_permitted(): void
    {
        Setting::create(['key' => 'preferences', 'value' => []]);
        Setting::create(['key' => 'preferences', 'value' => [], 'user_id' => User::factory()->create()->id]);
        $this->expectException(UniqueConstraintViolationException::class);
        Setting::create(['key' => 'preferences', 'value' => []]);
    }

    private function manager(): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->givePermissionTo(['settings.application.update', 'settings.view']);

        return $user;
    }

    private function data(): array
    {
        return ['company' => 'New', 'currency' => 'USD', 'language' => 'vi', 'date_format' => 'Y-m-d',
            'catalog_version' => 1, 'currency_enabled' => ['VND' => '0', 'USD' => '1']];
    }
}
