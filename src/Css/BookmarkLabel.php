<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use InvalidArgumentException;

final readonly class BookmarkLabel
{
    private const string ATTRIBUTE = <<<'REGEX'
        ~attr\(\s*\|?((?:--|-?[a-z_])[a-z0-9_-]*+)
          (?:\s+(raw-string))?\s*
          (?:,\s*(?:\x1f(\d+)\x1f|(content\(\s*(?:text\s*)?\)))\s*)?
        \)\s*~Ax
        REGEX;

    private function __construct(private array $parts) {}

    public static function parse(string $value, array $strings): ?self
    {
        $offset = 0;
        $parts = [];
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $parts[] = self::normalize($strings[$token[1]]);
            } elseif (preg_match('/content\(\s*(?:text\s*)?\)\s*/A', $value, $token, 0, $offset)) {
                // Galley can resolve content() only after it has collected the element's text across all pages.
                $parts[] = null;
            } elseif (preg_match(self::ATTRIBUTE, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
                if ($token[3] !== null && !isset($strings[$token[3]])) {
                    return null;
                }
                $fallback = match (true) {
                    $token[3] !== null => self::normalize($strings[$token[3]]),
                    $token[4] !== null => null,
                    $token[2] !== null => false,
                    default => '',
                };
                $parts[] = [$token[1], $fallback];
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        return $parts === [] ? null : new self($parts);
    }

    public function resolve(Element $element): array
    {
        $attributes = [];
        $parts = [];
        foreach ($this->parts as $part) {
            if (is_array($part)) {
                [$name, $fallback] = $part;
                if (!array_key_exists($name, $attributes)) {
                    $value = $element->getAttribute($name);
                    $attributes[$name] = $value === null ? null : self::normalize($value);
                }
                $part = $attributes[$name] ?? $fallback;
                // If attr() has an explicit type and no fallback, a missing attribute invalidates the entire declaration at computed-value time.
                if ($part === false) {
                    return [null];
                }
            }
            $parts[] = $part;
        }

        return $parts;
    }

    private static function normalize(string $value): string
    {
        $value = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $value);
        $value = str_replace("\u{200b}", '', $value);
        if (preg_match('/[^\x20-\x7e]/', $value)) {
            throw new InvalidArgumentException('Use only printable ASCII characters, whitespace, nonbreaking spaces and zero-width spaces in bookmark labels.');
        }

        return $value;
    }
}
