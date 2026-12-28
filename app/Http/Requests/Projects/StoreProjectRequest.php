<?php

namespace App\Http\Requests\Projects;

use App\Rules\ProjectCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'organization_id' => ['required', 'integer', Rule::exists('finance_scopes', 'id')->where('type', 'organization')->where('status', 'active')->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64', 'alpha_dash:ascii', new ProjectCode(checkUnique: false)],
            'description' => ['nullable', 'string'],
            'status' => ['required', Rule::in(['active', 'paused', 'completed', 'archived'])],
            'color' => ['nullable', 'string', 'max:32'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'date_resolutions' => ['sometimes', 'array:starts_at,ends_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'currency' => ['nullable', 'string', 'size:3'],
            'business_timezone' => ['nullable', 'string', 'timezone:all_with_bc'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'creation_request_id' => ['nullable', 'uuid'],
        ];
    }
}
