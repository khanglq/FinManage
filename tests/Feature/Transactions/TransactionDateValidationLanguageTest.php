<?php

namespace Tests\Feature\Transactions;

use App\Http\Requests\Projects\StoreProjectTransactionRequest;
use App\Http\Requests\Transactions\StoreTransactionRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tests\TestCase;

class TransactionDateValidationLanguageTest extends TestCase
{
    public function test_planned_and_actual_date_errors_use_the_form_labels_in_both_languages(): void
    {
        foreach ([
            'en' => ['The planned transaction date is required.', 'The planned transaction date must be a valid date.', 'The transaction date is required.'],
            'vi' => ['Ngày dự kiến giao dịch là bắt buộc.', 'Ngày dự kiến giao dịch phải là ngày hợp lệ.', 'Ngày giao dịch là bắt buộc.'],
        ] as $locale => [$plannedRequired, $plannedInvalid, $actualRequired]) {
            app()->setLocale($locale);
            foreach ([StoreProjectTransactionRequest::transactionRules(), StoreTransactionRequest::transactionRules()] as $rules) {
                $dateRules = array_intersect_key($rules, array_flip(['transaction_date', 'due_date']));
                foreach (['upcoming_income', 'upcoming_expense'] as $type) {
                    $validator = Validator::make(['type' => $type], $dateRules);
                    $this->assertSame($plannedRequired, $validator->errors()->first('due_date'));
                    $validator = Validator::make(['type' => $type, 'due_date' => 'not-a-date'], $dateRules);
                    $this->assertSame($plannedInvalid, $validator->errors()->first('due_date'));
                }
                foreach (['income', 'expense'] as $type) {
                    $validator = Validator::make(['type' => $type], $dateRules);
                    $this->assertSame($actualRequired, $validator->errors()->first('transaction_date'));
                }
            }
            // Personal uses conditional Rule objects rather than string required_if rules.
            $validator = Validator::make([], ['due_date' => [Rule::requiredIf(true), 'nullable', 'date']]);
            $this->assertSame($plannedRequired, $validator->errors()->first('due_date'));
            $validator = Validator::make([], ['transaction_date' => [Rule::requiredIf(true), 'nullable', 'date']]);
            $this->assertSame($actualRequired, $validator->errors()->first('transaction_date'));
            $validator = Validator::make([], ['unrelated_field' => ['required']]);
            $this->assertSame(
                $locale === 'en' ? 'The unrelated field field is required.' : 'Trường unrelated field là bắt buộc.',
                $validator->errors()->first('unrelated_field'),
            );
            $validator = Validator::make([], ['account_id' => ['required']]);
            $this->assertSame(
                $locale === 'en' ? 'The account field is required.' : 'Trường tài khoản là bắt buộc.',
                $validator->errors()->first('account_id'),
            );
        }
    }
}
