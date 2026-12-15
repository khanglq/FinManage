<?php

namespace App\Http\Requests\Roles;

use App\Services\Auth\PermissionCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings.roles.manage') ?? false;
    }

    public function rules(): array
    {
        $catalog = app(PermissionCatalog::class);
        $role = $this->route('role');

        return [
            'name' => ['required', 'string', 'max:125', 'regex:/^[a-z0-9_.-]+$/', Rule::unique('roles', 'name')->where('guard_name', 'web')->ignore($role?->id)],
            'display_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'permissions' => ['array'],
            'permissions.*' => ['string', Rule::in($catalog->permissionKeys())],
            'category_scope' => ['array'],
            'category_scope.*.type' => ['required', Rule::in(['category', 'sub_category'])],
            'category_scope.*.id' => ['required', 'integer'],
        ];
    }
}
