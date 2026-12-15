<?php

namespace Tests\Unit\Finance;

use Tests\TestCase;

class DualCategoryValidatorTest extends TestCase
{
    public function test_obsolete_dual_category_classes_are_not_available(): void
    {
        $this->assertFalse(class_exists('App\\Finance\\DualCategorySelection'));
        $this->assertFalse(class_exists('App\\Services\\Finance\\DualCategoryValidator'));
    }
}
