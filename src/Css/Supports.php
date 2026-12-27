<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final class Supports
{
    private const array CLOSING = ['(' => ')', '[' => ']', '{' => '}'];

    public static function open(string $source, int &$offset, array $strings): bool
    {
        $offset += strlen('@supports');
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
            if (isset(self::CLOSING[$token])) {
                $closing[] = self::CLOSING[$token];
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

    private static function matches(string $query, array $strings): bool
    {
        $offset = 0;
        $parents = [];
        $left = $operator = null;
        while (true) {
            if ($left === null && preg_match('/not\s+/Ai', $query, $token, 0, $offset)) {
                $operator = 'not';
                $offset += strlen($token[0]);
            }
            if (!preg_match('/([a-z_-][a-z0-9_-]*)?\(\s*/Ai', $query, $token, 0, $offset)) {
                return false;
            }
            $function = strtolower($token[1] ?? '');
            $opening = $offset + strlen($function);
            $offset += strlen($token[0]);
            if ($function === '' && preg_match('/(?:not\s+|(?:[a-z_-][a-z0-9_-]*)?\()/Ai', $query, $token, 0, $offset)) {
                $parents[] = [$left, $operator];
                $left = $operator = null;
                continue;
            }
            $end = Tokenizer::functionEnd($query, $opening);
            if ($end === null) {
                return false;
            }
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
            if (!preg_match('/(and|or)\s+/Ai', $query, $token, 0, $offset)
                || ($operator !== null && $operator !== strtolower($token[1]))) {
                return false;
            }
            $left = $value;
            $operator = strtolower($token[1]);
            $offset += strlen($token[0]);
        }
    }

    private static function feature(string $function, string $input, array $strings): bool
    {
        try {
            Tokenizer::checkStrings($input);
            if ($function === 'at-rule') {
                return Stylesheet::supportsAtRule($input);
            }
            if ($function === 'selector') {
                // Check every argument for `@supports selector()`. Its query syntax is strict, unlike
                // forgiving `:is()` and `:where()` lists.
                (new SelectorParser($input, $strings, strict: true))->parse();

                return true;
            }
            // A trailing semicolon makes a declaration query fail.
            if ($function !== '' || str_contains($input, ';')) {
                return false;
            }

            return Declarations::parse($input, strings: $strings, pseudo: true) !== [];
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
