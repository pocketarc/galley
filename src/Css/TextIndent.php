<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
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
        $tokens = LengthSum::components($value, 3);
        if ($tokens === null) {
            return null;
        }
        foreach ($tokens as $token) {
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

    private function labelPercentage(): ?LengthScale
    {
        $percentage = new LengthScale(0);
        foreach ($this->length->terms as [$sign, $term]) {
            try {
                $percentage = $percentage->plus($term->percentageScale(), $sign);
            } catch (InvalidArgumentException) {
                return null;
            }
            if ($percentage === null) {
                return null;
            }
        }

        return $percentage;
    }

    public function startsBeforeSheet(
        int|float $left, int $advance, int|float $alignment, int $minimum, int $maximum, int|float $anchor,
    ): bool {
        $percentage = $this->hanging || is_int($this->length) ? new LengthScale(0) : $this->labelPercentage();
        if ($percentage === null) {
            return false;
        }
        $lower = $anchor === 0 && is_int($left) ? max($minimum, $advance - $left * 1000) : $minimum;
        if ($lower > $maximum) {
            return true;
        }
        // The text start varies linearly with content width, so it falls farthest right at one of the two width limits.
        foreach ([$lower, $maximum] as $width) {
            $offset = $percentage->multiply($width, 1000);
            if ($offset === null) {
                return false;
            }
            $indent = $this->labelOffset() + $offset->sign * ($offset->numerator / $offset->denominator);
            $origin = $left - $anchor * (($width - $minimum) / 1000);
            $start = $origin + $indent + $alignment * (($width - $advance) / 1000 - $indent);
            if (round($start, 9) >= 0) {
                return false;
            }
        }

        return true;
    }

    public function minimumLabelWidth(int $measuredThousandths): ?int
    {
        if ($measuredThousandths === 0 || $this->hanging || is_int($this->length)) {
            return $measuredThousandths;
        }
        $percentage = $this->labelPercentage();
        $share = $percentage === null ? null : (new LengthScale())->plus($percentage, -1);
        if ($share === null) {
            return 0;
        }
        if ($share->sign < 0 || $share->numerator === 0) {
            return null;
        }
        $width = (new LengthScale($measuredThousandths))->multiply($share->denominator, $share->numerator);

        return $width === null ? 0 : intdiv($width->numerator, $width->denominator);
    }

    public function offsets(int $width, bool $firstInBlock, bool $continuation): array
    {
        $indent = $this->length instanceof LengthSum ? $this->length->resolvePercentage($width) : $this->length;
        $start = $firstInBlock || ($this->eachLine && !$continuation);

        return [$start !== $this->hanging ? $indent : 0, $this->hanging ? $indent : 0];
    }
}
