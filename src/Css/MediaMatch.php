<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use LogicException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

enum MediaMatch
{
    case None;
    case BySize;
    case AnySize;

    public static function evaluate(string $list, Paper $paper, Font $font = Font::Courier): self
    {
        if ($list === '') {
            return self::AnySize;
        }

        $result = self::None;
        foreach (explode(',', strtolower($list)) as $query) {
            $query = trim($query);
            $terms = preg_split('/(?<=[\s)])and\s+/', $query);
            $matches = true;
            $negate = false;
            if (!str_starts_with($query, '(')) {
                $type = trim(array_shift($terms));
                if (!preg_match('/\A(?:(not|only)\s+)?(print|all|screen)\z/', $type, $parts)) {
                    throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
                }
                $negate = $parts[1] === 'not';
                $matches = $parts[2] !== 'screen';
            }
            foreach ($terms as $term) {
                $matches = self::feature(trim($term), $paper, $font) && $matches;
            }
            if ($matches !== $negate && $result !== self::AnySize) {
                $result = $terms === [] ? self::AnySize : self::BySize;
            }
        }

        return $result;
    }

    public function within(self $outer): self
    {
        if ($outer === self::None || $this === self::None) {
            return self::None;
        }

        return $outer === self::BySize ? self::BySize : $this;
    }

    private static function feature(string $term, Paper $paper, Font $font): bool
    {
        if (!preg_match('/\A\(([^()]*)\)\z/', $term, $parts)) {
            throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }
        $expression = trim($parts[1]);
        // Paper width and height are always positive, so all four media features are true in a boolean context.
        if (in_array($expression, ['width', 'height', 'aspect-ratio', 'orientation'], true)) {
            return true;
        }
        if (preg_match('/\Aorientation\s*:\s*(portrait|landscape)\z/', $expression, $parts)) {
            $orientation = $paper->heightPx >= $paper->widthPx ? 'portrait' : 'landscape';

            return $parts[1] === $orientation;
        }
        if (preg_match('/\A(min-|max-)?(width|height|aspect-ratio)\s*:\s*(.+)\z/s', $expression, $parts)) {
            $operator = match ($parts[1]) {
                'min-' => '>=',
                'max-' => '<=',
                default => '=',
            };

            return self::matches(self::compare($parts[2], $parts[3], $paper, $font, $term), $operator);
        }

        $parts = array_map('trim', preg_split('/([<>]=?|=)/', $expression, 4, PREG_SPLIT_DELIM_CAPTURE));
        if (count($parts) === 3) {
            [$left, $operator, $right] = $parts;
            $comparison = in_array($left, ['width', 'height', 'aspect-ratio'], true)
                ? self::compare($left, $right, $paper, $font, $term)
                : -self::compare($right, $left, $paper, $font, $term);

            return self::matches($comparison, $operator);
        }
        if (count($parts) === 5 && $parts[1] !== '=' && $parts[1][0] === $parts[3][0]) {
            [$left, $first, $feature, $second, $right] = $parts;
            // Both comparisons must parse even if the first is false.
            $before = -self::compare($feature, $left, $paper, $font, $term);
            $after = self::compare($feature, $right, $paper, $font, $term);

            return self::matches($before, $first) && self::matches($after, $second);
        }

        throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
    }

    private static function compare(string $name, string $value, Paper $paper, Font $font, string $term): int
    {
        if ($name === 'aspect-ratio') {
            return AspectRatio::compare($paper, $value)
                ?? throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }
        $signed = str_starts_with($value, '-') || str_starts_with($value, '+');
        if (($name !== 'width' && $name !== 'height')
            || ($limit = Length::parse($signed ? substr($value, 1) : $value)?->resolve(font: $font)) === null) {
            throw new InvalidArgumentException("Unsupported CSS media query: {$term}.");
        }
        $actual = $name === 'width' ? $paper->widthPx : $paper->heightPx;

        return $actual <=> (str_starts_with($value, '-') ? -$limit : $limit);
    }

    private static function matches(int $comparison, string $operator): bool
    {
        return match ($operator) {
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            '=' => $comparison === 0,
            default => throw new LogicException($operator),
        };
    }
}
