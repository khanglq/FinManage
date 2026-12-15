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
            'code' => ['required', 'string', 'max:64', 'alpha_dash:ascii', new ProjectCode()],
            'description' => ['nullable', 'string'],
            'status' => ['required', Rule::in(['active', 'paused', 'completed', 'archived'])],
            'color' => ['nullable', 'string', 'max:32'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ];
    }
}
