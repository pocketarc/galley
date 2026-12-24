<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class AnPlusB
{
    private function __construct(private int $step, private int $offset) {}

    public static function first(): self
    {
        return new self(0, 1);
    }

    public static function parse(string $expression): ?self
    {
        $expression = strtolower(trim($expression));
        if ($expression === 'even' || $expression === 'odd') {
            return new self(2, $expression === 'even' ? 0 : 1);
        }
        if (preg_match('/\A[+-]?\d+\z/', $expression)) {
            $step = '0';
            $offset = $expression;
        } elseif (preg_match('/\A([+-]?\d*)n(?:\s*([+-])\s*(\d+))?\z/', $expression, $parts)) {
            $step = match ($parts[1]) {
                '', '+' => '1',
                '-' => '-1',
                default => $parts[1],
            };
            $offset = isset($parts[2]) ? $parts[2].$parts[3] : '0';
        } else {
            return null;
        }

        if ($step < -2147483648 || $step > 2147483647 || $offset < -2147483648 || $offset > 2147483647) {
            return null;
        }

        $step = intval($step);
        $offset = intval($offset);
        if ($step > 0 && $offset < 0) {
            $offset = $offset % $step + $step;
        }

        return new self($step, $offset);
    }

    public function matches(int $position): bool
    {
        if ($this->step === 0) {
            return $position === $this->offset;
        }
        if ($this->step > 0 ? $position < $this->offset : $position > $this->offset) {
            return false;
        }

        return ($position - $this->offset) % $this->step === 0;
    }
}
