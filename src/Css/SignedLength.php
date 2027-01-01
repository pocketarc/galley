<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class SignedLength
{
    private function __construct(private Length $length) {}

    public static function parse(string $value, bool $viewport): ?self
    {
        $length = Length::parse($value, viewport: $viewport, signed: true);

        return $length === null ? null : new self($length);
    }

    public function resolveForFont(ComputedFont $font, ComputedFont $root, ?Paper $viewport = null): int
    {
        return $font->pixels($this->length, $root, viewport: $viewport);
    }

    public function resolveForMedia(Font $font): int
    {
        return $this->length->resolve(font: $font);
    }
}
