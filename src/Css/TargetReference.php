<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;

final readonly class TargetReference
{
    private const string PATTERN = <<<'REGEX'
        ~target-(?<kind>text|counters?)\(\s*
            (?:
                attr\(\s*\|?(?<attribute>(?:--|-?[a-z_])[a-z0-9_-]*+)(?:\s+url)?\s*\)
                | \x1f(?<string>\d++)\x1f
                | url\(\s*(?:\x1f(?<quoted>\d++)\x1f|(?<url>[^"'\s()\\\x00-\x1f\x7f]++))\s*\)
            )
            \s*~Aix
        REGEX;

    private function __construct(
        private ?string $attribute,
        private string $url,
        public ?CounterReference $counter,
        public ?TextSource $source,
    ) {}

    public static function read(string $value, int &$offset, array $strings, array $styles): ?self
    {
        if (!preg_match(self::PATTERN, $value, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
            return null;
        }
        $index = $token['string'] ?? $token['quoted'];
        if ($index !== null && !isset($strings[$index])) {
            return null;
        }
        $end = $offset + strlen($token[0]);
        $kind = strtolower($token['kind']);
        $counter = null;
        $source = null;
        if ($kind === 'text') {
            if (!preg_match('/(?:,\s*(content|before|after|first-letter)\s*)?\)\s*/Ai', $value, $close, 0, $end)) {
                return null;
            }
            $source = TextSource::tryFrom(strtolower($close[1] ?? ''));
            $end += strlen($close[0]);
        } else {
            if (($value[$end] ?? '') !== ',') {
                return null;
            }
            ++$end;
            $counter = CounterReference::arguments($value, $end, $strings, $styles, $kind === 'counters');
            if ($counter === null || $counter->name === 'pages' || ($counter->name === 'page' && $kind === 'counters')) {
                return null;
            }
        }
        $offset = $end;

        return new self($token['attribute'] === null ? null : strtolower($token['attribute']),
            $index === null ? $token['url'] ?? '' : $strings[$index], $counter, $source);
    }

    public function needsMeasurement(): bool
    {
        return $this->counter !== null || $this->source === TextSource::FirstLetter;
    }

    public function resolve(Element $source, Stylesheet $styles, bool $defer = false): string|CounterValue|TargetLabel
    {
        $target = $this->element($source);
        if ($target === null) {
            return '';
        }

        if ($this->source === TextSource::FirstLetter) {
            return $styles->targetInitial($target);
        }
        if ($this->source !== null) {
            $label = new TargetLabel($target, $this->source->value);

            return $defer ? $label : $styles->targetLabel($label);
        }

        return $this->counter === null ? $styles->targetText($target) : $styles->targetCounter($target, $this->counter);
    }

    public function element(Element $source): ?Element
    {
        $url = $this->attribute === null ? $this->url : $source->getAttribute($this->attribute) ?? '';
        $url = str_replace(["\t", "\r", "\n"], '', trim($url, "\x00..\x20"));
        if (!str_starts_with($url, '#') || $url === '#') {
            return null;
        }

        // Match the literal fragment before decoding the ID.
        $id = preg_replace_callback('/[\x00-\x20"\x3c\x3e\x60\x7f-\xff]/',
            static fn (array $match) => rawurlencode($match[0]), substr($url, 1));
        $document = $source->ownerDocument;
        $target = $document->getElementById($id);
        if ($target === null && str_contains($id, '%')) {
            $id = rawurldecode($id);
            $target = $document->getElementById($id);
        }

        return $target !== null && $target->id === $id ? $target : null;
    }
}
