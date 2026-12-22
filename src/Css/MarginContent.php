<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

final readonly class MarginContent
{
    private const int PAGE = 0;
    private const int PAGES = 1;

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
                $literal .= $strings[$token[1]];
            } elseif (preg_match('/(?i:counter)\(\s*(pages?)\s*(?:,\s*(?i:decimal)\s*)?\)\s*/A', $value, $token, 0, $offset)) {
                if ($literal !== '') {
                    $parts[] = preg_replace('/\s+/', ' ', $literal);
                    $literal = '';
                }
                $parts[] = $token[1] === 'page' ? self::PAGE : self::PAGES;
            } else {
                throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
            $offset += strlen($token[0]);
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = preg_replace('/\s+/', ' ', $literal);
        }

        return new self($parts);
    }

    public function text(int $page, int $pages): string
    {
        $text = '';
        foreach ($this->parts as $part) {
            $text .= match ($part) {
                self::PAGE => $page,
                self::PAGES => $pages,
                default => $part,
            };
        }

        return trim($text);
    }
}
