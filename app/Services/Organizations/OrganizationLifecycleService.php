<?php

namespace App\Services\Organizations;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OrganizationLifecycleService
{
    public function version(FinanceScope $organization): string
    {
        return hash_hmac('sha256', json_encode([$organization->id, $organization->name, $organization->status,
            (int) ($organization->metadata['_organization_lifecycle_version'] ?? 0)], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function assertOwner(User $actor, FinanceScope $organization): void
    {
        abort_unless($organization->type === FinanceScopeType::Organization && (int) $organization->owner_user_id === (int) $actor->id
            && $actor->status === 'active' && FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists(), 403);
    }

    public function update(User $actor, FinanceScope $organization, string $name, string $status, string $version): void
    {
        $name = trim($name);
        Validator::make(['name' => $name, 'status' => $status, 'version' => $version], [
            'name' => ['required', 'string', 'max:255'], 'status' => ['required', Rule::in(['active', 'archived'])],
            'version' => ['required', 'string', 'size:64'],
        ])->validate();
        DB::transaction(function () use ($actor, $organization, $name, $status, $version): void {
            $organization = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            FinanceScopeMember::query()->where('finance_scope_id', $organization->id)->where('user_id', $actor->id)->lockForUpdate()->first();
            $this->assertOwner($actor, $organization);
            abort_unless(in_array($organization->status, ['active', 'archived'], true), 404);
            if (! hash_equals($this->version($organization), $version)) {
                throw ValidationException::withMessages(['version' => __('lang.organization_lifecycle_changed')]);
            }
            if ($organization->name === $name && $organization->status === $status) return;
            $before = ['name' => $organization->name, 'status' => $organization->status];
            $metadata = $organization->metadata ?? [];
            $metadata['_organization_lifecycle_version'] = (int) ($metadata['_organization_lifecycle_version'] ?? 0) + 1;
            $organization->update(['name' => $name, 'status' => $status, 'metadata' => $metadata]);
            $action = $before['status'] === $status ? 'organization.renamed' : ($status === 'archived' ? 'organization.archived' : 'organization.restored');
            app(OrganizationAccessAudit::class)->record($organization, $actor, $action, details: ['before' => $before, 'after' => ['name' => $name, 'status' => $status]]);
        }, 3);
    }
}
