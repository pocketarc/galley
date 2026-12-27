<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\WinAnsi;

final class Tokenizer
{
    private const string STRING_ERROR = 'The CSS string contains a character outside Galley\'s supported text range.';

    public static function components(string $value, int $limit, bool $paint = false): ?array
    {
        $tokens = [];
        $offset = 0;
        $whitespace = " \t\r\n\f\v";
        // Spaces inside functions remain part of the shorthand value,
        // and a color may follow a function or border style immediately.
        $separators = '()'.$whitespace.($paint ? '#' : '');
        while ($offset < strlen($value)) {
            if (count($tokens) === $limit) {
                return null;
            }
            $start = $offset;
            if ($paint && $value[$offset] === '#') {
                ++$offset;
            }
            $offset += strcspn($value, $separators, $offset);
            if (($value[$offset] ?? '') === '(') {
                $offset = self::functionEnd($value, $offset);
            }
            if ($offset === null || $offset === $start) {
                return null;
            }
            $tokens[] = substr($value, $start, $offset - $start);
            $spaces = strspn($value, $whitespace, $offset);
            if (!$paint && $spaces === 0 && $offset < strlen($value)) {
                return null;
            }
            $offset += $spaces;
        }

        return $tokens;
    }

    public static function splitList(string $source, string $separator): iterable
    {
        $start = $depth = 0;
        for ($i = 0; $i < strlen($source); ++$i) {
            if ($source[$i] === '(') {
                ++$depth;
            } elseif ($source[$i] === ')') {
                --$depth;
            } elseif ($source[$i] === $separator && $depth === 0) {
                yield trim(substr($source, $start, $i - $start));
                $start = $i + 1;
            }
        }
        yield trim(substr($source, $start));
    }

    public static function functionEnd(string $value, int $opening): ?int
    {
        $offset = $opening + 1;
        $depth = 1;
        do {
            $offset += strcspn($value, '()', $offset);
            if (!isset($value[$offset])) {
                return null;
            }
            $depth += $value[$offset] === '(' ? 1 : -1;
            ++$offset;
        } while ($depth > 0);

        return $offset;
    }

    public static function prepare(string $css, ?array &$strings = null): string
    {
        // Rule, selector and declaration delimiters are literal inside CSS strings.
        $pattern = <<<'REGEX'
            ~(?:/\*.*?\*/)+|"(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+'|["'\x0b\x1f]~s
            REGEX;
        $clean = preg_replace_callback($pattern, static function (array $match) use ($css, &$strings): string {
            [$comment, $start] = $match[0];
            if ($comment[0] !== '/') {
                if ($strings === null || strlen($comment) === 1) {
                    throw new InvalidArgumentException('The CSS string is invalid.');
                }
                $strings[] = self::stringValue(substr($comment, 1, -1));

                return "\x1f".array_key_last($strings)."\x1f";
            }
            $before = $start > 0 ? $css[$start - 1] : '';
            $end = $start + strlen($comment);
            $after = $css[$end] ?? '';
            // A CSS comment between the characters of a comparison operator doesn't count as whitespace.
            if (($before === '<' || $before === '>') && $after === '=') {
                return '';
            }

            // CSS Syntax §6.2 allows a comment but forbids whitespace between the
            // + delimiter and the n identifier. A minus sign or number must share
            // a token with n.
            if ($before === '+' && ($after === 'n' || $after === 'N')) {
                return '';
            }
            if (($before === '.' && preg_match('/\d/', $after))
                || ($after === '.' && preg_match('/\d/', $css[$end + 1] ?? ''))) {
                return $strings === null ? ' ' : "\v";
            }

            if ($before === '.' || $before === ':' || in_array($after, ['.', '#', ':', '['], true)) {
                return '';
            }

            return $strings === null ? ' ' : "\v";
        }, $css, flags: PREG_OFFSET_CAPTURE);
        if ($clean === null) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }

        return trim(str_replace("\f", " ", $clean));
    }

    private static function stringValue(string $raw): string
    {
        $value = preg_replace_callback('~\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n\f])?|\r\n|[\r\n\f]|(.))|[\r\n\f]~is',
            static function (array $escape): string {
                if ($escape[0][0] !== '\\') {
                    throw new InvalidArgumentException('The CSS string is invalid.');
                }
                if (isset($escape[2])) {
                    return $escape[2];
                }
                if (!isset($escape[1])) {
                    return '';
                }
                $code = hexdec($escape[1]);
                return match ($code) {
                    0x00a0 => "\u{00a0}",
                    0x00a2 => '¢',
                    0x00a3 => '£',
                    0x00a4 => '¤',
                    0x00a5 => '¥',
                    0x00ad => "\u{00ad}",
                    0x200b => "\u{200b}",
                    0x00ab => '«',
                    0x00bb => '»',
                    0x2013 => '–',
                    0x2014 => '—',
                    0x2018 => '‘',
                    0x2019 => '’',
                    0x201a => '‚',
                    0x201c => '“',
                    0x201d => '”',
                    0x201e => '„',
                    0x2022 => '•',
                    0x2026 => '…',
                    0x2039 => '‹',
                    0x203a => '›',
                    0x20ac => '€',
                    default => $code <= 127 ? chr($code) : throw new InvalidArgumentException(self::STRING_ERROR),
                };
            }, $raw);
        if ($value === null || preg_match(WinAnsi::UNSUPPORTED_TEXT, $value) !== 0) {
            throw new InvalidArgumentException(self::STRING_ERROR);
        }

        return $value;
    }
}
