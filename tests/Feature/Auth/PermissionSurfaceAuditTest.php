<?php

namespace Tests\Feature\Auth;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermissionSurfaceAuditTest extends TestCase
{
    #[DataProvider('protectedRouteProvider')]
    public function test_business_route_has_expected_permission(string $routeName, string $permission): void
    {
        $route = RouteFacade::getRoutes()->getByName($routeName);

        $this->assertInstanceOf(Route::class, $route, "Missing route {$routeName}");
        $this->assertContains('auth', $route->gatherMiddleware(), "Missing auth middleware on {$routeName}");
        if ($permission === '@scoped-controller') {
            $this->assertContains('organization.context', $route->gatherMiddleware(), "Missing scoped context on {$routeName}");
            return;
        }
        if ($permission === '') {
            $this->assertSame([], array_values(array_filter(
                $route->gatherMiddleware(),
                fn (string $middleware): bool => str_starts_with($middleware, 'permission:'),
            )));

            return;
        }

        $this->assertContains(
            "permission:{$permission}",
            $route->gatherMiddleware(),
            "Wrong permission middleware on {$routeName}",
        );
    }

    public function test_language_preference_is_authenticated_but_not_settings_restricted(): void
    {
        $route = RouteFacade::getRoutes()->getByName('settings.language.update');

        $this->assertInstanceOf(Route::class, $route);
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertSame(
            [],
            array_values(array_filter(
                $route->gatherMiddleware(),
                fn (string $middleware): bool => str_starts_with($middleware, 'permission:'),
            )),
        );
    }

    public function test_legacy_dashboard_redirect_is_authenticated_but_not_permission_restricted(): void
    {
        $route = RouteFacade::getRoutes()->getByName('dashboard');

        $this->assertInstanceOf(Route::class, $route);
        $this->assertContains('auth', $route->gatherMiddleware());
        $this->assertSame(
            [],
            array_values(array_filter(
                $route->gatherMiddleware(),
                fn (string $middleware): bool => str_starts_with($middleware, 'permission:'),
            )),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function protectedRouteProvider(): array
    {
        return [
            'project dashboard view' => ['projects.show', 'dashboard.view'],
            'accounts index' => ['organizations.accounts.index', 'accounts.view'],
            'accounts create' => ['organizations.accounts.store', 'accounts.create'],
            'accounts show' => ['organizations.accounts.show', 'accounts.view'],
            'accounts update' => ['organizations.accounts.update', 'accounts.update'],
            'accounts delete' => ['organizations.accounts.destroy', 'accounts.delete'],
            'categories index' => ['organizations.categories.index', 'categories.view'],
            'categories create' => ['organizations.categories.store', 'categories.create'],
            'categories update' => ['organizations.categories.update', 'categories.update'],
            'categories delete' => ['organizations.categories.destroy', 'categories.delete'],
            'subcategories create' => ['organizations.sub-categories.store', 'categories.create'],
            'subcategories update' => ['organizations.sub-categories.update', 'categories.update'],
            'subcategories delete' => ['organizations.sub-categories.destroy', 'categories.delete'],
            'transactions index' => ['organizations.transactions.index', '@scoped-controller'],
            'transactions create' => ['organizations.transactions.store', '@scoped-controller'],
            'transactions import preview' => ['organizations.transactions.import.preview', '@scoped-controller'],
            'transactions import status' => ['organizations.transactions.import.show', '@scoped-controller'],
            'transactions import commit' => ['organizations.transactions.import.commit', '@scoped-controller'],
            'transactions import template' => ['organizations.transactions.import-template', '@scoped-controller'],
            'transactions export' => ['organizations.transactions.export', '@scoped-controller'],
            'transactions update' => ['organizations.transactions.update', '@scoped-controller'],
            'transactions delete' => ['organizations.transactions.destroy', '@scoped-controller'],
            'transactions pay' => ['organizations.transactions.pay', '@scoped-controller'],
            'transactions receipt' => ['organizations.transactions.receipt', '@scoped-controller'],
            'transactions receipt delete' => ['organizations.transactions.receipt.destroy', '@scoped-controller'],
            'budgets index' => ['organizations.budgets.index', 'budgets.view'],
            'budgets create' => ['organizations.budgets.store', 'budgets.create'],
            'budgets update' => ['organizations.budgets.update', 'budgets.update'],
            'budgets delete' => ['organizations.budgets.destroy', 'budgets.delete'],
            'goals index' => ['organizations.goals.index', 'goals.view'],
            'goals create' => ['organizations.goals.store', 'goals.create'],
            'goals update' => ['organizations.goals.update', 'goals.update'],
            'goals delete' => ['organizations.goals.destroy', 'goals.delete'],
            'goals deposit' => ['organizations.goals.deposit', 'goals.deposit'],
            'calendar page' => ['organizations.calendar.index', 'calendar.view'],
            'calendar events' => ['organizations.calendar.events', 'calendar.view'],
            'reports hub' => ['organizations.reports.index', 'reports.view'],
            'reports export' => ['organizations.reports.export', 'reports.export'],
            'accounts report' => ['organizations.reports.accounts', 'reports.accounts.view'],
            'transactions report' => ['organizations.reports.transactions', 'reports.transactions.view'],
            'income report' => ['organizations.reports.income', 'reports.transactions.view'],
            'expense report' => ['organizations.reports.expense', 'reports.transactions.view'],
            'upcoming income report' => ['organizations.reports.upcoming-income', 'reports.transactions.view'],
            'upcoming expense report' => ['organizations.reports.upcoming-expense', 'reports.transactions.view'],
            'income expense report' => ['organizations.reports.income-vs-expense', 'reports.income-vs-expense.view'],
            'monthly report' => ['organizations.reports.monthly', 'reports.monthly.view'],
            'categories report' => ['organizations.reports.categories', 'reports.categories.view'],
            'settings page' => ['settings.index', 'settings.view'],
            'profile page' => ['settings.profile', ''],
            'application settings update' => ['settings.application.update', 'settings.application.update'],
            'profile update' => ['settings.profile.update', ''],
            'users page' => ['settings.users.index', 'settings.users.manage'],
            'users create' => ['settings.users.store', 'settings.users.manage'],
            'users update' => ['settings.users.update', 'settings.users.manage'],
            'users delete' => ['settings.users.destroy', 'settings.users.manage'],
            'roles page' => ['settings.roles.index', 'settings.roles.manage'],
            'roles create' => ['settings.roles.store', 'settings.roles.manage'],
            'roles update' => ['settings.roles.update', 'settings.roles.manage'],
            'roles delete' => ['settings.roles.destroy', 'settings.roles.manage'],
        ];
    }
}
