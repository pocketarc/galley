<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class SignedLength
{
    private function __construct(private Length $length, private int $sign) {}

    public static function parse(string $value, bool $viewport, bool $percentage = false): ?self
    {
        $negative = str_starts_with($value, '-');
        $signed = $negative || str_starts_with($value, '+');
        $length = Length::parse($signed ? substr($value, 1) : $value, percentage: $percentage, viewport: $viewport);

        return $length === null ? null : new self($length, $negative ? -1 : 1);
    }

    public function isPercentage(): bool
    {
        return $this->length->isPercentage();
    }

    public function resolvePercentage(int $basis): int
    {
        return $this->sign * $this->length->resolve(percentOf: $basis);
    }

    public function resolveForFont(ComputedFont $font, ComputedFont $root, ?Paper $viewport = null): int
    {
        return $this->sign * $font->pixels($this->length, $root, viewport: $viewport);
    }

    public function resolveForMedia(Font $font): int
    {
        return $this->sign * $this->length->resolve(font: $font);
    }
}
