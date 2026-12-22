<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final class SectionPlan
{
    private array $ends = [];
    private array $flexible = [];
    private array $required = [];

    public function allowAlternative(): void
    {
        $this->flexible[count($this->ends)] = true;
    }

    public function endSide(): ?int
    {
        return $this->required[count($this->ends)] ?? null;
    }

    public function finish(int $side): void
    {
        $this->ends[] = $side;
    }

    public function retry(): bool
    {
        // A retry can help only if an earlier break can change the section's starting side.
        for ($index = count($this->ends) - 1; $index >= 0; --$index) {
            if (isset($this->required[$index])) {
                return false;
            }
            $this->required[$index] = 1 - $this->ends[$index];
            if (isset($this->flexible[$index])) {
                $this->restart();

                return true;
            }
        }

        return false;
    }

    public function restart(): void
    {
        $this->ends = $this->flexible = [];
    }
}
