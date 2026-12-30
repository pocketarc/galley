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

    private function __construct(private array $parts, private array $required) {}

    public static function parse(string $value, array $strings): ?self
    {
        $offset = 0;
        $required = [];
        $parts = [];
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $parts[] = self::normalize($strings[$token[1]]);
            } elseif (preg_match('/content\(\s*(?:text\s*)?\)\s*/A', $value, $token, 0, $offset)) {
                // Galley can resolve content() only after it has collected the element's text across all pages.
                $parts[] = null;
            } elseif (preg_match(self::ATTRIBUTE, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
                [, $name, $type, $string, $content] = $token;
                if ($string !== null && !isset($strings[$string])) {
                    return null;
                }
                $fallback = match (true) {
                    $string !== null => self::normalize($strings[$string]),
                    $content !== null => null,
                    default => '',
                };
                if ($type !== null && $string === null && $content === null) {
                    $required[$name] = true;
                }
                $parts[] = [$name, $fallback];
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        return $parts === [] ? null : new self($parts, array_keys($required));
    }

    public function resolve(Element $element): array
    {
        foreach ($this->required as $name) {
            if (!$element->hasAttribute($name)) {
                return [null];
            }
        }

        $attributes = [];
        $parts = $this->parts;
        foreach ($this->parts as $index => $part) {
            if (!is_array($part)) {
                continue;
            }
            [$name, $fallback] = $part;
            if (!array_key_exists($name, $attributes)) {
                $value = $element->getAttribute($name);
                $attributes[$name] = $value === null ? null : self::normalize($value);
            }
            $parts[$index] = $attributes[$name] ?? $fallback;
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
