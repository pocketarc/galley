<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use InvalidArgumentException;

final readonly class GeneratedText
{
    private const string ATTRIBUTE = <<<'REGEX'
        ~attr\(\s*\|?((?:--|-?[a-z_])[a-z0-9_-]*+)
          (?:\s+(raw-string))?\s*
          (?:,\s*(?:\x1f(\d+)\x1f|(content\(\s*(?:(text|first-letter|before|after)\s*)?\)))\s*)?
        \)\s*~Aix
        REGEX;

    private function __construct(private array $parts, private array $required) {}

    public static function parse(string $value, array $strings, array $styles = [], bool $pseudo = false): ?self
    {
        $offset = 0;
        $text = self::read($value, $strings, $offset, $styles, named: false, pseudo: $pseudo);

        return $offset === strlen($value) ? $text : null;
    }

    public static function assignments(string $value, array $strings, array $styles): ?array
    {
        if (strtolower($value) === 'none') {
            return [];
        }

        $offset = 0;
        $assignments = [];
        do {
            if (!preg_match('/([a-z0-9_-]++)\s*/Ai', $value, $token, 0, $offset)
                || !Declarations::isCustomIdentifier($token[1]) || strtolower($token[1]) === 'none') {
                return null;
            }
            $offset += strlen($token[0]);
            $source = self::read($value, $strings, $offset, $styles, named: true);
            if ($source === null) {
                return null;
            }
            $assignments[] = [$token[1], $source];
            if ($offset === strlen($value)) {
                return $assignments;
            }
            $offset += 1 + strspn($value, " \t\n\r\f", $offset + 1);
        } while ($offset < strlen($value));

        return null;
    }

    private static function read(
        string $value, array $strings, int &$offset, array $styles, bool $named, bool $pseudo = false,
    ): ?self {
        $parts = [];
        $required = [];
        while ($offset < strlen($value) && $value[$offset] !== ',') {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $parts[] = $pseudo ? $strings[$token[1]] : self::normalize($strings[$token[1]], $named);
            } elseif (!$pseudo && (preg_match('/content\(\s*(?:(text|first-letter|before|after)\s*)?\)\s*/Ai', $value, $token, 0, $offset)
                || ($named && preg_match('/contents(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)))) {
                $parts[] = self::source($token[1] ?? '');
            } elseif (preg_match(self::ATTRIBUTE, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
                [, $name, $type, $string, $content, $argument] = $token;
                $name = strtolower($name);
                if (($string !== null && !isset($strings[$string])) || ($pseudo && $content !== null)) {
                    return null;
                }
                $fallback = match (true) {
                    $string !== null => $pseudo ? $strings[$string] : self::normalize($strings[$string], $named),
                    $content !== null => self::source($argument ?? ''),
                    default => '',
                };
                if ($type !== null && $string === null && $content === null) {
                    $required[$name] = true;
                }
                $parts[] = [$name, $fallback];
            } elseif (!$pseudo && ($counter = CounterReference::read($value, $offset, $strings, $styles)) !== null) {
                $parts[] = $counter;
                continue;
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        if ($parts === []) {
            return null;
        }
        if ($pseudo && !array_any($parts, static fn ($part) => is_array($part))) {
            $parts = [implode('', $parts)];
        }

        return new self($parts, array_keys($required));
    }

    private static function source(string $argument): TextSource
    {
        return $argument === '' ? TextSource::Text : TextSource::from(strtolower($argument));
    }

    public function expand(Element $element): ?string
    {
        if (!$this->hasRequiredAttributes($element)) {
            return null;
        }

        $text = '';
        $attributes = [];
        foreach ($this->parts as $part) {
            if (is_array($part)) {
                [$name, $fallback] = $part;
                $attributes[$name] ??= $element->getAttribute($name);
                $part = $attributes[$name] ?? $fallback;
            }
            if (strlen($part) > 65535 - strlen($text)) {
                throw new InvalidArgumentException('Generated text cannot exceed 65,535 bytes per pseudo-element.');
            }
            if ($text === '') {
                $text = $part;
            } else {
                $text .= $part;
            }
        }

        return $text;
    }

    public static function resolveAssignments(
        array $assignments, Element $element, array $names, array $pseudo = [],
    ): ?array {
        // A missing required attribute invalidates the entire list, even if the margin never uses the affected name.
        foreach ($assignments as [, $source]) {
            if (!$source->hasRequiredAttributes($element)) {
                return null;
            }
        }

        $result = [];
        $attributes = [];
        foreach ($assignments as [$name, $source]) {
            if (isset($names[$name])) {
                $result[] = [$name, $source->bind($element, $attributes, true, $pseudo)];
            }
        }

        return $result;
    }

    private function hasRequiredAttributes(Element $element): bool
    {
        foreach ($this->required as $name) {
            if (!$element->hasAttribute($name)) {
                return false;
            }
        }

        return true;
    }

    public function resolve(Element $element, array $pseudo = []): array
    {
        $attributes = [];

        return $this->hasRequiredAttributes($element) ? $this->bind($element, $attributes, false, $pseudo) : [TextSource::Text];
    }

    private function bind(Element $element, array &$attributes, bool $named, array $pseudo): array
    {
        $parts = $this->parts;
        foreach ($this->parts as $index => $part) {
            if (is_array($part)) {
                [$name, $fallback] = $part;
                if (!array_key_exists($name, $attributes)) {
                    $value = $element->getAttribute($name);
                    $attributes[$name] = $value === null ? null : self::normalize($value, $named);
                }
                $parts[$index] = $part = $attributes[$name] ?? $fallback;
            }
            if ($part === TextSource::Before || $part === TextSource::After) {
                $side = $part->value;
                $parts[$index] = $attributes['::'.$side] ??= isset($pseudo[$side])
                    ? MarginContent::normalize(PseudoElement::content($pseudo[$side])?->expand($element) ?? '') : '';
            }
        }

        return $parts;
    }

    public static function normalize(string $value, bool $named): string
    {
        if (preg_match('/[^\t\r\n\f\x20-\x7e\x{00a0}\x{200b}]/u', $value) !== 0) {
            throw new InvalidArgumentException('In bookmark labels and named strings, use only printable ASCII characters, whitespace, nonbreaking spaces and zero-width spaces.');
        }

        if ($named) {
            return MarginContent::collapseWhitespace($value);
        }

        $value = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $value);

        return str_replace("\u{200b}", '', $value);
    }
}
