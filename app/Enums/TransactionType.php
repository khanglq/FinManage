<?php

namespace App\Enums;

enum TransactionType: string
{
    case Income = 'income';
    case Expense = 'expense';
    case UpcomingIncome = 'upcoming_income';
    case UpcomingExpense = 'upcoming_expense';

    public function settledType(): self
    {
        return match ($this) {
            self::UpcomingIncome => self::Income,
            self::UpcomingExpense => self::Expense,
            default => $this,
        };
    }

    public function isUpcoming(): bool
    {
        return in_array($this, [self::UpcomingIncome, self::UpcomingExpense], true);
    }
}
