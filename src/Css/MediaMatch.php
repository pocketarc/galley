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

    private const string TYPE = '/\A(?:(not|only)[\x09-\x0d ]++)?('.Tokenizer::ESCAPABLE_IDENTIFIER.')'
        .'(?:[\x09-\x0d ]++and[\x09-\x0d ]++|\z)/u';

    private const string KEYWORD = '/(*UTF)(?:\A|(?<=[\s(),:<>=]))'.Tokenizer::ESCAPABLE_IDENTIFIER.'(?=[\s),:<>=]|\z)/';

    public static function evaluate(string $list, Paper $paper, Font $font = Font::Courier, array $strings = []): self
    {
        if ($list === '') {
            return self::AnySize;
        }

        // Decode escapes only when they form whole keywords. Escaped punctuation and digits must not become
        // query operators, list separators or numeric values.
        if (str_contains($list, "\x1e")) {
            $list = preg_replace_callback(self::KEYWORD, static function (array $token) use ($strings): string {
                $name = Tokenizer::identifierValue($token[0], $strings);

                return preg_match('/\A[a-z][a-z0-9-]*+\z/i', $name) ? $name : $token[0];
            }, $list) ?? throw new InvalidArgumentException("Unsupported CSS media query: {$list}.");
        }

        $result = self::None;
        // Commas inside math functions separate arguments, while commas outside the condition start a new query.
        foreach (Tokenizer::splitList(strtolower($list), ',') as $query) {
            $match = self::query($query, $paper, $font);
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
        if (preg_match(self::TYPE, $query, $type)) {
            if (in_array($type[2], ['only', 'not', 'and', 'or', 'layer'], true)) {
                throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
            }
            // Before a media type, `not` negates the whole query, including its condition.
            $negate = $type[1] === 'not';
            // Unknown CSS media types are valid and evaluate false, so a later `print` alternative in the same
            // query can still match.
            $matches = $type[2] === 'print' || $type[2] === 'all';
            $offset = strlen($type[0]);
            if ($offset === strlen($query)) {
                return $matches !== $negate ? self::AnySize : self::None;
            }
        }
        [$condition, $scope] = self::condition($query, $offset, $paper, $font);

        return ($matches && $condition) !== $negate ? $scope : self::None;
    }

    private static function condition(string $query, int $offset, Paper $paper, Font $font): array
    {
        $typed = $offset > 0;
        $scope = self::AnySize;
        $parents = [];
        $left = $operator = null;
        while (true) {
            if ($left === null && preg_match('/not\s+/A', $query, $token, 0, $offset)) {
                $operator = 'not';
                $offset += strlen($token[0]);
            }
            $opening = $offset;
            if (!preg_match('/\(\s*/A', $query, $token, 0, $offset)) {
                throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
            }
            $offset += strlen($token[0]);
            if (preg_match('/(?:\(|not\s+)/A', $query, $token, 0, $offset)) {
                $parents[] = [$left, $operator];
                $left = $operator = null;
                continue;
            }

            // Skip nested functions in one pass because repeatedly scanning nested groups would make the cost grow quadratically.
            $end = Tokenizer::functionEnd($query, $opening)
                ?? throw new InvalidArgumentException("Unsupported CSS media query: {$query}.");
            $feature = MediaFeature::evaluate(substr($query, $opening, $end - $opening), $paper, $font);
            $offset = $end + strspn($query, " \t\r\n\f\v", $end);
            // A size test inside a negated group still makes the query's page rules size-dependent.
            if ($feature->bySize) {
                $scope = self::BySize;
            }
            $value = $feature->matches;
            while (true) {
                $value = self::combine($left, $operator, $value);
                if ($parents === [] || !preg_match('/\)\s*/A', $query, $token, 0, $offset)) {
                    break;
                }
                $offset += strlen($token[0]);
                [$left, $operator] = array_pop($parents);
            }
            if ($parents === [] && $offset === strlen($query)) {
                return [$value, $scope];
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
}
