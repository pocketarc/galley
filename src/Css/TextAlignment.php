<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final readonly class TextAlignment
{
    public function __construct(
        public ComputedFont $font,
        private TextAlign $all = TextAlign::Left,
        private TextAlign $last = TextAlign::Auto,
        private string $method = 'auto',
        public ?TextIndent $indent = null,
        public int|LengthSum $wordSpacing = 0,
        public int|LengthSum $letterSpacing = 0,
        public bool $anywhere = false,
    ) {}

    public function forChild(array $style): self
    {
        $all = $style['text-align-all'] ?? $this->all;
        $last = $style['text-align-last'] ?? $this->last;
        $method = $style['text-justify'] ?? $this->method;
        $font = $style['font'] ?? $this->font;
        $indent = $style['text-indent'] ?? $this->indent;
        $word = $style['word-spacing'] ?? $this->wordSpacing;
        $letter = $style['letter-spacing'] ?? $this->letterSpacing;
        $anywhere = $style['line-break'] ?? $this->anywhere;

        return $all === $this->all && $last === $this->last && $method === $this->method && $indent === $this->indent
            && $word === $this->wordSpacing && $letter === $this->letterSpacing
            && $anywhere === $this->anywhere && $font === $this->font
            ? $this : new self($font, $all, $last, $method, $indent, $word, $letter, $anywhere);
    }

    public function wordSpacingAt(int $sizePx): int
    {
        return is_int($this->wordSpacing) ? $this->wordSpacing : $this->wordSpacing->resolvePercentage($sizePx);
    }

    public function letterSpacingAt(int $sizePx): int
    {
        return is_int($this->letterSpacing) ? $this->letterSpacing : $this->letterSpacing->resolvePercentage($sizePx);
    }

    public function offsets(string $line, int|float $free, bool $wraps): array
    {
        $last = $this->all->lastLine($this->last);
        $align = $wraps ? $this->all : $last;
        if ($align !== TextAlign::Justify) {
            return [$align->offset($free), 0, 0];
        }

        return $this->justifiedOffsets(strlen($line), substr_count($line, ' '), $free, $last);
    }

    public function labelShift(int $length, int $spaces, int|float $free): int|float
    {
        $last = $this->all->lastLine($this->last);

        return $last === TextAlign::Justify ? $this->justifiedOffsets($length, $spaces, $free, $last)[0] : $last->offset($free);
    }

    private function justifiedOffsets(int $length, int $spaces, int|float $free, TextAlign $last): array
    {
        if ($this->method === 'inter-character') {
            $gaps = $length - 1;
            if ($gaps > 0) {
                return [0, 0, $free / $gaps];
            }
        } elseif ($this->method !== 'none') {
            if ($spaces > 0) {
                return [0, $free / $spaces, 0];
            }
        }

        // CSS Text 3 §6.4.3 specifies last-line alignment when a justified
        // line cannot stretch, and 'center' if that alignment is 'justify'.
        $fallback = $last === TextAlign::Justify ? TextAlign::Center : $last;

        return [$fallback->offset($free), 0, 0];
    }
}
