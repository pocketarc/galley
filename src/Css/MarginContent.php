<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class MarginContent
{
    private function __construct(private array $parts) {}

    public static function parse(string $value, array $strings): ?self
    {
        if (in_array(strtolower($value), ['none', 'normal'], true)) {
            return null;
        }

        $parts = [];
        $literal = '';
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset)) {
                $literal .= str_replace("\u{200b}", '', $strings[$token[1]]);
            } elseif (preg_match('/(?i:counter)\(\s*([a-zA-Z0-9_-]++)\s*(?:,\s*([a-zA-Z-]+)\s*)?\)\s*/A', $value, $token, 0, $offset)) {
                if ($literal !== '') {
                    $parts[] = preg_replace('/[ \t\n\r\f]+/', ' ', $literal);
                    $literal = '';
                }
                if (!Declarations::isCounterName($token[1])) {
                    throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                }
                $style = CounterStyle::parse($token[2] ?? 'decimal')
                    ?? throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                $parts[] = [$token[1], $style];
            } else {
                throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
            $offset += strlen($token[0]);
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = preg_replace('/[ \t\n\r\f]+/', ' ', $literal);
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

        return str_replace("\u{00a0}", ' ', trim($text));
    }
}
