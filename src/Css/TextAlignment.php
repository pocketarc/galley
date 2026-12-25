<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use PocketArc\Galley\Font;

final readonly class TextAlignment
{
    public function __construct(
        private TextAlign $all = TextAlign::Left,
        private TextAlign $last = TextAlign::Auto,
        private string $method = 'auto',
        public ?TextIndent $indent = null,
        public array $wordSpacing = [],
        public array $letterSpacing = [],
        public bool $anywhere = false,
        public Font $font = Font::Courier,
        public ?Font $indentFont = null,
        public string $weight = '400',
    ) {}

    public function forChild(array $style): self
    {
        $all = $style['text-align-all'] ?? $this->all;
        $last = $style['text-align-last'] ?? $this->last;
        $method = $style['text-justify'] ?? $this->method;
        $font = $style['font-family'] ?? $this->font;
        $weight = $style['font-weight'] ?? $this->weight;
        // A child inherits its parent's computed length regardless of font. Percentages resolve against the child's width.
        $indent = $style['text-indent'] ?? $this->indent;
        $indentFont = isset($style['text-indent']) ? $font : $this->indentFont;
        $word = self::spacing($style['word-spacing'] ?? null, $this->wordSpacing, $font);
        $letter = self::spacing($style['letter-spacing'] ?? null, $this->letterSpacing, $font);
        $anywhere = $style['line-break'] ?? $this->anywhere;

        return $all === $this->all && $last === $this->last && $method === $this->method && $indent === $this->indent
            && $word === $this->wordSpacing && $letter === $this->letterSpacing && $anywhere === $this->anywhere
            && $font === $this->font && $indentFont === $this->indentFont && $weight === $this->weight
            ? $this : new self($all, $last, $method, $indent, $word, $letter, $anywhere, $font, $indentFont, $weight);
    }

    private static function spacing(?array $value, array $inherited, Font $font): array
    {
        if ($value === null) {
            return $inherited;
        }

        return $value === [] ? [] : [$value[0], $value[1], $font];
    }

    public function offsets(string $line, int|float $free, bool $wraps): array
    {
        $last = $this->all->lastLine($this->last);
        $align = $wraps ? $this->all : $last;
        if ($align !== TextAlign::Justify) {
            return [$align->offset($free), 0, 0];
        }

        if ($this->method === 'inter-character') {
            $gaps = strlen($line) - 1;
            if ($gaps > 0) {
                return [0, 0, $free / $gaps];
            }
        } elseif ($this->method !== 'none') {
            $spaces = substr_count($line, ' ');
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
