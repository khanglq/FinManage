<?php

namespace Tests\Feature\Personal;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PersonalTransactionValidationLanguageTest extends TestCase
{
    public function test_personal_transaction_required_fields_use_vietnamese_labels(): void
    {
        app()->setLocale('vi');
        $errors = Validator::make([], [
            'account_id' => 'required', 'sub_category_id' => 'required',
            'name' => 'required', 'amount' => 'required',
        ])->errors();

        self::assertSame('Trường tài khoản là bắt buộc.', $errors->first('account_id'));
        self::assertSame('Trường phân loại là bắt buộc.', $errors->first('sub_category_id'));
        self::assertSame('Trường tên là bắt buộc.', $errors->first('name'));
        self::assertSame('Trường số tiền là bắt buộc.', $errors->first('amount'));
    }

    public function test_english_validation_remains_available(): void
    {
        app()->setLocale('en');
        $errors = Validator::make([], ['amount' => 'required'])->errors();

        self::assertSame('The amount field is required.', $errors->first('amount'));
    }

    public function test_invalid_amount_and_date_are_explained_in_vietnamese(): void
    {
        app()->setLocale('vi');
        $errors = Validator::make(['amount' => 'abc', 'transaction_date' => 'invalid'], [
            'amount' => 'numeric', 'transaction_date' => 'date',
        ])->errors();

        self::assertSame('Trường số tiền phải là một số.', $errors->first('amount'));
        self::assertSame('Trường ngày giao dịch phải là ngày hợp lệ.', $errors->first('transaction_date'));
    }
}
