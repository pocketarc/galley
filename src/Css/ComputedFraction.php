<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class ComputedFraction implements ComputedLength
{
    public function __construct(
        private string $operator,
        private array $terms,
        private ?LengthScale $scale = null,
        private bool $percentageStep = false,
        private bool $percentageSum = false,
    ) {}

    public function keys(): iterable
    {
        yield 'fraction';
        yield $this->operator;
        if ($this->scale !== null) {
            yield '*';
            yield $this->scale->sign * $this->scale->numerator;
            yield $this->scale->denominator;
        }
        foreach ($this->terms as [$sign, $term]) {
            yield $sign;
            if ($term instanceof LengthScale) {
                yield $term->sign * $term->numerator;
                yield $term->denominator;
            } elseif ($term instanceof Length) {
                yield $term->key();
            } else {
                yield from $term->keys();
            }
            yield ',';
        }
        yield ')';
    }

    public function pixels(?int $basis, int $denominator = 1): int
    {
        // Parent expressions may keep fractional results until layout finishes, when whole-pixel values are required.
        $value = $this->evaluate($basis === null ? null : new LengthScale($basis, $denominator));
        if ($value->denominator !== 1) {
            throw new InvalidArgumentException(Length::PIXEL_ERROR);
        }

        return $value->sign * $value->numerator;
    }

    public function evaluate(?LengthScale $basis = null): LengthScale
    {
        $values = [];
        $sum = new LengthScale(0);
        foreach ($this->terms as [$sign, $term]) {
            $value = match (true) {
                $term instanceof LengthScale => $term,
                $term instanceof Length => $term->percentageFraction($basis ?? new LengthScale(0)),
                default => $term->evaluate($basis),
            };
            if ($this->operator === 'sum') {
                $sum = $sum->plus($value, $sign) ?? throw new InvalidArgumentException(Length::PIXEL_ERROR);
            } else {
                $values[] = $value;
            }
        }

        $result = match ($this->operator) {
            'sum' => $this->scale === null ? $sum
                : $sum->multiply($this->scale->numerator, $this->scale->denominator, $this->scale->sign < 0),
            'abs' => $values[0]->absolute(),
            'min', 'max', 'clamp' => LengthScale::choose($this->operator, $values),
            default => $this->stepped($values[0], $values[1], $basis === null),
        };
        // When measuring a label before its width is known, resolve the percentage after the box width is known so an oversized sum can fall within range.
        $intrinsic = $basis === null && $this->percentageSum && $this->scale === null;
        if ($result === null || (!$intrinsic && $result->absolute()->compare(new LengthScale(Length::MAX_PIXELS)) > 0)) {
            throw new InvalidArgumentException(Length::PIXEL_ERROR);
        }

        return $result;
    }

    private function stepped(LengthScale $value, LengthScale $step, bool $intrinsic): ?LengthScale
    {
        if ($step->numerator === 0) {
            // Before the label's width is known, a percentage step can evaluate to zero. Recalculate the step when the final width is known.
            if ($intrinsic && $this->percentageStep) {
                return new LengthScale(0);
            }
            throw new InvalidArgumentException('The step in a CSS calculation must be nonzero.');
        }

        return $value->stepped($this->operator, $step);
    }
}
