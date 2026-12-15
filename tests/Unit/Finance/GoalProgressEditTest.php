<?php

namespace Tests\Unit\Finance;

use App\Models\Goal;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GoalProgressEditTest extends TestCase
{
    public function test_edit_cannot_change_recorded_progress(): void
    {
        $goal = new Goal(['deposit_amount' => '50000.000']);
        $this->expectException(ValidationException::class);
        $goal->attributesForEdit(['name' => 'Goal', 'deposit_amount' => '60000']);
    }

    public function test_edit_preserves_progress_for_equal_or_omitted_value(): void
    {
        $goal = new Goal(['deposit_amount' => '50000.000']);
        $this->assertSame(['name' => 'Goal'], $goal->attributesForEdit(['name' => 'Goal', 'deposit_amount' => '50000']));
        $this->assertSame(['name' => 'Goal'], $goal->attributesForEdit(['name' => 'Goal']));
    }
}
