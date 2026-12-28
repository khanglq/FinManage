<?php

namespace App\Services\Organizations;

use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class OrganizationProfileService
{
    private const FIELDS = ['description', 'address', 'email', 'phone', 'website', 'tax_id'];

    public function profile(FinanceScope $organization): array
    {
        $metadata = $organization->metadata ?? [];
        $profile = is_array($metadata['profile'] ?? null) ? $metadata['profile'] : [];
        if (! isset($profile['description']) && is_string($metadata['description'] ?? null)) {
            $profile['description'] = $metadata['description'];
        }
        return array_replace(array_fill_keys(self::FIELDS, null), Arr::only($profile, self::FIELDS));
    }

    public function update(User $actor, FinanceScope $organization, array $input): void
    {
        foreach (self::FIELDS as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = trim($input[$field]);
                if ($field !== 'description' && $input[$field] === '') $input[$field] = null;
            }
        }
        $data = Validator::make($input, [
            'description' => ['required', 'string', 'max:2000'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'website' => ['sometimes', 'nullable', 'string', 'url:http,https', 'max:2048'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'version' => ['required', 'string', 'size:64'],
        ])->validate();

        $changed = false;
        app(ScopeWriteFence::class)->run([(int) $organization->id], function () use ($actor, $organization, $data, &$changed): void {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $actor->id)->lockForUpdate()->first();
            abort_unless($actor->status === 'active' && $member?->status === 'active', 403);
            $isOwner = (int) $scope->owner_user_id === (int) $actor->id;
            abort_unless($isOwner || app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'organizations.profile.update'), 403);
            abort_unless($scope->status === 'active', 404);
            if (! hash_equals(app(OrganizationLifecycleService::class)->version($scope), $data['version'])) {
                throw ValidationException::withMessages(['version' => __('lang.organization_lifecycle_changed')]);
            }
            $metadata = $scope->metadata ?? [];
            $profile = is_array($metadata['profile'] ?? null) ? $metadata['profile'] : [];
            $before = $this->profile($scope);
            foreach (self::FIELDS as $field) if (array_key_exists($field, $data)) $profile[$field] = $data[$field];
            $after = array_replace($before, Arr::only($profile, self::FIELDS));
            $fields = array_values(array_filter(self::FIELDS, fn ($field) => $before[$field] !== $after[$field]));
            if ($fields === []) return;
            $metadata['profile'] = $profile;
            $metadata['_organization_lifecycle_version'] = (int) ($metadata['_organization_lifecycle_version'] ?? 0) + 1;
            $scope->update(['metadata' => $metadata]);
            app(OrganizationAccessAudit::class)->record($scope, $actor, 'organization.profile_updated', details: ['fields' => $fields]);
            $changed = true;
        }, didWrite: function () use (&$changed): bool { return $changed; });
    }
}
