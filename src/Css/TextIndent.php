<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final readonly class TextIndent
{
    private function __construct(
        public int|Length $length,
        public bool $negative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value, bool $viewport = true): ?self
    {
        $length = null;
        $negative = $hanging = $eachLine = false;
        foreach (preg_split('/\s+/', $value, 4) as $token) {
            if ($token === 'hanging' && !$hanging) {
                $hanging = true;
            } elseif ($token === 'each-line' && !$eachLine) {
                $eachLine = true;
            } elseif ($length === null) {
                $negative = str_starts_with($token, '-');
                $number = $negative || str_starts_with($token, '+') ? substr($token, 1) : $token;
                $length = Length::parse($number, percentage: true, viewport: $viewport);
                if ($length === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $length === null ? null : new self($length, $negative, $hanging, $eachLine);
    }

    public function computed(ComputedFont $font, ComputedFont $root, ?Paper $paper = null): self
    {
        if (is_int($this->length) || $this->length->isPercentage()) {
            return $this;
        }
        $pixels = $font->pixels($this->length, $root, viewport: $paper);

        return new self($pixels, $this->negative, $this->hanging, $this->eachLine);
    }

    public function labelOffset(int|float $numerator = 0, int $scale = 1): int|float
    {
        $pixels = $this->length instanceof Length ? $this->length->percentageOf($numerator, $scale) : $this->length;

        return $this->hanging ? 0 : ($this->negative ? -$pixels : $pixels);
    }

    public function offsets(int $width, bool $firstInBlock, bool $continuation): array
    {
        $pixels = $this->length instanceof Length ? $this->length->resolve(percentOf: $width) : $this->length;
        $indent = $this->negative ? -$pixels : $pixels;
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
