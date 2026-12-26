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

    public bool $hasCounters;

    private function __construct(private array $parts)
    {
        $this->hasCounters = array_any($parts, static fn ($part) => $part instanceof CounterReference);
    }

    public static function quotation(QuoteMark $mark): self
    {
        return new self([$mark]);
    }

    public static function parse(string $value, array $strings, array $styles = [], bool $pseudo = false): ?self
    {
        $offset = 0;
        $text = self::read($value, $strings, $offset, $styles, false, $pseudo);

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
            $source = self::read($value, $strings, $offset, $styles, true);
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
        while ($offset < strlen($value) && $value[$offset] !== ',') {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $parts[] = $pseudo ? $strings[$token[1]] : self::normalize($strings[$token[1]], $named);
            } elseif ($pseudo && preg_match('/((?:no-)?(?:open|close)-quote)(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)) {
                $parts[] = QuoteMark::from(strtolower($token[1]));
            } elseif (!$pseudo && (preg_match('/content\(\s*(?:(text|first-letter|before|after)\s*)?\)\s*/Ai', $value, $token, 0, $offset)
                || ($named && preg_match('/contents(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)))) {
                $parts[] = self::source($token[1] ?? '');
            } elseif (preg_match(self::ATTRIBUTE, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
                if (($token[3] !== null && !isset($strings[$token[3]])) || ($pseudo && $token[4] !== null)) {
                    return null;
                }
                $fallback = match (true) {
                    $token[3] !== null => $pseudo ? $strings[$token[3]] : self::normalize($strings[$token[3]], $named),
                    $token[4] !== null => self::source($token[5] ?? ''),
                    $token[2] !== null => false,
                    default => '',
                };
                $parts[] = [strtolower($token[1]), $fallback];
            } elseif (($counter = CounterReference::read($value, $offset, $strings, $styles)) !== null) {
                if ($pseudo && ($counter->name === 'page' || $counter->name === 'pages')) {
                    throw new InvalidArgumentException('Use the page and pages counters only in page margins, running titles or bookmarks.');
                }
                $parts[] = $counter;
                continue;
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        return $parts === [] ? null : new self($parts);
    }

    private static function source(string $argument): TextSource
    {
        return $argument === '' ? TextSource::Text : TextSource::from(strtolower($argument));
    }

    public function capture(ElementCounters $counters): self
    {
        if (!$this->hasCounters) {
            return $this;
        }

        $parts = $this->parts;
        foreach ($parts as $index => $part) {
            if ($part instanceof CounterReference) {
                $parts[$index] = $counters->capture($part);
            }
        }

        return new self($parts);
    }

    public static function checkLength(int $bytes): void
    {
        if ($bytes > 65535) {
            throw new InvalidArgumentException('Generated text cannot exceed 65,535 bytes per pseudo-element.');
        }
    }

    public function expand(
        Element $element, ElementCounters $counters, array $rules, int $depth, array $quotes, int &$quoteDepth,
    ): ?string {
        $attributes = [];
        $parts = $this->bind($element, $attributes, false, [], raw: true);
        if ($parts === null) {
            return null;
        }

        // If a typed attr() refers to a missing attribute and has no fallback,
        // Galley omits the box and skips its counter changes.
        $counters->apply($rules, $depth);
        if ($counters->counting) {
            return null;
        }
        $text = '';
        foreach ($parts as $part) {
            $fragments = match (true) {
                $part instanceof CounterReference => $counters->read($part, $depth)->fragments(),
                $part instanceof QuoteMark => [$part->insert($quotes, $quoteDepth)],
                default => [$part],
            };
            foreach ($fragments as $fragment) {
                self::checkLength(strlen($text) + strlen($fragment));
                $text .= $fragment;
            }
        }

        return $text;
    }

    public static function resolveAssignments(array $assignments, Element $element, array $generated = []): array
    {
        $result = [];
        $attributes = [];
        foreach ($assignments as [$name, $source]) {
            $parts = $source->bind($element, $attributes, true, $generated);
            if ($parts === null) {
                return [];
            }
            $result[] = [$name, $parts];
        }

        return $result;
    }

    public function resolve(Element $element, array $generated = []): ?array
    {
        $attributes = [];

        return $this->bind($element, $attributes, false, $generated);
    }

    private function bind(
        Element $element, array &$attributes, bool $collapse, array $generated, bool $raw = false,
    ): ?array {
        $parts = [];
        foreach ($this->parts as $part) {
            if (is_array($part)) {
                [$name, $fallback] = $part;
                if (!array_key_exists($name, $attributes)) {
                    $value = $element->getAttribute($name);
                    $attributes[$name] = $value === null || $raw ? $value : self::normalize($value, $collapse);
                }
                $part = $attributes[$name] ?? $fallback;
                // If attr() has an explicit type and no fallback, a missing attribute invalidates the entire declaration at computed-value time.
                if ($part === false) {
                    return null;
                }
            }
            if ($part === TextSource::Before || $part === TextSource::After) {
                $part = $generated[$part->value] ?? '';
            }
            $parts[] = $part;
        }

        return $parts;
    }

    public static function normalize(string $value, bool $collapse): string
    {
        $value = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $value);
        $value = str_replace("\u{200b}", '', $value);
        if (preg_match('/[^\x20-\x7e]/', $value)) {
            throw new InvalidArgumentException('In bookmark labels and named strings, use only printable ASCII characters, whitespace, nonbreaking spaces and zero-width spaces.');
        }

        return $collapse ? preg_replace('/ +/', ' ', $value) : $value;
    }
}
