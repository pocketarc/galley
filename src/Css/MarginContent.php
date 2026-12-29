<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Layout\RunningStrings;
use PocketArc\Galley\WinAnsi;

final readonly class MarginContent
{
    private const string NAMED_STRING = '~(*UTF)string\(\s*('.Tokenizer::ESCAPABLE_IDENTIFIER.')\s*'
        .'(?:,\s*(first-except|first|last|start)\s*)?\)\s*~Air';

    private function __construct(
        private array $parts,
        private array $quotes = QuoteMark::DEFAULT_PAIRS,
        private array $targets = [],
    ) {}

    public function measurements(): array
    {
        return array_filter($this->targets, static fn (TargetReference $target) => $target->needsMeasurement());
    }

    public function resolve(Stylesheet $styles, array $pairs): self
    {
        if ($this->targets === []) {
            return $pairs === $this->quotes ? $this : new self($this->parts, $pairs);
        }

        $parts = $this->parts;
        foreach ($this->targets as $index => $target) {
            $parts[$index] = ['target' => $target->resolve(null, $styles)];
        }

        return new self($parts, $pairs);
    }

    public static function parse(string $value, array $strings, array $styles = []): ?self
    {
        if (in_array(strtolower($value), ['none', 'normal', 'initial', 'unset'], true)) {
            return null;
        }

        $parts = $targets = [];
        $literal = '';
        $offset = 0;
        while ($offset < strlen($value)) {
            if (preg_match('/\x1f(\d+)\x1f\s*/A', $value, $token, 0, $offset)) {
                $literal .= $strings[$token[1]];
                $offset += strlen($token[0]);
                continue;
            }
            if ($literal !== '') {
                $parts[] = $literal;
                $literal = '';
            }
            if (preg_match(self::NAMED_STRING, $value, $token, 0, $offset)) {
                $name = Tokenizer::identifierValue($token[1], $strings);
                if (Declarations::isReservedName($name)) {
                    throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
                }
                $parts[] = ['string' => $name, 'position' => strtolower($token[2] ?? 'first')];
                $offset += strlen($token[0]);
            } elseif (($target = TargetReference::read($value, $offset, $strings, $styles, marginBox: true)) !== null) {
                $targets[count($parts)] = $target;
                $parts[] = $target;
            } else {
                $parts[] = QuoteMark::read($value, $offset)
                    ?? CounterReference::read($value, $offset, $strings, $styles)
                    ?? throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
            }
        }
        if ($offset === 0) {
            throw new InvalidArgumentException('Galley does not support this content in a page margin box.');
        }
        if ($literal !== '') {
            $parts[] = $literal;
        }

        return new self($parts, targets: $targets);
    }

    public function pageStyles(): iterable
    {
        foreach ($this->parts as $part) {
            if ($part instanceof CounterReference && $part->name === 'page') {
                yield $part->style;
            }
        }
    }

    public function text(
        int $page, int $pages, array $counters = [], ?RunningStrings $strings = null, int $limit = PHP_INT_MAX,
    ): ?string {
        $text = '';
        $length = 0;
        $depth = 0;
        $quoteBytes = 0;
        foreach ($this->parts as $part) {
            if (is_string($part)) {
                $text .= $part;
            } elseif ($part instanceof QuoteMark) {
                $mark = $part->insert($this->quotes, $depth);
                $quoteBytes += strlen($mark);
                if ($quoteBytes > 65535) {
                    throw new InvalidArgumentException('Galley supports up to 65,535 bytes of generated quotation marks per page margin box.');
                }
                $text .= $mark;
            } elseif (is_array($part)) {
                if (isset($part['target'])) {
                    $value = $part['target'];
                    $fragments = $value instanceof CounterValue ? $value->fragments() : [$value];
                } else {
                    $fragments = $strings?->fragments($part['string'], $part['position']) ?? [];
                }
                foreach ($fragments as $fragment) {
                    if (isset($part['target'])) {
                        $fragment = self::collapse($fragment);
                    }
                    if (str_ends_with($text, ' ')) {
                        $fragment = ltrim($fragment);
                    }
                    $length += strlen(WinAnsi::encode(str_replace("\u{00a0}", '', $fragment)));
                    if ($length > $limit) {
                        return null;
                    }
                    $text .= $fragment;
                }
            } else {
                $text .= $part->format($page, $pages, $counters);
            }
        }

        return self::normalize($text);
    }

    public static function collapse(string $text): string
    {
        $text = WinAnsi::compose($text);
        return preg_replace('/[ \t\n\r\f]+/', ' ', str_replace(["\u{00ad}", "\u{200b}"], '', $text));
    }

    public static function normalize(string $text): string
    {
        return str_replace("\u{00a0}", ' ', trim(self::collapse($text)));
    }
}
