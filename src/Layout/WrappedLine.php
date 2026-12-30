<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

final readonly class WrappedLine
{
    public function __construct(
        public string $text,
        public bool $spaceAfter,
        public int|float $widthPx,
        private array $tabs = [],
        private int $hangingLength = 0,
        private float $finalSpacingPx = 0,
    ) {}

    public function alignedText(): string
    {
        $text = str_replace(InlineText::NO_BREAK_SPACE, ' ', $this->text);
        if ($this->tabs === []) {
            return $this->hangingLength === 0 ? $text : substr($text, 0, -$this->hangingLength);
        }
        $end = strlen($text) - $this->hangingLength;
        $start = 0;
        $aligned = '';
        // Even a zero-width tab needs a space in the PDF for copying. Justification must leave it unchanged.
        foreach ($this->tabs as $at => $tab) {
            if ($at >= $end) {
                break;
            }
            if ($tab->width === 0) {
                $aligned .= substr($text, $start, $at - $start);
                $start = $at + 1;
            }
        }

        return $aligned.substr($text, $start, $end - $start);
    }

    private function contentEnd(int $end): int
    {
        while ($end > 0 && ($this->tabs[$end - 1]->width ?? null) === 0) {
            --$end;
        }

        return $end;
    }

    public function printable(?string $text = null): string
    {
        // PDF readers need ordinary spaces for word spacing and text copying.
        return strtr($text ?? $this->text, "\t".InlineText::NO_BREAK_SPACE, '  ');
    }

    public function spacing(LineBreaker $breaker, float $extraWord, float $extraLetter): ?LineSpacing
    {
        if ($this->tabs === [] && $breaker->wordSpacingPx === 0 && $breaker->letterSpacingPx === 0
            && $extraWord === 0.0 && $extraLetter === 0.0) {
            return null;
        }
        $length = strlen($this->text);
        $end = $length - $this->hangingLength;
        $alignedEnd = $this->contentEnd($end);
        $contentEnd = $end === $length ? $alignedEnd : $this->contentEnd($length);
        $hasSpaces = $this->tabs !== [] || str_contains($this->text, ' ')
            || str_contains($this->text, InlineText::NO_BREAK_SPACE);
        $word = $hasSpaces ? $breaker->wordSpacingPx : 0;
        $letter = $length > 1 ? $breaker->letterSpacingPx : $this->finalSpacingPx;
        $tabs = $wordChanges = $letterChanges = [];
        // A tab copies as a single space but must retain its measured width under justification.
        foreach ($this->tabs as $at => $tab) {
            $tabs[$at] = $tab->adjustment / 1000 - ($at < $end ? $extraWord : 0);
            if ($tab->width === 0 && $at < $alignedEnd) {
                $tabs[$at] -= $extraLetter;
            }
        }
        if ($end < $length && $extraWord !== 0.0) {
            $wordChanges[$end] = $word;
        }
        // The gap before a hanging run falls outside justification and retains the author's letter spacing.
        if ($alignedEnd < $length && $extraLetter !== 0.0) {
            $letterChanges[$alignedEnd - 1] = $letter;
        }
        if ($contentEnd > 0 && !isset($this->tabs[$contentEnd - 1])) {
            if ($contentEnd < $length && $letter != $this->finalSpacingPx) {
                $letterChanges[$contentEnd - 1] = $this->finalSpacingPx;
                $letterChanges[$contentEnd] = $letter;
            } elseif ($length > 1 && $this->finalSpacingPx !== 0.0) {
                $letterChanges[$contentEnd - 1] = $this->finalSpacingPx;
            }
        }

        return new LineSpacing($word + $extraWord, $letter + $extraLetter, $tabs, $wordChanges, $letterChanges);
    }
}
