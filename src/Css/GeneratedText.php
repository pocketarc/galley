<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use InvalidArgumentException;
use PocketArc\Galley\WinAnsi;

final readonly class GeneratedText
{
    private const string ATTRIBUTE = '~(*UTF)attr\(\s*\|?('.Tokenizer::ESCAPABLE_IDENTIFIER.')'
        .'(?:\s+(raw-string))?\s*([,)])\s*~Air';

    public bool $hasCounters;
    private bool $hasTargets;

    private function __construct(private array $parts, public ?string $leader = null)
    {
        $this->hasCounters = array_any($parts, static fn ($part) => $part instanceof CounterReference);
        $this->hasTargets = array_any($parts, static fn ($part) => $part instanceof TargetReference
            && $part->needsMeasurement());
    }

    public function targets(Element $element): array
    {
        return $this->hasTargets ? ($this->selectedTargets($element) ?? []) : [];
    }

    private function selectedTargets(Element $element): ?array
    {
        $targets = [];
        // Skip references in unused attribute fallbacks to avoid another layout pass.
        for ($index = 0; $index < count($this->parts); ++$index) {
            $part = $this->parts[$index];
            if ($part instanceof TargetReference && $part->needsMeasurement()) {
                $targets[] = $part;
            } elseif (is_array($part)) {
                if ($element->hasAttribute($part[0])) {
                    if (is_int($part[1])) {
                        $index = $part[1];
                    }
                } elseif ($part[1] === false) {
                    return null;
                }
            }
        }

        return $targets;
    }

    public static function quotation(QuoteMark $mark): self
    {
        return new self([$mark]);
    }

    public static function parse(string $value, array $strings, array $styles = [], bool $pseudo = false): ?self
    {
        $offset = 0;
        $leader = null;
        if ($pseudo && preg_match('/\Aleader\(\s*(?:(dotted|solid|space)|\x1f(\d++)\x1f)\s*\)\s*/i', $value, $match)) {
            $leader = match (strtolower($match[1])) {
                'dotted' => '.',
                'solid' => '_',
                'space' => ' ',
                default => $strings[$match[2]] ?? '',
            };
            $leader = self::normalize(str_replace(["\n", "\r", "\f"], '', $leader), true);
            if ($leader === '') {
                return null;
            }
            self::checkLength(strlen($leader));
            $offset = strlen($match[0]);
        }
        $text = self::read($value, $strings, $offset, $styles, false, $pseudo, $leader);

        return $offset === strlen($value) ? $text : null;
    }

    public function validateLeader(string $side): void
    {
        if ($side !== 'after' && $this->leader !== null) {
            throw new InvalidArgumentException('The content value for an inline ::after must start with leader() and be followed by a label.');
        }
    }

    public static function assignments(string $value, array $strings, array $styles): ?array
    {
        $offset = 0;
        $assignments = [];
        do {
            if (!preg_match(Tokenizer::ESCAPABLE_IDENTIFIER_TOKEN, $value, $token, 0, $offset)) {
                return null;
            }
            $name = Tokenizer::identifierValue($token[1], $strings);
            if ($value === $token[1] && in_array(strtolower($name), ['none', 'initial', 'unset'], true)) {
                return [];
            }
            if (Declarations::isReservedName($name)) {
                return null;
            }
            $offset += strlen($token[0]);
            $source = self::read($value, $strings, $offset, $styles, true);
            if ($source === null) {
                return null;
            }
            $assignments[] = [$name, $source];
            if ($offset === strlen($value)) {
                return $assignments;
            }
            $offset += 1 + strspn($value, " \t\n\r\f\v", $offset + 1);
        } while ($offset < strlen($value));

        return null;
    }

    private static function read(
        string $value, array $strings, int &$offset, array $styles, bool $named, bool $pseudo = false,
        ?string $leader = null,
    ): ?self {
        $parts = [];
        // Counter capture depends on a flat fallback list and the last fallback index to skip unused values in nested attributes.
        $fallbacks = [];
        while ($offset < strlen($value) && $value[$offset] !== ',') {
            if ($value[$offset] === ')') {
                $start = array_pop($fallbacks);
                $end = count($parts) - 1;
                if ($start === null || $start === $end) {
                    return null;
                }
                $parts[$start][1] = $end;
                $offset += 1 + strspn($value, " \t\r\n\f\v", $offset + 1);
                continue;
            }
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset) && isset($strings[$token[1]])) {
                $text = $strings[$token[1]];
                $parts[] = $pseudo ? $text : ($named ? self::normalize($text, true) : self::bookmarkText($text));
            } elseif ($pseudo && ($mark = QuoteMark::read($value, $offset)) !== null) {
                $parts[] = $mark;
                continue;
            } elseif (!$pseudo && (preg_match('/content\(\s*(?:(text|first-letter|before|after)\s*)?\)\s*/Ai', $value, $token, 0, $offset)
                || ($named && preg_match('/contents(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)))) {
                $parts[] = self::source($token[1] ?? '');
            } elseif (preg_match(self::ATTRIBUTE, $value, $token, 0, $offset)) {
                if ($token[3] === ',') {
                    $fallbacks[] = count($parts);
                }
                $name = Tokenizer::identifierValue($token[1], $strings);
                $parts[] = [strtolower($name), $token[2] === '' ? '' : false];
            } elseif (($target = TargetReference::read($value, $offset, $strings, $styles)) !== null) {
                $parts[] = $target;
                continue;
            } elseif (($counter = CounterReference::read($value, $offset, $strings, $styles)) !== null) {
                if ($pseudo && $counter->name === 'page') {
                    throw new InvalidArgumentException('Without a target, use counter(page) only in page margins, running titles or bookmarks.');
                }
                $parts[] = $counter;
                continue;
            } else {
                return null;
            }
            $offset += strlen($token[0]);
        }

        return $parts === [] || $fallbacks !== [] ? null : new self($parts, $leader);
    }

    private static function source(string $argument): TextSource
    {
        return $argument === '' ? TextSource::Text : TextSource::from(strtolower($argument));
    }

    public function capture(ElementCounters $counters, ?Element $element = null): self
    {
        if (!$this->hasCounters) {
            return $this;
        }

        $parts = $this->parts;
        for ($index = 0; $index < count($parts); ++$index) {
            $part = $parts[$index];
            if ($part instanceof CounterReference) {
                $parts[$index] = $counters->capture($part);
            } elseif (is_array($part) && is_int($part[1]) && $element?->hasAttribute($part[0])) {
                $index = $part[1];
            }
        }

        return new self($parts, $this->leader);
    }

    public static function checkLength(int $bytes): void
    {
        if ($bytes > 65535) {
            throw new InvalidArgumentException('Generated text cannot exceed 65,535 bytes per pseudo-element.');
        }
    }

    public function generatesBox(Element $element): bool
    {
        return $this->selectedTargets($element) !== null;
    }

    public function pseudoParts(Element $element, Stylesheet $styles, bool $hidden = false): ?array
    {
        if ($hidden) {
            return $this->generatesBox($element) ? [] : null;
        }
        $attributes = [];

        $parts = $this->bind($element, $styles, $attributes, false, [], raw: true);
        // A missing required attribute can suppress the entire box.
        if ($parts !== null && $this->hasCounters) {
            foreach ($parts as $index => $part) {
                if ($part instanceof CounterReference && $part->name === 'pages') {
                    $parts[$index] = new CounterValue($part, [$styles->generatedPageTotal()]);
                }
            }
        }

        return $parts;
    }

    public static function expand(
        array $parts, ElementCounters $counters, int $depth, array $quotes, int &$quoteDepth,
        bool &$unprintablePage,
    ): string|array {
        $text = '';
        $deferred = [];
        $length = 0;
        // Capture counters and quotation marks in document order, even when a label refers to a later element.
        foreach ($parts as $part) {
            if ($part instanceof TargetLabel) {
                if ($text !== '') {
                    $deferred[] = $text;
                    $text = '';
                }
                $deferred[] = $part;
                continue;
            }
            $fragments = match (true) {
                $part instanceof CounterReference => $counters->read($part, $depth)->fragments(),
                $part instanceof CounterValue => $part->printedFragments($unprintablePage),
                $part instanceof QuoteMark => [$part->insert($quotes, $quoteDepth)],
                default => [$part],
            };
            foreach ($fragments as $fragment) {
                $length += strlen($fragment);
                self::checkLength($length);
                $text .= $fragment;
            }
        }

        if ($deferred === []) {
            return $text;
        }
        $deferred[] = $text;

        return $deferred;
    }

    public static function resolveAssignments(array $assignments, Element $element, Stylesheet $styles, array $generated = []): array
    {
        $result = [];
        $attributes = [];
        foreach ($assignments as [$name, $source]) {
            $parts = $source->bind($element, $styles, $attributes, true, $generated);
            if ($parts === null) {
                return [];
            }
            $result[] = [$name, $parts];
        }

        return $result;
    }

    public function resolve(Element $element, Stylesheet $styles, array $generated = []): ?array
    {
        $attributes = [];

        return $this->bind($element, $styles, $attributes, false, $generated);
    }

    private function bind(
        Element $element, Stylesheet $styles, array &$attributes, bool $collapse, array $generated, bool $raw = false,
    ): ?array {
        $parts = [];
        for ($index = 0; $index < count($this->parts); ++$index) {
            $part = $this->parts[$index];
            if (is_array($part)) {
                [$name, $fallback] = $part;
                if (!array_key_exists($name, $attributes)) {
                    $value = $element->getAttribute($name);
                    $attributes[$name] = $value === null || $raw ? $value
                        : ($collapse ? self::normalize($value, true) : self::bookmarkText($value));
                }
                // A present empty attribute remains selected. Do not expand quotes or inspect later attributes.
                if (is_int($fallback)) {
                    if ($attributes[$name] === null) {
                        continue;
                    }
                    $index = $fallback;
                }
                $part = $attributes[$name] ?? $fallback;
                // If attr() has an explicit type and no fallback, a missing attribute invalidates the entire declaration at computed-value time.
                if ($part === false) {
                    return null;
                }
            }
            if ($part instanceof TargetReference) {
                $part = $part->resolve($element, $styles, $raw);
            } elseif ($part === TextSource::Before || $part === TextSource::After) {
                $part = $generated[$part->value] ?? '';
            }
            $parts[] = $part;
        }

        return $parts;
    }

    public static function bookmarkText(string $value): string
    {
        $value = WinAnsi::compose($value);
        $value = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $value);

        return str_replace(["\u{00ad}", "\u{200b}"], '', $value);
    }

    public static function normalize(string $value, bool $collapse): string
    {
        $value = self::bookmarkText($value);
        if (preg_match(WinAnsi::NONPRINTING, $value) !== 0) {
            throw new InvalidArgumentException('Use only supported characters in named strings and overflow markers.');
        }

        return $collapse ? preg_replace('/ +/', ' ', $value) : $value;
    }
}
