<?php

namespace App\Services\Invitations;

use App\Models\FinanceScopeInvitation;
use App\Models\RoleCategoryPermission;
use App\Services\Auth\PermissionCatalog;

final class InvitationPermissionPreview
{
    public function forInvitation(FinanceScopeInvitation $invitation): array
    {
        $role = $invitation->role;
        if (! $role) {
            return ['available' => false, 'permissions' => [], 'categories' => []];
        }

        $role->loadMissing(['permissions', 'categoryPermissions.category', 'categoryPermissions.subCategory.category']);
        $catalog = collect(app(PermissionCatalog::class)->groups())
            ->flatMap(fn (array $group) => $group['permissions'])
            ->keyBy('key');

        return [
            'available' => true,
            'permissions' => $role->permissions->sortBy('name')->map(fn ($permission) => [
                'key' => $permission->name,
                'label_key' => $catalog->get($permission->name)['label_key'] ?? null,
            ])->values()->all(),
            'categories' => $role->categoryPermissions->map(fn (RoleCategoryPermission $grant) => [
                'category' => $grant->category?->name ?? $grant->subCategory?->category?->name,
                'sub_category' => $grant->subCategory?->name,
                'missing' => ($grant->category_id && ! $grant->category) || ($grant->sub_category_id && ! $grant->subCategory),
            ])->values()->all(),
        ];
    }
}
