<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Layout\RunningStrings;

final readonly class MarginContent
{
    private const string NAMED_STRING = <<<'REGEX'
        ~string\(\s*([a-z0-9_-]++)\s*
          (?:,\s*(first-except|first|last|start)\s*)?
        \)\s*~Aix
        REGEX;

    private function __construct(private array $parts, public array $stringNames) {}

    public static function parse(string $value, array $strings, array $styles = []): ?self
    {
        if (in_array(strtolower($value), ['none', 'normal'], true)) {
            return null;
        }

        $parts = [];
        $names = [];
        $literal = '';
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset)) {
                $literal .= $strings[$token[1]];
                $offset += strlen($token[0]);
                continue;
            }
            if ($literal !== '') {
                $parts[] = self::collapseWhitespace($literal);
                $literal = '';
            }
            if (preg_match(self::NAMED_STRING, $value, $token, 0, $offset)
                && Declarations::isCustomIdentifier($token[1]) && strtolower($token[1]) !== 'none') {
                $names[$token[1]] = true;
                $parts[] = ['string' => $token[1], 'position' => strtolower($token[2] ?? 'first')];
                $offset += strlen($token[0]);
            } else {
                $parts[] = CounterReference::read($value, $offset, $strings, $styles)
                    ?? throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = self::collapseWhitespace($literal);
        }

        return new self($parts, $names);
    }

    public function needsPagination(?RunningStrings $strings = null): bool
    {
        foreach ($this->parts as $part) {
            if ($part instanceof CounterReference && $part->name === 'pages') {
                return true;
            }
            if (is_array($part) && !$strings?->known($part['string'], $part['position'])) {
                return true;
            }
        }

        return false;
    }

    public function pageStyles(): iterable
    {
        foreach ($this->parts as $part) {
            if ($part instanceof CounterReference && $part->name === 'page') {
                yield $part->style;
            }
        }
    }

    public function text(array $counters, ?RunningStrings $strings = null, int $limit = PHP_INT_MAX): ?string
    {
        $text = '';
        $space = false;
        foreach ($this->fragments($counters, $strings, false) as $fragment) {
            if ($fragment === '') {
                continue;
            }
            $part = self::split($fragment, $limit - strlen($text));
            if ($part === null) {
                return null;
            }
            [$leading, $value, $trailing] = $part;
            $join = $space || $leading;
            $space = $trailing;
            if ($value !== '') {
                if ($join && $text !== '') {
                    if (strlen($value) === $limit - strlen($text)) {
                        return null;
                    }
                    $text .= ' ';
                }
                $text .= $value;
            }
        }

        return $text;
    }

    public static function split(string $fragment, int $limit): ?array
    {
        $start = strspn($fragment, ' ');
        $end = strlen($fragment);
        while ($end > $start && $fragment[$end - 1] === ' ') {
            --$end;
        }
        if (intdiv($end - $start + 1, strlen("\u{00a0}")) > $limit) {
            return null;
        }
        $text = str_replace("\u{00a0}", ' ', substr($fragment, $start, $end - $start));

        return strlen($text) > $limit ? null : [$start > 0, $text, str_ends_with($fragment, ' ')];
    }

    public function fragments(array $counters, ?RunningStrings $strings, bool $deferred): iterable
    {
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                yield $part;
            } elseif (is_array($part)) {
                if ($strings !== null) {
                    yield from $strings->fragments($part['string'], $part['position']);
                } elseif ($deferred && $part['position'] !== 'first-except') {
                    yield $part;
                }
            } elseif ($deferred && !isset($counters[$part->name])) {
                yield $part;
            } else {
                yield $part->format($counters);
            }
        }
    }

    public static function normalize(string $text): string
    {
        return str_replace("\u{00a0}", ' ', trim(self::collapseWhitespace($text)));
    }

    public static function collapseWhitespace(string $text): string
    {
        return preg_replace('/[ \t\n\r\f]+/', ' ', str_replace(["\u{00ad}", "\u{200b}"], '', $text));
    }
}
