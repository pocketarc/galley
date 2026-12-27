<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class FontRelativeColor
{
    private function __construct(private array $colors) {}

    public static function parse(string $value, bool $partial): ?self
    {
        try {
            $signs = CalculationParser::colorSigns($value);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (!$signs) {
            return null;
        }

        $sizes = [];
        $offset = 0;
        foreach ($signs as $start => [$end, $changes]) {
            if ($start < $offset) {
                return null;
            }
            $offset = $end;
            $sizes += $changes;
        }
        ksort($sizes);

        // Every possible color must be valid before the cascade, even in rules that never match.
        $colors = [];
        foreach ($sizes as $size => $_) {
            $offset = 0;
            $expression = '';
            foreach ($signs as $start => [$end, $changes]) {
                $sign = $changes[1];
                foreach ($changes as $threshold => $next) {
                    if ($size >= $threshold) {
                        $sign = $next;
                    }
                }
                $expression .= substr($value, $offset, $start - $offset).'sign('.$sign.')';
                $offset = $end;
            }
            $expression .= substr($value, $offset);
            $color = $partial ? Color::parsePaint($expression, partial: true) : Color::parse($expression);
            if ($color === null) {
                return null;
            }
            $colors[$size] = $color;
        }

        return new self($colors);
    }

    public function atSize(int $size): string
    {
        $color = $this->colors[1];
        foreach ($this->colors as $threshold => $next) {
            if ($size < $threshold) {
                break;
            }
            $color = $next;
        }

        return $color;
    }
}
