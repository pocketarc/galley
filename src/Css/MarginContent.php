<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class MarginContent
{
    private const string COUNTER = <<<'REGEX'
        ~counter(s?)\(\s*([a-z0-9_-]++)\s*
          (?:,\s*\x1f(\d+)\x1f\s*)?
          (?:,\s*(symbols\([^()]*+\)|[a-z0-9_-]++)\s*)?
        \)\s*~Aix
        REGEX;

    private function __construct(private array $parts) {}

    public static function parse(string $value, array $strings, array $styles = []): ?self
    {
        if (in_array(strtolower($value), ['none', 'normal'], true)) {
            return null;
        }

        $parts = [];
        $literal = '';
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset)) {
                $literal .= $strings[$token[1]];
            } elseif (preg_match(self::COUNTER, $value, $token, 0, $offset)) {
                if ($literal !== '') {
                    $parts[] = $literal;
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
                $named = $styles[CounterStyle::key($name)] ?? null;
                $style = $named?->withFallbacks($styles) ?? CounterStyle::parse($name)
                    ?? CounterSymbols::parse($name, $strings)
                    ?? throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                $parts[] = [$token[2], $style];
            } else {
                throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
            $offset += strlen($token[0]);
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = $literal;
        }

        return new self($parts);
    }

    public function pageStyles(): iterable
    {
        foreach ($this->parts as $part) {
            if (is_array($part) && $part[0] === 'page') {
                yield $part[1];
            }
        }
    }

    public function text(int $page, int $pages, array $counters = []): string
    {
        $text = '';
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                $text .= $part;
            } else {
                [$name, $style] = $part;
                $text .= $style->format(match ($name) {
                    'page' => $page,
                    'pages' => $pages,
                    default => $counters[$name] ?? 0,
                });
            }
        }

        return self::normalize($text);
    }

    public static function normalize(string $text): string
    {
        $text = preg_replace('/[ \t\n\r\f]+/', ' ', str_replace("\u{200b}", '', $text));

        return str_replace("\u{00a0}", ' ', trim($text));
    }
}
