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
            $match = self::query(trim($query), $paper, $font);
            if ($match !== self::None && $result !== self::AnySize) {
                $result = $match;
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

    private static function query(string $query, Paper $paper, Font $font): self
    {
        $offset = 0;
        $matches = true;
        $negate = false;
        if (preg_match('/\A(?:(not|only)\s+)?(print|all|screen)(?:\s+and\s+|\z)/', $query, $type)) {
            // Before a media type, `not` negates the whole query, including its condition.
            $negate = $type[1] === 'not';
            $matches = $type[2] !== 'screen';
            $offset = strlen($type[0]);
            if ($offset === strlen($query)) {
                return $matches !== $negate ? self::AnySize : self::None;
            }
        }
        $condition = self::condition($query, $offset, $paper, $font);

        return ($matches && $condition) !== $negate ? self::BySize : self::None;
    }

    private static function condition(string $query, int $offset, Paper $paper, Font $font): bool
    {
        $typed = $offset > 0;
        $parents = [];
        $left = $operator = null;
        while (true) {
            if ($left === null && preg_match('/not\s+/A', $query, $token, 0, $offset)) {
                $operator = 'not';
                $offset += strlen($token[0]);
            }
            if (!preg_match('/(\([^()]*+\)|\()\s*/A', $query, $token, 0, $offset)) {
                throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
            }
            $offset += strlen($token[0]);
            if ($token[1] === '(') {
                $parents[] = [$left, $operator];
                $left = $operator = null;
                continue;
            }

            $value = self::feature($token[1], $paper, $font);
            while (true) {
                $value = self::combine($left, $operator, $value);
                if ($parents === [] || !preg_match('/\)\s*/A', $query, $token, 0, $offset)) {
                    break;
                }
                $offset += strlen($token[0]);
                [$left, $operator] = array_pop($parents);
            }
            if ($parents === [] && $offset === strlen($query)) {
                return $value;
            }

            // A group cannot mix `and` and `or`. After a media type, conditions joined by `or` need their own parentheses.
            if (!preg_match('/(and|or)\s+/A', $query, $token, 0, $offset)
                || ($operator !== null && $operator !== $token[1])
                || ($typed && $parents === [] && $token[1] === 'or')) {
                throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
            }
            $left = $value;
            $operator = $token[1];
            $offset += strlen($token[0]);
        }
    }

    private static function combine(?bool $left, ?string $operator, bool $right): bool
    {
        return match ($operator) {
            null => $right,
            'not' => !$right,
            'and' => $left && $right,
            'or' => $left || $right,
            default => throw new LogicException($operator),
        };
    }

    private static function feature(string $term, Paper $paper, Font $font): bool
    {
        $expression = trim(substr($term, 1, -1));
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
