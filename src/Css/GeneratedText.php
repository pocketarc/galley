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

    private function __construct(
        private array $parts,
        private array $required,
        public array $counterNames = [],
        private array $counterValues = [],
        public bool $hasQuotes = false,
        private array $quotes = [],
        private int $quoteDepth = 0,
    ) {}

    public static function literal(string ...$parts): self
    {
        return new self($parts, []);
    }

    public static function quotation(QuoteMark $mark): self
    {
        return new self([$mark], [], hasQuotes: true);
    }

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
        $counterNames = [];
        $hasQuotes = false;
        while ($offset < strlen($value) && $value[$offset] !== ',') {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $parts[] = $pseudo ? $strings[$token[1]] : self::normalize($strings[$token[1]], $named);
            } elseif ($pseudo && preg_match('/((?:no-)?(?:open|close)-quote)(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)) {
                $hasQuotes = true;
                $parts[] = QuoteMark::from(strtolower($token[1]));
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
            } elseif (($counter = CounterReference::read($value, $offset, $strings, $styles)) !== null) {
                if ($pseudo) {
                    Declarations::validateElementCounter($counter->name);
                }
                $counterNames[$counter->name] = $counter->separator !== null || ($counterNames[$counter->name] ?? false);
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
        if ($pseudo && array_all($parts, static fn ($part) => is_string($part))) {
            $parts = [implode('', $parts)];
        }

        return new self($parts, array_keys($required), $counterNames, hasQuotes: $hasQuotes);
    }

    private static function source(string $argument): TextSource
    {
        return $argument === '' ? TextSource::Text : TextSource::from(strtolower($argument));
    }

    public function withCounters(array $values): self
    {
        return new self($this->parts, $this->required, $this->counterNames, $values,
            $this->hasQuotes, $this->quotes, $this->quoteDepth);
    }

    public function withQuotes(array $pairs, int &$depth): self
    {
        // Each pseudo-element must start both layout passes at the same quotation depth.
        $start = $depth;
        foreach ($this->parts as $part) {
            if ($part instanceof QuoteMark) {
                $part->advance($depth);
            }
        }

        return new self($this->parts, $this->required, $this->counterNames, $this->counterValues, true, $pairs, $start);
    }

    private function fragments(Element $element): iterable
    {
        $attributes = [];
        $depth = $this->quoteDepth;
        foreach ($this->parts as $part) {
            if ($part instanceof CounterReference) {
                yield from $part->fragments($this->counterValues[$part->name]);
            } elseif ($part instanceof QuoteMark) {
                yield $part->insert($this->quotes, $depth);
            } elseif (is_array($part)) {
                [$name, $fallback] = $part;
                $attributes[$name] ??= $element->getAttribute($name);
                yield $attributes[$name] ?? $fallback;
            } else {
                yield $part;
            }
        }
    }

    public function expand(Element $element): string
    {
        $text = '';
        foreach ($this->fragments($element) as $part) {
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
        array $assignments, Element $element, array $names, array $pseudo = [], array $counters = [],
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
                $result[] = [$name, $source->bind($element, $attributes, true, $pseudo, $counters)];
            }
        }

        return $result;
    }

    public function hasRequiredAttributes(Element $element): bool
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

        return $this->hasRequiredAttributes($element)
            ? $this->bind($element, $attributes, false, $pseudo, $this->counterValues) : [TextSource::Text];
    }

    private function bind(Element $element, array &$attributes, bool $named, array $pseudo, array $counters): array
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
            if ($part instanceof CounterReference && isset($counters[$part->name])) {
                $parts[$index] = new CounterValue($part, $counters[$part->name]);
            } elseif ($part === TextSource::Before || $part === TextSource::After) {
                $side = $part->value;
                $parts[$index] = $attributes['::'.$side] ??= isset($pseudo[$side])
                    ? MarginContent::normalize(PseudoElement::content($element, $pseudo[$side])?->expand($element) ?? '') : '';
            }
        }

        return $parts;
    }

    public static function normalize(string $value, bool $named): string
    {
        if (preg_match('/[^\t\r\n\f\x20-\x7e\x{00a0}\x{00ad}\x{200b}]/u', $value) !== 0) {
            throw new InvalidArgumentException('In bookmark labels and named strings, use only printable ASCII characters, whitespace, nonbreaking spaces, zero-width spaces and soft hyphens.');
        }

        if ($named) {
            return MarginContent::collapseWhitespace($value);
        }

        $value = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $value);

        return str_replace(["\u{00ad}", "\u{200b}"], '', $value);
    }
}
