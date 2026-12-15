<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExplicitFinanceScopeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('financeModels')]
    public function test_finance_model_rejects_missing_scope(string $model): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Finance scope must be provided explicitly.');

        (new $model)->save();
    }

    public static function financeModels(): array
    {
        return array_map(static fn (string $model): array => [$model], [
            Account::class, Budget::class, Category::class,
            Goal::class, SubCategory::class, Transaction::class,
        ]);
    }
}
