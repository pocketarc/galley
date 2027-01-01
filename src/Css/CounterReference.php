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
        $style = CounterStyle::resolve($token[4] ?? 'decimal', $styles, $strings);
        if ($style === null) {
            return null;
        }
        $offset += strlen($token[0]);

        return new self($token[2], $style, $plural ? $strings[$separator] : null);
    }

    public function fragments(array $values): iterable
    {
        if ($this->separator === null) {
            yield $this->style->format($values[array_key_last($values)]);
            return;
        }

        $first = true;
        foreach ($values as $value) {
            if (!$first) {
                yield $this->separator;
            }
            yield $this->style->format($value);
            $first = false;
        }
    }

    public function raw(array $counters): string
    {
        return $this->style->format($counters[$this->name] ?? 0);
    }

    public function format(array $counters): string
    {
        return MarginContent::collapseWhitespace($this->raw($counters));
    }

    public function minimumPageCountText(int $completedPages): string
    {
        $minimum = max(1, $completedPages);

        return match ($this->style) {
            CounterStyle::Decimal, CounterStyle::LeadingZero => $this->style->format($minimum),
            CounterStyle::UpperAlpha => str_repeat('I', strlen($this->style->format($minimum))),
            CounterStyle::LowerAlpha => str_repeat('i', strlen($this->style->format($minimum))),
            CounterStyle::UpperRoman => 'I',
            CounterStyle::LowerRoman => 'i',
            default => '',
        };
    }
}
