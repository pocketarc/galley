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

    private function labelSteps(): array
    {
        if (is_int($this->length)) {
            return [null, 0, Length::MAX_PIXELS];
        }
        // Each percentage term must resolve to whole pixels at the same width, even when terms cancel out.
        $first = null;
        $multiple = 1;
        $change = 0;
        $limit = Length::MAX_PIXELS;
        foreach ($this->length->terms as [$sign, $term]) {
            $percentage = $term->labelPercentageScale();
            if ($percentage === null) {
                return [null, 0, 0];
            }
            if ($percentage->numerator === 0) {
                continue;
            }
            $first ??= $percentage;
            $ratio = $percentage->multiply($first->denominator, $first->numerator)?->multiply($multiple, 1);
            if ($ratio === null || $ratio->denominator > $limit || $ratio->numerator > Length::MAX_PIXELS) {
                return [null, 0, 0];
            }
            $multiple *= $ratio->denominator;
            $change = $change * $ratio->denominator + $sign * $ratio->sign * $ratio->numerator;
            $limit = min(intdiv($limit, $ratio->denominator), intdiv(Length::MAX_PIXELS, $ratio->numerator));
        }

        if ($first === null) {
            return [null, 0, $limit];
        }
        $step = (new LengthScale($multiple))->multiply($first->denominator, $first->numerator);

        return $step === null ? [null, 0, 0] : [$step, $change, $limit];
    }

    public function labelWidths(
        int|float $left, int $advance, int|float $alignment, int $minimum, int $maximum, int|float $anchor,
    ): ?array {
        [$step, $change, $upper] = $this->labelSteps();
        $width = $step === null ? 1 : $step->numerator / $step->denominator;
        $fixed = is_int($this->length) ? $this->length : $this->length->fixedPx;
        $indent = $this->labelOffset();
        $growth = $this->hanging ? 0 : $change;
        // The text's starting position and remaining space both vary linearly with the box width.
        $space = -$advance / 1000 - $indent;
        $gain = $width - $growth;
        $start = $left + $anchor * $minimum / 1000 + $indent + $alignment * $space;
        $shift = $growth - $anchor * $width + $alignment * $gain;
        $lower = 0;
        foreach ([
            [-$minimum / 1000, $width], [$maximum / 1000, -$width],
            [Length::MAX_PIXELS + $fixed, $change], [Length::MAX_PIXELS - $fixed, -$change],
            [$space, $gain], [$start, $shift],
        ] as [$value, $slope]) {
            if ($slope > 0) {
                $lower = max($lower, (-$value - 1e-9) / $slope);
            } elseif ($slope < 0) {
                $upper = min($upper, (-$value - 1e-9) / $slope);
            } elseif (round($value, 9) < 0) {
                return null;
            }
        }

        if ($step === null) {
            return $lower <= $upper ? [$lower, $upper, null] : null;
        }

        return ceil($lower) <= floor($upper) ? [ceil($lower) * $width, floor($upper) * $width, $step] : null;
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
