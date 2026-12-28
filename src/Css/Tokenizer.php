<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\WinAnsi;

final class Tokenizer
{
    public const array CLOSING = ['(' => ')', '[' => ']', '{' => '}'];

    // CSS Syntax excludes nonbreaking spaces and bidirectional override characters from identifier code
    // points.
    private const string NAME_START = 'a-zA-Z_\x{b7}\x{c0}-\x{d6}\x{d8}-\x{f6}\x{f8}-\x{37d}\x{37f}-\x{1fff}'
        .'\x{200c}\x{200d}\x{203f}\x{2040}\x{2070}-\x{218f}\x{2c00}-\x{2fef}\x{3001}-\x{d7ff}'
        .'\x{f900}-\x{fdcf}\x{fdf0}-\x{fffd}\x{10000}-\x{10ffff}';
    private const string ESCAPE = '\x1e[0-9]++\x1e';
    public const string ESCAPABLE_IDENTIFIER = '(?:-?(?:['.self::NAME_START.']|'.self::ESCAPE.')|--)'
        .'(?:['.self::NAME_START.'0-9-]++|'.self::ESCAPE.')*+';
    public const string IDENTIFIER = '(?:-?['.self::NAME_START.']|--)['.self::NAME_START.'0-9-]*+';

    // With `(*UTF)`, UTF-8 identifiers are accepted while whitespace and digits remain ASCII. PHP's `r`
    // modifier blocks case-insensitive matches across the ASCII boundary, so `ſ` cannot match `s` in keyword
    // patterns.
    public const string ESCAPABLE_IDENTIFIER_TOKEN = '/(*UTF)('.self::ESCAPABLE_IDENTIFIER.')\s*+/A';

    private const int MAX_DIAGNOSTIC_STRING_BYTES = 65536;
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

    public static function declarationBoundary(string $source, string $delimiters, int $offset = 0): ?int
    {
        $tokens = '()[]{}\\'.$delimiters;
        $closing = [];
        while ($offset < strlen($source)) {
            $offset += strcspn($source, $tokens, $offset);
            if (!isset($source[$offset])) {
                break;
            }
            $token = $source[$offset];
            if ($token === '\\') {
                if (!isset($source[$offset + 1])) {
                    return null;
                }
                $offset += 2;
                continue;
            }
            if ($closing === [] && str_contains($delimiters, $token)) {
                if ($token === '!' && $offset > 0 && substr($source, $offset - 1, 4) === '<!--') {
                    $offset += 3;
                    continue;
                }

                return $offset;
            }
            if (isset(self::CLOSING[$token])) {
                $closing[] = self::CLOSING[$token];
            } elseif (str_contains(')]}', $token) && array_pop($closing) !== $token) {
                return null;
            }
            ++$offset;
        }

        return $closing === [] ? $offset : null;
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
        $end = self::declarationBoundary($value, ')', $opening + 1);

        return $end === null || $end === strlen($value) ? null : $end + 1;
    }

    public static function checkStrings(string $source, array $strings): void
    {
        if (!str_contains($source, "\x1f")) {
            return;
        }
        preg_match_all('/\x1f(\d++)\x1f/', $source, $matches);
        foreach ($matches[1] as $index) {
            // Composition is limited to printable text so selectors and link targets retain their original code points.
            if (!isset($strings[$index]) || preg_match(WinAnsi::UNSUPPORTED_TEXT, WinAnsi::compose($strings[$index])) !== 0) {
                throw new InvalidArgumentException(self::STRING_ERROR);
            }
        }
    }

    public static function prepare(string $css, ?array &$strings = null): string
    {
        // Rule, selector and declaration delimiters are literal inside CSS strings.
        $pattern = <<<'REGEX'
            ~ (?:/\*.*?\*/)+
            | "(?:[^"\\]++|\\.)*+" | '(?:[^'\\]++|\\.)*+'
            | \\(?:[0-9a-fA-F]{1,6}(?:\r\n|[ \t\r\n\f])?|[^\r\n\f])
            | ["'\x0b\x1e\x1f] ~sux
            REGEX;
        $escapeEnd = 0;
        $clean = preg_replace_callback($pattern, static function (array $match) use ($css, &$strings, &$escapeEnd): string {
            [$comment, $start] = $match[0];
            // Keep escaped commas and braces inside names when Galley splits rules and selector lists.
            if ($comment[0] === '\\' && $strings !== null) {
                $escapeEnd = $start + strlen($comment);
                $strings[] = $comment;

                return "\x1e".array_key_last($strings)."\x1e";
            }
            if ($comment[0] !== '/') {
                if ($strings === null || strlen($comment) === 1) {
                    throw new InvalidArgumentException('The CSS string is invalid.');
                }
                $strings[] = self::stringValue(substr($comment, 1, -1));

                return "\x1f".array_key_last($strings)."\x1f";
            }
            $before = $start > $escapeEnd ? $css[$start - 1] : '';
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

    public static function diagnostic(string $source, array $strings): string
    {
        if (strpbrk($source, "\v\x1e\x1f") === false) {
            return $source;
        }

        $remaining = self::MAX_DIAGNOSTIC_STRING_BYTES;

        return preg_replace_callback('/\x1f(\d++)\x1f|\x1e(\d++)\x1e/',
            static function (array $match) use ($strings, &$remaining): string {
                if (isset($match[2])) {
                    return strtr($strings[$match[2]], ["\\\x1e" => '\\1e ', "\\\x1f" => '\\1f ', "\\\v" => '\\b ']);
                }

                $value = $strings[$match[1]];
                if (strlen($value) > $remaining) {
                    return '"..."';
                }
                $remaining -= strlen($value);

                return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            },
            str_replace("\v", '/**/', $source));
    }

    public static function unsupportedDeclaration(
        string $declaration, array $strings, ?InvalidArgumentException $previous = null,
    ): InvalidArgumentException {
        $source = self::diagnostic($declaration, $strings);

        return new InvalidArgumentException("Unsupported CSS declaration: {$source}.", previous: $previous);
    }

    public static function dimensionUnits(string $source, array $strings): string
    {
        $pattern = '~(*UTF)(?<![a-zA-Z0-9_.#@\x1e\x80-\x{10ffff}-])[+-]?'.LengthScale::NUMBER
            .'\K'.self::ESCAPABLE_IDENTIFIER.'~';

        return preg_replace_callback($pattern, static function (array $token) use ($strings): string {
            $unit = self::identifierValue($token[0], $strings);

            // Keep escaped `e` and digits out of the number because decoding them can turn the unit into an exponent.
            return preg_match('/\A(?!e\z)[a-z]++\z/i', $unit) ? $unit : $token[0];
        }, $source) ?? throw new InvalidArgumentException('Invalid CSS rule.');
    }

    public static function keyword(string $token, array $strings): string
    {
        // Decode only complete identifiers. An escaped digit must not become a channel value, and an escaped
        // comma must not separate channels.
        $name = self::identifierValue($token, $strings);

        return preg_match('/\A[a-z][a-z0-9-]*+\z/i', $name) ? $name : $token;
    }

    public static function identifierValue(string $name, array $strings): string
    {
        if (!str_contains($name, "\x1e")) {
            return $name;
        }

        return preg_replace_callback('/\x1e([0-9]++)\x1e/',
            static fn (array $match) => self::stringValue($strings[$match[1]]), $name);
    }

    private static function stringValue(string $raw): string
    {
        $value = preg_replace_callback('~\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n\f])?|\r\n|[\r\n\f]|(.))|[\r\n\f]~isu',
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
                if ($code === 0 || $code > 0x10ffff || ($code >= 0xd800 && $code <= 0xdfff)) {
                    return "\u{fffd}";
                }
                if ($code < 0x80) {
                    return chr($code);
                }
                // CSS escapes identify Unicode code points directly. HTML decoding can reject control
                // characters or map character references to different characters.
                if ($code < 0xa0) {
                    return "\xc2".chr($code);
                }

                return html_entity_decode('&#'.$code.';', ENT_HTML401, 'UTF-8');
            }, $raw);

        return $value ?? throw new InvalidArgumentException('The CSS string is invalid.');
    }
}
