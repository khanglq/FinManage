<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal only: it is not an endpoint and cannot by itself authorize a conversion. */
final class TimezoneChangePreviewRegistry
{
    private const RULE_VERSION = 'timezone-1';
    private const TTL_MINUTES = 15;

    public function __construct(
        private readonly TimezoneChangePreview $preview,
        private readonly ScopeChangeDependencies $dependencies,
        private readonly ScopeWriteFence $fence,
    ) {}

    /** @return array<string, mixed> */
    public function create(FinanceScope $scope, User $actor, string $destination): array
    {
        $this->preview->handleForApply($scope, $actor, $destination);
        $ids = $this->dependencies->ids($scope);
        $observed = $this->dependencies->snapshot($scope);
        $observedMemberships = $scope->type === FinanceScopeType::Personal
            ? $this->dependencies->personalMembershipScopeIds($scope) : null;

        return $this->fence->run($ids, function () use ($scope, $actor, $destination, $ids, $observed, $observedMemberships): array {
            $scope = FinanceScope::query()->findOrFail($scope->id);
            $currentMemberships = null;
            if ($scope->type === FinanceScopeType::Personal) {
                app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
                $currentMemberships = $this->dependencies->personalMembershipScopeIds($scope, current: true);
                if ($currentMemberships !== $observedMemberships) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            } else app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
            if ($this->dependencies->ids($scope) !== $ids) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $preview = $this->preview->handleForApply($scope, $actor, $destination);
            $versions = $this->dependencies->snapshot($scope, current: true);
            $current = $versions[(int) $scope->id] ?? null;
            if (! $this->sameVersions($observed, $versions) || ! $current || $current['data_revision'] !== $preview['data_revision']
                || $current['settings_version'] !== $preview['settings_version']
                || $current['business_timezone'] !== $preview['from']) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $key = 'timezone-preview:'.Str::uuid();
            $expires = CarbonImmutable::now('UTC')->addMinutes(self::TTL_MINUTES);
            DB::table('migration_runs')->insert([
                'run_key' => $key, 'run_type' => 'timezone_preview', 'status' => 'preview', 'rule_version' => self::RULE_VERSION,
                'scope_id' => $scope->id, 'started_by_user_id' => $actor->id,
                'from_settings_version' => $preview['settings_version'], 'input_revision' => $preview['data_revision'],
                'options' => json_encode(['from' => $preview['from'], 'to' => $destination,
                    'dependency_versions' => $versions, 'membership_scope_ids' => $currentMemberships], JSON_THROW_ON_ERROR),
                'preview_expires_at' => $expires->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->preview->publicPreview($scope, [...$preview, 'preview_id' => $key, 'expires_at' => $expires->toISOString()]);
        }, didWrite: static fn (): bool => false);
    }

    /** @return array<string, mixed> */
    public function read(string $previewId, User $actor): array
    {
        $result = $this->readForApply($previewId, $actor);
        $scope = FinanceScope::query()->findOrFail($result['scope_id']);

        return $this->preview->publicPreview($scope, $result);
    }

    /** Internal full preview. Never return this method's result from an endpoint. */
    public function readForApply(string $previewId, User $actor): array
    {
        $row = $this->findForActor($previewId, $actor);
        $scope = FinanceScope::query()->findOrFail($row->scope_id);
        $this->preview->assertAuthorized($scope, $actor);
        $this->assertUsable($row);
        $options = $this->options($row);
        $ids = array_map('intval', array_keys($options['dependency_versions']));
        sort($ids, SORT_NUMERIC);
        if ($ids !== $this->dependencies->ids($scope)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }

        return $this->fence->run($ids, function () use ($previewId, $actor, $scope, $ids): array {
            $row = $this->findForActor($previewId, $actor);
            $scope = FinanceScope::query()->findOrFail($scope->id);
            if ($scope->type === FinanceScopeType::Personal) app(ScopeCurrentAccess::class)->assertPersonalOwner($scope, $actor);
            else app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($scope, $actor);
            $this->preview->assertAuthorized($scope, $actor);
            $this->assertUsable($row);
            $options = $this->options($row);
            if ($scope->type === FinanceScopeType::Personal
                && (! is_array($options['membership_scope_ids'] ?? null)
                    || $options['membership_scope_ids'] !== $this->dependencies->personalMembershipScopeIds($scope, current: true))) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            if ($this->dependencies->ids($scope) !== $ids
                || ! $this->sameVersions($options['dependency_versions'], $this->dependencies->snapshot($scope, current: true))) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $preview = $this->preview->handleForApply($scope, $actor, $options['to']);
            if ($preview['from'] !== $options['from'] || $preview['data_revision'] !== (int) $row->input_revision
                || $preview['settings_version'] !== (int) $row->from_settings_version) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }

            return [...$preview, 'preview_id' => $previewId,
                'expires_at' => CarbonImmutable::parse($row->preview_expires_at, 'UTC')->toISOString()];
        }, didWrite: static fn (): bool => false);
    }

    private function findForActor(string $previewId, User $actor): object
    {
        $row = DB::table('migration_runs')->where('run_key', $previewId)->where('run_type', 'timezone_preview')->first();
        if (! $row || (int) $row->started_by_user_id !== (int) $actor->id) {
            throw new AuthorizationException();
        }

        return $row;
    }

    private function assertUsable(object $row): void
    {
        if ($row->status !== 'preview' || $row->rule_version !== self::RULE_VERSION || ! is_string($row->preview_expires_at)
            || CarbonImmutable::parse($row->preview_expires_at, 'UTC')->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
            throw ValidationException::withMessages(['preview' => __('lang.scope_preview_expired')]);
        }
    }

    /** @return array{from: string, to: string, dependency_versions: array} */
    private function options(object $row): array
    {
        try {
            $options = json_decode((string) $row->options, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        if (! is_array($options) || ! is_string($options['from'] ?? null) || ! is_string($options['to'] ?? null)
            || ! is_array($options['dependency_versions'] ?? null) || $options['dependency_versions'] === []) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }

        return $options;
    }

    private function sameVersions(array $stored, array $current): bool
    {
        if (count($stored) !== count($current)) return false;
        foreach ($current as $id => $version) {
            $saved = $stored[$id] ?? null;
            if (! is_array($saved) || count($saved) !== count($version)) return false;
            foreach ($version as $field => $value) {
                if (! array_key_exists($field, $saved) || $saved[$field] !== $value) return false;
            }
        }

        return true;
    }
}
