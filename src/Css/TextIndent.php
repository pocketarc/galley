<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Paper;

final readonly class TextIndent
{
    private function __construct(
        public int|LengthSum $length,
        public bool $mayBeNegative,
        private bool $hanging,
        private bool $eachLine,
    ) {}

    public static function parse(string $value, bool $viewport = true): ?self
    {
        $value = strtolower($value);
        $length = null;
        $mayBeNegative = $hanging = $eachLine = false;
        $offset = 0;
        while ($offset < strlen($value)) {
            if (!preg_match('/\G(calc\([^()]*+\)|\S++)(?:\s++|\z)/', $value, $matches, 0, $offset)) {
                return null;
            }
            $offset += strlen($matches[0]);
            $token = $matches[1];
            if ($token === 'hanging' && !$hanging) {
                $hanging = true;
            } elseif ($token === 'each-line' && !$eachLine) {
                $eachLine = true;
            } elseif ($length === null) {
                $mayBeNegative = str_starts_with($token, '-') || str_starts_with($token, 'calc(');
                $length = LengthSum::parse($token, $viewport);
                if ($length === null) {
                    return null;
                }
            } else {
                return null;
            }
        }

        return $length === null ? null : new self($length, $mayBeNegative, $hanging, $eachLine);
    }

    public function computed(ComputedFont $font, ComputedFont $root, ?Paper $paper = null): self
    {
        if (is_int($this->length)) {
            return $this;
        }
        $length = $this->length->computed($font, $root, $paper);

        return new self($length, $this->mayBeNegative, $this->hanging, $this->eachLine);
    }

    public function labelOffset(int|float|null $numerator = null, int $scale = 1): int|float
    {
        $indent = $this->length;
        if ($indent instanceof LengthSum) {
            $indent = $numerator === null ? $indent->fixedPx : $indent->percentageOf($numerator, $scale);
        }

        return $this->hanging ? 0 : $indent;
    }

    public function offsets(int $width, bool $firstInBlock, bool $continuation): array
    {
        $indent = $this->length instanceof LengthSum ? $this->length->resolvePercentage($width) : $this->length;
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
