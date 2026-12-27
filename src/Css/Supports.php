<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class Supports
{
    private const string FUNCTION_START = '/(*UTF)('.Tokenizer::ESCAPABLE_IDENTIFIER.')?\(\s*+/A';

    public static function open(string $source, int &$offset, array $strings): bool
    {
        $start = $offset;
        // Braces and semicolons inside a function remain part of the condition.
        $closing = [];
        $valid = true;
        while ($offset < strlen($source)) {
            $offset += strcspn($source, '()[]{};\\', $offset);
            $token = $source[$offset] ?? '';
            if ($token === '' || ($closing === [] && $token === '}')) {
                return false;
            }
            ++$offset;
            if ($token === '\\') {
                $offset += isset($source[$offset]) ? 1 : 0;
                continue;
            }
            if ($closing === [] && $token === ';') {
                return false;
            }
            if ($closing === [] && $token === '{') {
                $query = trim(substr($source, $start, $offset - $start - 1));
                if ($valid && self::matches($query, $strings)) {
                    return true;
                }
                // A feature query can guard rules that Galley cannot parse.
                self::skipBlock($source, $offset);

                return false;
            }
            if (isset(Tokenizer::CLOSING[$token])) {
                $closing[] = Tokenizer::CLOSING[$token];
            } elseif ($token !== ';') {
                if (end($closing) === $token) {
                    array_pop($closing);
                } else {
                    $valid = false;
                }
            }
        }

        return false;
    }

    private static function skipBlock(string $source, int &$offset): void
    {
        $depth = 1;
        do {
            $offset += strcspn($source, '{}\\', $offset);
            $token = $source[$offset] ?? throw new InvalidArgumentException('Invalid CSS rule.');
            ++$offset;
            if ($token === '\\') {
                $offset += isset($source[$offset]) ? 1 : 0;
            } else {
                $depth += $token === '{' ? 1 : -1;
            }
        } while ($depth > 0);
    }

    private static function operator(string $query, int &$offset, array $strings): ?string
    {
        if (!preg_match(Tokenizer::ESCAPABLE_IDENTIFIER_TOKEN, $query, $token, 0, $offset) || $token[0] === $token[1]) {
            return null;
        }
        $offset += strlen($token[0]);

        return strtolower(Tokenizer::keyword($token[1], $strings));
    }

    private static function matches(string $query, array $strings): bool
    {
        $offset = 0;
        $parents = [];
        $left = $operator = null;
        while (true) {
            if ($left === null) {
                $operator = self::operator($query, $offset, $strings);
                if ($operator !== null && $operator !== 'not') {
                    return false;
                }
            }
            if (!preg_match(self::FUNCTION_START, $query, $token, 0, $offset)) {
                return false;
            }
            $name = $token[1] ?? '';
            $opening = $offset + strlen($name);
            $offset += strlen($token[0]);
            $next = $offset;
            if ($name === '' && (preg_match(self::FUNCTION_START, $query, $token, 0, $offset)
                || self::operator($query, $next, $strings) === 'not')) {
                $parents[] = [$left, $operator];
                $left = $operator = null;
                continue;
            }
            $end = Tokenizer::functionEnd($query, $opening);
            if ($end === null) {
                return false;
            }
            $function = strtolower(Tokenizer::keyword($name, $strings));
            $value = self::feature($function, trim(substr($query, $offset, $end - $offset - 1)), $strings);
            $offset = $end;
            while (true) {
                $value = match ($operator) {
                    'and' => $left && $value,
                    'or' => $left || $value,
                    'not' => !$value,
                    default => $value,
                };
                $offset += strspn($query, " \t\r\n\f\v", $offset);
                if ($parents === [] || ($query[$offset] ?? '') !== ')') {
                    break;
                }
                ++$offset;
                [$left, $operator] = array_pop($parents);
            }
            if ($offset === strlen($query)) {
                return $parents === [] && $value;
            }
            $join = self::operator($query, $offset, $strings);
            if (!in_array($join, ['and', 'or'], true) || ($operator !== null && $operator !== $join)) {
                return false;
            }
            $left = $value;
            $operator = $join;
        }
    }

    private static function feature(string $function, string $input, array $strings): bool
    {
        try {
            if ($function === 'at-rule') {
                return Stylesheet::supportsAtRule($input, $strings);
            }
            if ($function === 'selector') {
                // Check every argument for `@supports selector()`. Its query syntax is strict, unlike
                // forgiving `:is()` and `:where()` lists.
                Selector::fromTokens($input, $strings, strict: true);

                return true;
            }
            // A trailing semicolon makes a declaration query fail.
            if ($function !== '' || Tokenizer::declarationBoundary($input, ';') !== strlen($input)) {
                return false;
            }

            return Declarations::parse($input, strings: $strings, pseudo: true) !== [];
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
