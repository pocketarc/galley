<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class SignedLength
{
    private function __construct(private Length $length, private int $sign) {}

    public static function parse(string $value, bool $viewport): ?self
    {
        $negative = str_starts_with($value, '-');
        $signed = $negative || str_starts_with($value, '+');
        $length = Length::parse($signed ? substr($value, 1) : $value, viewport: $viewport);

        return $length === null ? null : new self($length, $negative ? -1 : 1);
    }

    public function resolveForPage(ComputedFont $font, ComputedFont $root): int
    {
        return $this->sign * $font->pixels($this->length, $root);
    }

    public function resolve(
        int $fontSizePx,
        int $lineHeightPx,
        Font $font,
        ?Paper $paper = null,
        ?Font $rootFont = null,
    ): int {
        return $this->sign * $this->length->resolve($fontSizePx, paper: $paper, lineHeightPx: $lineHeightPx,
            font: $font, rootFont: $rootFont);
    }
}
