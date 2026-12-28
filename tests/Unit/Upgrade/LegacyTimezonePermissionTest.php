<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\User;
use App\Services\Upgrade\LegacyTimezoneReconciler;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LegacyTimezonePermissionTest extends TestCase
{
    private Manager $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = new Manager();
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->database->getContainer()->instance('db', $this->database->getDatabaseManager());
        Facade::setFacadeApplication($this->database->getContainer());
        Facade::clearResolvedInstances();
        $db = $this->database->getConnection();
        $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT, deleted_at TEXT)');
        $db->statement('CREATE TABLE finance_scopes (id INTEGER PRIMARY KEY, type TEXT, status TEXT, deleted_at TEXT, metadata TEXT, business_timezone TEXT, settings_version INTEGER, data_revision INTEGER, active_change_id INTEGER, updated_at TEXT)');
        $db->statement('CREATE TABLE scope_time_anchors (id INTEGER PRIMARY KEY, scope_id INTEGER)');
        $db->statement('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT, guard_name TEXT)');
        $db->statement('CREATE TABLE roles (id INTEGER PRIMARY KEY, guard_name TEXT, finance_scope_id INTEGER)');
        $db->statement('CREATE TABLE model_has_roles (role_id INTEGER, model_type TEXT, model_id INTEGER, finance_scope_id INTEGER)');
        $db->statement('CREATE TABLE role_has_permissions (permission_id INTEGER, role_id INTEGER)');
        $db->statement('CREATE TABLE model_has_permissions (permission_id INTEGER, model_type TEXT, model_id INTEGER, finance_scope_id INTEGER)');
        $db->table('users')->insert(['id' => 1, 'status' => 'active']);
        $db->table('finance_scopes')->insert(['id' => 1, 'type' => 'personal', 'status' => 'active', 'settings_version' => 1, 'data_revision' => 1]);
        $db->table('permissions')->insert(['id' => 1, 'name' => 'settings.application.update', 'guard_name' => 'web']);
        $db->table('roles')->insert(['id' => 1, 'guard_name' => 'web', 'finance_scope_id' => null]);
        $db->table('model_has_roles')->insert(['role_id' => 1, 'model_type' => User::class, 'model_id' => 1, 'finance_scope_id' => 0]);
        $db->table('role_has_permissions')->insert(['role_id' => 1, 'permission_id' => 1]);
    }

    private function service(): LegacyTimezoneReconciler
    {
        $root = dirname(__DIR__, 3);
        require_once $root.'/app/Models/User.php';
        require_once $root.'/app/Services/Scopes/BusinessTimezone.php';
        require_once $root.'/app/Infrastructure/Auth/ScopedPermissionReadLock.php';
        require_once $root.'/app/Services/Upgrade/LegacyTimezoneReconciler.php';
        $lock = new ScopedPermissionReadLock();

        return new LegacyTimezoneReconciler($this->database->getConnection(),
            static fn (User $actor): bool => $lock->allowsInSystem($actor, 'settings.application.update'));
    }

    private function actor(): User
    {
        $actor = $this->getMockBuilder(User::class)->onlyMethods(['can', 'getMorphClass'])->getMock();
        $actor->id = 1;
        $actor->expects(self::atMost(1))->method('can')->willReturn(true);
        $actor->expects(self::exactly(2))->method('getMorphClass')->willReturn(User::class);

        return $actor;
    }

    public function test_actual_system_role_grant_allows_confirmation(): void
    {
        $service = $this->service();
        self::assertSame('applied', $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Confirmed by owner', $service->inspect(1)));
    }

    public function test_role_grant_in_another_scope_does_not_authorize_system_confirmation(): void
    {
        $service = $this->service();
        $this->database->getConnection()->table('model_has_roles')->where('role_id', 1)->update(['finance_scope_id' => 99]);
        try {
            $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Confirmed by owner', $service->inspect(1));
            self::fail('A grant in another scope must not authorize system settings.');
        } catch (RuntimeException) {
            self::assertNull($this->database->getConnection()->table('finance_scopes')->where('id', 1)->value('business_timezone'));
        }
    }

    public function test_actual_direct_system_grant_allows_confirmation(): void
    {
        $service = $this->service();
        $db = $this->database->getConnection();
        $db->table('model_has_roles')->where('role_id', 1)->update(['finance_scope_id' => 99]);
        $db->table('model_has_permissions')->insert(['permission_id' => 1, 'model_type' => User::class, 'model_id' => 1, 'finance_scope_id' => 0]);
        self::assertSame('applied', $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Confirmed by owner', $service->inspect(1)));
    }
}
