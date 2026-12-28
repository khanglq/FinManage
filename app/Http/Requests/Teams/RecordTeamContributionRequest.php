<?php

namespace App\Http\Requests\Teams;

use Illuminate\Foundation\Http\FormRequest;

class RecordTeamContributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'uuid'],
            'contributor_user_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'contributed_at' => ['required', 'date'],
            'date_resolutions' => ['sometimes', 'array:contributed_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'team_account_id' => ['nullable', 'integer'],
            'team_sub_category_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
