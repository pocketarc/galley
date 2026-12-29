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

    public static function parse(string $expression, array $strings = []): ?self
    {
        $expression = strtolower(trim($expression));
        if ($strings !== [] && str_contains($expression, "\x1e")) {
            if (!preg_match('/(*UTF)([+-]?\d++|\+\x0b*+)?('.Tokenizer::ESCAPABLE_IDENTIFIER.')/A', $expression, $token)) {
                return null;
            }
            // An escaped digit can be part of the name in `n-5`, but it cannot provide the number in `n + 5`.
            $name = strtolower(Tokenizer::identifierValue($token[2], $strings));
            if (!preg_match('/\A(?:odd|even|-?n(?:-\d*)?)\z/', $name)
                || ($token[1] !== '' && str_starts_with($name, '-'))) {
                return null;
            }
            $expression = rtrim($token[1]).$name.substr($expression, strlen($token[0]));
        }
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

    public function fixedPosition(): ?int
    {
        return $this->step === 0 ? $this->offset : null;
    }

    public function repeatsBySideAfterCover(): bool
    {
        // For every n >= 2, the formula must match both sheets n and n + 2 or neither.
        return match ($this->step) {
            1 => $this->offset <= 2,
            2 => $this->offset <= 3,
            default => $this->step <= 0 && $this->offset <= 1,
        };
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
