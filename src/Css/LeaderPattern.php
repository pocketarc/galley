<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class LeaderPattern
{
    private function __construct(public string $text) {}

    public static function read(string $value, int &$offset, array $strings): ?self
    {
        if (!preg_match('/leader\(\s*(?:(dotted|solid|space)|\x1f(\d++)\x1f)\s*\)\s*/Ai', $value, $match, 0, $offset)) {
            return null;
        }
        $pattern = match (strtolower($match[1])) {
            'dotted' => '.',
            'solid' => '_',
            'space' => ' ',
            default => $strings[$match[2]] ?? '',
        };
        $pattern = GeneratedText::normalize(str_replace(["\n", "\r", "\f"], '', $pattern), true);
        if ($pattern === '') {
            return null;
        }
        $offset += strlen($match[0]);

        return new self($pattern);
    }
}
