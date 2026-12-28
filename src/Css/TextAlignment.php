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
        public ?TextSpacing $wordSpacing = null,
        public ?TextSpacing $letterSpacing = null,
        public bool $anywhere = false,
        public ?ComputedFont $indentFont = null,
        public string $wrapStyle = 'auto',
        public int $widows = 1,
        public int $orphans = 1,
    ) {}

    public function forChild(array $style): self
    {
        $all = $style['text-align-all'] ?? $this->all;
        $last = $style['text-align-last'] ?? $this->last;
        $method = $style['text-justify'] ?? $this->method;
        $font = $style['font'] ?? $this->font;
        // A child inherits its parent's computed length regardless of font. Percentages resolve against the child's width.
        $indent = $style['text-indent'] ?? $this->indent;
        $indentFont = isset($style['text-indent']) ? $font : $this->indentFont;
        $word = isset($style['word-spacing']) ? $style['word-spacing']->declaredOn($font) : $this->wordSpacing;
        $letter = isset($style['letter-spacing']) ? $style['letter-spacing']->declaredOn($font) : $this->letterSpacing;
        $anywhere = $style['line-break'] ?? $this->anywhere;
        $wrapStyle = $style['text-wrap-style'] ?? $this->wrapStyle;
        $widows = $style['widows'] ?? $this->widows;
        $orphans = $style['orphans'] ?? $this->orphans;

        return $all === $this->all && $last === $this->last && $method === $this->method && $indent === $this->indent
            && $word === $this->wordSpacing && $letter === $this->letterSpacing && $anywhere === $this->anywhere
            && $font === $this->font && $indentFont === $this->indentFont && $wrapStyle === $this->wrapStyle
            && $widows === $this->widows && $orphans === $this->orphans
            ? $this : new self($font, $all, $last, $method, $indent, $word, $letter, $anywhere, $indentFont, $wrapStyle,
                $widows, $orphans);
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
