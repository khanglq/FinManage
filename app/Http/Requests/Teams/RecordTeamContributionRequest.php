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
            'team_account_id' => ['nullable', 'integer'],
            'team_sub_category_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
