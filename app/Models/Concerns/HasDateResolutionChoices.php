<?php

namespace App\Models\Concerns;

/** Explicit local-time choices are transient input, never model attributes. */
trait HasDateResolutionChoices
{
    private array $dateResolutionChoices = [];

    public function chooseDateResolutions(array $choices): static
    {
        $this->dateResolutionChoices = $choices;

        return $this;
    }
}
