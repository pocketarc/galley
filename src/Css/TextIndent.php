<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final readonly class TextIndent
{
    private function __construct(
        public int|Length $length,
        public bool $negative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value): ?self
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
                $length = Length::parse($number, percentage: true, viewport: true);
                if ($length === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $length === null ? null : new self($length, $negative, $hanging, $eachLine);
    }

    public function computed(int $fontSizePx, int $lineHeightPx, Font $font, Paper $paper, Font $rootFont): self
    {
        if (is_int($this->length) || $this->length->isPercentage()) {
            return $this;
        }
        $pixels = $this->length->resolve($fontSizePx, paper: $paper, lineHeightPx: $lineHeightPx,
            font: $font, rootFont: $rootFont);

        return new self($pixels, $this->negative, $this->hanging, $this->eachLine);
    }

    public function offsets(int $width, bool $firstInBlock, bool $continuation): array
    {
        $pixels = $this->length instanceof Length ? $this->length->resolve(percentOf: $width) : $this->length;
        $indent = $this->negative ? -$pixels : $pixels;
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
