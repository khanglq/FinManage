<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Models\User;
use App\Services\Upgrade\LegacyTimezoneReconciler;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LegacyTimezoneReconcilerTest extends TestCase
{
    private SQLiteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, status TEXT, deleted_at TEXT)');
        $this->connection->statement('CREATE TABLE finance_scopes (id INTEGER PRIMARY KEY, type TEXT, status TEXT, deleted_at TEXT, metadata TEXT, business_timezone TEXT, settings_version INTEGER, data_revision INTEGER, active_change_id INTEGER, updated_at TEXT)');
        $this->connection->statement('CREATE TABLE scope_time_anchors (id INTEGER PRIMARY KEY, scope_id INTEGER)');
        $this->connection->table('users')->insert(['id' => 1, 'status' => 'active']);
        $this->connection->table('finance_scopes')->insert([
            'id' => 1, 'type' => 'personal', 'status' => 'active', 'deleted_at' => null,
            'metadata' => '{"preserved":"yes"}', 'business_timezone' => null,
            'settings_version' => 1, 'data_revision' => 1, 'active_change_id' => null,
        ]);
    }

    private function reconciler(?callable $lockedPermission = null): LegacyTimezoneReconciler
    {
        $root = dirname(__DIR__, 3);
        $path = $root.'/app/Services/Upgrade/LegacyTimezoneReconciler.php';
        self::assertFileExists($path, 'The OSS timezone reconciler must exist.');
        require_once $root.'/app/Models/User.php';
        require_once $root.'/app/Services/Scopes/BusinessTimezone.php';
        require_once $path;

        return new LegacyTimezoneReconciler($this->connection, $lockedPermission ?? static fn (User $actor): bool => true);
    }

    private function actor(bool $authorized = true): User
    {
        $actor = $this->getMockBuilder(User::class)->onlyMethods(['can'])->getMock();
        $actor->id = 1;
        $actor->expects(self::atMost(1))->method('can')->willReturn($authorized);

        return $actor;
    }

    public function test_confirmed_legacy_timezone_preserves_metadata_and_is_not_applied_twice(): void
    {
        $service = $this->reconciler();
        $preview = $service->inspect(1);
        $result = $service->apply(1, $this->actor(), 'Asia/Ho_Chi_Minh', 'Owner confirmed', $preview);
        $row = $this->connection->table('finance_scopes')->where('id', 1)->first();
        $metadata = json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('applied', $result);
        self::assertSame('Asia/Ho_Chi_Minh', $row->business_timezone);
        self::assertSame('yes', $metadata['preserved']);
        self::assertSame('Owner confirmed', $metadata['timezone_provenance']['source']);
        self::assertSame(1, $metadata['timezone_provenance']['confirmed_by_user_id']);
        self::assertSame(2, $row->settings_version);
        self::assertSame(2, $row->data_revision);
        self::assertSame('already_verified', $service->apply(1, $this->actor(), 'Asia/Ho_Chi_Minh', 'Owner confirmed', $service->inspect(1)));
        self::assertSame(2, $this->connection->table('finance_scopes')->where('id', 1)->value('data_revision'));
    }

    public function test_invalid_timezone_or_unauthorized_actor_cannot_write(): void
    {
        $service = $this->reconciler();
        foreach ([['Not/A_Zone', true], ['Asia/Ho_Chi_Minh', false]] as [$zone, $authorized]) {
            try {
                $service->apply(1, $this->actor($authorized), $zone, 'Owner confirmed', $service->inspect(1));
                self::fail('Invalid or unauthorized confirmation must fail.');
            } catch (RuntimeException) {
                self::assertNull($this->connection->table('finance_scopes')->where('id', 1)->value('business_timezone'));
            }
        }
    }

    public function test_changed_preview_and_existing_anchor_block_the_update(): void
    {
        $service = $this->reconciler();
        $preview = $service->inspect(1);
        $this->connection->table('finance_scopes')->where('id', 1)->update(['data_revision' => 2]);
        try {
            $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Owner confirmed', $preview);
            self::fail('A stale preview must fail.');
        } catch (RuntimeException) {
            self::assertNull($this->connection->table('finance_scopes')->where('id', 1)->value('business_timezone'));
        }
        $this->connection->table('scope_time_anchors')->insert(['id' => 1, 'scope_id' => 1]);
        $this->expectException(RuntimeException::class);
        $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Owner confirmed', $service->inspect(1));
    }

    public function test_soft_deleted_actor_is_not_authorized(): void
    {
        $service = $this->reconciler();
        $this->connection->table('users')->where('id', 1)->update(['deleted_at' => '2026-01-01 00:00:00']);
        $this->expectException(RuntimeException::class);
        $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Owner confirmed', $service->inspect(1));
    }

    public function test_revoked_locked_permission_blocks_even_if_the_cached_policy_allows(): void
    {
        $service = $this->reconciler(static fn (User $actor): bool => false);
        $this->expectException(RuntimeException::class);
        $service->apply(1, $this->actor(), 'Asia/Tokyo', 'Owner confirmed', $service->inspect(1));
    }
}
