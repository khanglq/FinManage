<?php

namespace App\Http\Requests\Personal;

use Illuminate\Foundation\Http\FormRequest;

class StorePersonalContributionRequest extends FormRequest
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
            'team_id' => ['required', 'integer'],
            'personal_account_id' => ['required', 'integer'],
            'personal_sub_category_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'contributed_at' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
