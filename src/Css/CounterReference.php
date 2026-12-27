<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class CounterReference
{
    private const string ARGUMENTS = <<<'REGEX'
        ~\s*([a-z0-9_-]++)\s*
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
        if (!preg_match('/counter(s?)\(/Ai', $value, $token, 0, $offset)) {
            return null;
        }
        $start = $offset + strlen($token[0]);
        $reference = self::arguments($value, $start, $strings, $styles, $token[1] !== '');
        if ($reference !== null) {
            $offset = $start;
        }

        return $reference;
    }

    public static function arguments(string $value, int &$offset, array $strings, array $styles, bool $plural): ?self
    {
        if (!preg_match(self::ARGUMENTS, $value, $token, 0, $offset)) {
            return null;
        }
        $separator = $token[2] ?? '';
        if (!Declarations::isCounterName($token[1]) || $plural !== ($separator !== '')
            || ($plural && !isset($strings[$separator]))) {
            return null;
        }
        $style = CounterStyle::resolve($token[3] ?? 'decimal', $styles, $strings);
        if ($style === null) {
            return null;
        }
        $offset += strlen($token[0]);

        return new self($token[1], $style, $plural ? $strings[$separator] : null);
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
