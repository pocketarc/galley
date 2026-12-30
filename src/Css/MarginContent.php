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

    private const string COUNTER = <<<'REGEX'
        ~counter(s?)\(\s*([a-z0-9_-]++)\s*
          (?:,\s*\x1f(\d+)\x1f\s*)?
          (?:,\s*(symbols\([^()]*+\)|[a-z0-9_-]++)\s*)?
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
            } elseif (preg_match(self::NAMED_STRING, $value, $token, 0, $offset)
                && Declarations::isCustomIdentifier($token[1]) && strtolower($token[1]) !== 'none') {
                if ($literal !== '') {
                    $parts[] = self::collapseWhitespace($literal);
                    $literal = '';
                }
                $names[$token[1]] = true;
                $parts[] = ['string' => $token[1], 'position' => strtolower($token[2] ?? 'first')];
            } elseif (preg_match(self::COUNTER, $value, $token, 0, $offset)) {
                if ($literal !== '') {
                    $parts[] = self::collapseWhitespace($literal);
                    $literal = '';
                }
                // counters() requires a separator even though Galley has only one value per counter name on each sheet.
                $plural = $token[1] !== '';
                $separator = $token[3] ?? '';
                if (!Declarations::isCounterName($token[2]) || $plural !== ($separator !== '')
                    || ($plural && !isset($strings[$separator]))) {
                    throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                }
                $name = $token[4] ?? 'decimal';
                $style = CounterStyle::parse($name, $styles) ?? CounterSymbols::parse($name, $strings)
                    ?? throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                $parts[] = [$token[2], $style instanceof CounterSymbols ? $style->withFallbacks($styles) : $style];
            } else {
                throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
            $offset += strlen($token[0]);
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = self::collapseWhitespace($literal);
        }

        return new self($parts, $names);
    }

    public function pageStyles(): iterable
    {
        foreach ($this->parts as $part) {
            if (is_array($part) && ($part[0] ?? null) === 'page') {
                yield $part[1];
            }
        }
    }

    public function text(array $counters, ?RunningStrings $strings = null, int $limit = PHP_INT_MAX): ?string
    {
        $text = '';
        $space = false;
        foreach ($this->fragments($counters, $strings) as $fragment) {
            if ($fragment === '') {
                continue;
            }
            $join = $space || $fragment[0] === ' ';
            $space = str_ends_with($fragment, ' ');
            $fragment = trim($fragment, ' ');
            if ($fragment === '') {
                continue;
            }
            if ($join && $text !== '') {
                $text .= ' ';
            }
            $fragment = str_replace("\u{00a0}", ' ', $fragment);
            if (strlen($fragment) > $limit - strlen($text)) {
                return null;
            }
            $text .= $fragment;
        }

        return $text;
    }

    private function fragments(array $counters, ?RunningStrings $strings): iterable
    {
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                yield $part;
            } elseif (isset($part['string'])) {
                yield from $strings?->fragments($part['string'], $part['position']) ?? [];
            } else {
                [$name, $style] = $part;
                yield self::collapseWhitespace($style->format($counters[$name] ?? 0));
            }
        }
    }

    public static function normalize(string $text): string
    {
        return str_replace("\u{00a0}", ' ', trim(self::collapseWhitespace($text)));
    }

    public static function collapseWhitespace(string $text): string
    {
        return preg_replace('/[ \t\n\r\f]+/', ' ', str_replace("\u{200b}", '', $text));
    }
}
