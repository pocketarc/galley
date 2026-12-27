<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final readonly class TextSpacing
{
    public bool $hasPercentage;

    private function __construct(
        private ?LengthCalculation $value,
        private ?ComputedFont $source = null,
    ) {
        $this->hasPercentage = $value->hasPercentage ?? false;
    }

    public static function normal(): self
    {
        return new self(null);
    }

    public static function parse(string $value, bool $viewport): ?self
    {
        if ($value === 'normal') {
            return self::normal();
        }
        $length = LengthComparison::parse($value, $viewport);

        return $length === null ? null : new self($length);
    }

    public function declaredOn(ComputedFont $font): self
    {
        return new self($this->value, $font);
    }

    public function pixels(ComputedFont $root, int $size, ?Paper $viewport): int
    {
        return $this->value?->pixels($this->source ?? $root, $root, $size, $viewport) ?? 0;
    }
}
