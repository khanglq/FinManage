<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProjectCode implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreId = null, private readonly bool $checkUnique = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) return;
        $code = Str::lower(trim($value));
        if (ctype_digit($code) || $code === 'create') {
            $fail(__('lang.workspace_code_invalid'));
            return;
        }
        if (! $this->checkUnique) return;
        $query = DB::table('projects')->whereRaw('LOWER(TRIM(code)) = ?', [$code]);
        if ($this->ignoreId !== null) $query->where('id', '!=', $this->ignoreId);
        if ($query->exists()) $fail(__('validation.unique', ['attribute' => $attribute]));
    }
}
