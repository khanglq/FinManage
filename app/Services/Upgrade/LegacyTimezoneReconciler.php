<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Models\User;
use App\Services\Scopes\BusinessTimezone;
use Closure;
use Illuminate\Database\ConnectionInterface;
use JsonException;
use RuntimeException;

/** Records confirmed historical timezone provenance without changing transaction dates. */
final class LegacyTimezoneReconciler
{
    private readonly Closure $lockedPermission;

    public function __construct(private readonly ConnectionInterface $connection, callable $lockedPermission)
    {
        $this->lockedPermission = Closure::fromCallable($lockedPermission);
    }

    public function inspect(int $scopeId): string
    {
        return $this->fingerprint($this->scope($scopeId));
    }

    public function apply(int $scopeId, User $actor, string $zone, string $source, string $preview): string
    {
        if (! (new BusinessTimezone())->valid($zone) || trim($source) === '' || mb_strlen($source) > 500) {
            throw new RuntimeException('A valid IANA timezone and confirmation source are required.');
        }

        return $this->connection->transaction(function () use ($scopeId, $actor, $zone, $source, $preview): string {
            // Scope writers lock the scope before acquiring actor and permission rows.
            $scope = $this->scope($scopeId, true);
            $actorId = (int) $actor->getKey();
            $active = $this->connection->table('users')->where('id', $actorId)
                ->where('status', 'active')->whereNull('deleted_at')->lockForUpdate()->first(['id']);
            if (! $active || ! $actor->can('settings.application.update') || ! ($this->lockedPermission)($actor)) {
                throw new RuntimeException('The confirming actor is inactive or lacks permission.');
            }
            if (! hash_equals($this->fingerprint($scope), $preview)) {
                throw new RuntimeException('The scope changed since the preview; inspect it again.');
            }
            if ($scope->status !== 'active' || $scope->deleted_at !== null || $scope->active_change_id !== null) {
                throw new RuntimeException('The scope is inactive, archived or being changed.');
            }

            try {
                $metadata = $scope->metadata === null ? new \stdClass() : json_decode((string) $scope->metadata, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('The scope metadata is invalid.', previous: $error);
            }
            if (! is_object($metadata)) {
                throw new RuntimeException('The scope metadata must be a JSON object.');
            }
            $provenance = $metadata->timezone_provenance ?? null;
            if ($scope->business_timezone !== null && $scope->business_timezone !== '') {
                if ($scope->business_timezone === $zone && is_object($provenance)
                    && ($provenance->zone ?? null) === $zone && ! empty($provenance->source)
                    && ! empty($provenance->confirmed_by_user_id) && ! empty($provenance->confirmed_at)) {
                    return 'already_verified';
                }
                throw new RuntimeException('The existing timezone requires manual review.');
            }
            if ($provenance !== null || ! $this->connection->getSchemaBuilder()->hasTable('scope_time_anchors')
                || $this->connection->table('scope_time_anchors')->where('scope_id', $scopeId)->exists()) {
                throw new RuntimeException('Existing timezone provenance or anchors require manual review.');
            }

            $metadata->timezone_provenance = (object) [
                'zone' => $zone,
                'source' => trim($source),
                'confirmed_by_user_id' => $actorId,
                'confirmed_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            $query = $this->connection->table('finance_scopes')->where('id', $scopeId)
                ->where('settings_version', $scope->settings_version)->where('data_revision', $scope->data_revision)
                ->whereNull('active_change_id')->whereNull('deleted_at')->where('status', 'active');
            $scope->business_timezone === null ? $query->whereNull('business_timezone') : $query->where('business_timezone', '');
            $scope->metadata === null ? $query->whereNull('metadata') : $query->where('metadata', $scope->metadata);
            $updated = $query->update([
                'business_timezone' => $zone,
                'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'settings_version' => (int) $scope->settings_version + 1,
                'data_revision' => (int) $scope->data_revision + 1,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if ($updated !== 1) {
                throw new RuntimeException('The scope changed during confirmation; inspect it again.');
            }

            return 'applied';
        });
    }

    private function scope(int $scopeId, bool $lock = false): object
    {
        $query = $this->connection->table('finance_scopes')->where('id', $scopeId);
        $row = ($lock ? $query->lockForUpdate() : $query)->first([
            'id', 'type', 'status', 'deleted_at', 'metadata', 'business_timezone',
            'settings_version', 'data_revision', 'active_change_id',
        ]);
        if (! $row) {
            throw new RuntimeException('The requested scope does not exist.');
        }

        return $row;
    }

    private function fingerprint(object $scope): string
    {
        return hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }
}
