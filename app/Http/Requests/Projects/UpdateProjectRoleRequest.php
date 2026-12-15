<?php

namespace App\Http\Requests\Projects;

use App\Models\Project;
use App\Models\Role;
use App\Services\Auth\PermissionCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProjectRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('projects.roles.manage') ?? false;
    }

    public function rules(): array
    {
        $catalog = app(PermissionCatalog::class);
        $project = $this->route('project');
        $role = $this->route('role');
        $projectId = $project instanceof Project ? $project->id : null;
        $roleId = $role instanceof Role ? $role->id : null;

        return [
            'name' => [
                'required',
                'string',
                'max:125',
                'regex:/^[a-z0-9_.-]+$/',
                Rule::unique('roles', 'name')->where(fn ($query) => $query
                    ->where('guard_name', 'web')
                    ->where('project_id', $projectId))->ignore($roleId),
            ],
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
