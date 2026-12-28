<?php

namespace App\Http\Requests\Projects;

use App\Enums\TransactionType;
use App\Rules\ReceiptValidationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::transactionRules();
    }

    public function messages(): array
    {
        return ['sub_category_id.required' => __('lang.project_local_category_required')];
    }

    /**
     * @return array<string, mixed>
     */
    public static function transactionRules(): array
    {
        return [
            'expected_account_currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'global_sub_category_id' => ['prohibited'],
            'project_sub_category_id' => ['prohibited'],
            'sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'type' => ['required', Rule::enum(TransactionType::class)],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'transaction_date' => ['required_unless:type,upcoming_income,upcoming_expense', 'nullable', 'date'],
            'due_date' => ['required_if:type,upcoming_income,upcoming_expense', 'nullable', 'date'],
            'date_resolutions' => ['sometimes', 'array:transaction_date,due_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'receipt' => ReceiptValidationRules::rules(),
        ];
    }
}
