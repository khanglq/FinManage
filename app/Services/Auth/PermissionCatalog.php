<?php

namespace App\Services\Auth;

use Illuminate\Support\Collection;

class PermissionCatalog
{
    public function groups(): array
    {
        return collect(config('rbac.groups', []))
            ->sortBy('sort_order')
            ->map(function (array $group, string $key): array {
                $group['key'] = $key;
                $group['permissions'] = collect($group['permissions'] ?? [])
                    ->map(function (array $permission, string $permissionKey): array {
                        return ['key' => $permissionKey, ...$permission];
                    })
                    ->values()
                    ->all();

                return $group;
            })
            ->values()
            ->all();
    }

    public function permissionKeys(): array
    {
        return $this->rawGroups()
            ->flatMap(fn (array $group): array => array_keys($group['permissions'] ?? []))
            ->values()
            ->all();
    }

    public function translationKeys(): array
    {
        return $this->rawGroups()
            ->flatMap(function (array $group): array {
                $keys = array_filter([$group['label_key'] ?? null, $group['description_key'] ?? null]);

                foreach ($group['permissions'] ?? [] as $permission) {
                    $keys[] = $permission['label_key'] ?? null;
                    $keys[] = $permission['description_key'] ?? null;
                }

                return array_filter($keys);
            })
            ->unique()
            ->values()
            ->all();
    }

    private function rawGroups(): Collection
    {
        return collect(config('rbac.groups', []))->sortBy('sort_order');
    }
}
