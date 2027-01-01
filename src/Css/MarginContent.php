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
        return self::join($this->fragments($counters, $strings, false), $limit)[0] ?? null;
    }

    public static function minimumCharacters(string $fragment): int
    {
        $start = strspn($fragment, ' ');
        $end = strlen($fragment);
        while ($end > $start && $fragment[$end - 1] === ' ') {
            --$end;
        }

        return intdiv($end - $start + 1, strlen("\u{00a0}"));
    }

    public static function join(iterable $fragments, int $limit, int $pages = 0): ?array
    {
        $text = '';
        $space = false;
        $unknown = false;
        $gaps = [];
        foreach ($fragments as $fragment) {
            if ($fragment === null) {
                $unknown = true;
                continue;
            }
            if ($fragment instanceof CounterReference) {
                $fragment = $fragment->format(['pages' => $pages]);
            }
            if ($fragment === '') {
                continue;
            }
            if ($fragment[0] === ' ') {
                $unknown = false;
            }
            $join = $space || $fragment[0] === ' ';
            $space = str_ends_with($fragment, ' ');
            $minimum = self::minimumCharacters($fragment);
            if ($minimum === 0) {
                continue;
            }
            $join = $join && $text !== '';
            $remaining = $limit - strlen($text) - ($join ? 1 : 0);
            if ($minimum > $remaining) {
                return null;
            }
            $fragment = str_replace("\u{00a0}", ' ', trim($fragment, ' '));
            if (strlen($fragment) > $remaining) {
                return null;
            }
            if ($join) {
                $text .= ' ';
            }
            if ($unknown) {
                $gaps[] = strlen($text);
                $unknown = false;
            }
            $text .= $fragment;
        }

        return [$text, $gaps];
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
                    yield null;
                }
            } elseif ($deferred && $part->name === 'pages') {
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
