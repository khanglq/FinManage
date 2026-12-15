<?php

namespace Tests\Unit\Auth;

use App\Http\Middleware\HandleInertiaRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class AdminNavigationEntryTest extends TestCase
{
    #[DataProvider('entryCases')]
    public function test_entry_points_to_a_route_the_system_permission_can_open(array $permissions, ?string $expected): void
    {
        $method = new ReflectionMethod(HandleInertiaRequests::class, 'adminEntryHref');
        self::assertSame($expected, $method->invoke(new HandleInertiaRequests, $permissions));
    }

    public static function entryCases(): array
    {
        return [
            'no grant' => [[], null],
            'profile only' => [['settings.profile.update'], null],
            'application update without view' => [['settings.application.update'], null],
            'viewer' => [['settings.view'], '/admin'],
            'user manager' => [['settings.users.manage'], '/admin/users'],
            'role manager' => [['settings.roles.manage'], '/settings/roles'],
            'viewer and manager' => [['settings.view', 'settings.users.manage'], '/admin'],
        ];
    }
}
