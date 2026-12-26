<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterReference
{
    private const string COUNTER = <<<'REGEX'
        ~counter(s?)\(\s*([a-z0-9_-]++)\s*
          (?:,\s*\x1f(\d+)\x1f\s*)?
          (?:,\s*(symbols\([^()]*+\)|[a-z0-9_-]++)\s*)?
        \)\s*~Aix
        REGEX;

    private function __construct(
        public string $name,
        public CounterStyle|CounterSymbols $style,
        public ?string $separator,
    ) {}

    public static function read(string $value, int &$offset, array $strings, array $styles): ?self
    {
        if (!preg_match(self::COUNTER, $value, $token, 0, $offset)) {
            return null;
        }
        $plural = $token[1] !== '';
        $separator = $token[3] ?? '';
        if (!Declarations::isCounterName($token[2]) || $plural !== ($separator !== '')
            || ($plural && !isset($strings[$separator]))) {
            return null;
        }
        $name = $token[4] ?? 'decimal';
        $named = $styles[CounterStyle::key($name)] ?? null;
        $style = $named?->withFallbacks($styles) ?? CounterStyle::parse($name) ?? CounterSymbols::parse($name, $strings);
        if ($style === null) {
            return null;
        }
        $offset += strlen($token[0]);

        return new self($token[2], $style, $plural ? $strings[$separator] : null);
    }

    public function format(int $page, int $pages, array $counters): string
    {
        return $this->style->format(match ($this->name) {
            'page' => $page,
            'pages' => $pages,
            default => $counters[$this->name] ?? 0,
        });
    }
}
