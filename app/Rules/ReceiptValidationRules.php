<?php

namespace App\Rules;

final class ReceiptValidationRules
{
    /** @return array<int, string> */
    public static function rules(): array
    {
        return [
            'nullable',
            'file',
            'mimetypes:'.implode(',', config('finmanage.receipts.allowed_types')),
            'max:'.config('finmanage.receipts.max_file_kib'),
        ];
    }
}
