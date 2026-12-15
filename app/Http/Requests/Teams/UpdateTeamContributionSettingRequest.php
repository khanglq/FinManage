<?php

namespace App\Http\Requests\Teams;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTeamContributionSettingRequest extends FormRequest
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
            'default_contribution_account_id' => ['required', 'integer'],
            'default_contribution_sub_category_id' => ['required', 'integer'],
        ];
    }
}
