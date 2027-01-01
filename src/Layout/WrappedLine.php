<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Html\TextRun;

final readonly class WrappedLine
{
    public function __construct(
        public string $text,
        public bool $spaceAfter,
        public int|float $widthPx,
        private array $tabs = [],
        private int $hangingLength = 0,
        private float $finalSpacingPx = 0,
        public ?TextRun $hyphen = null,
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

    public function spacing(LineBreaker $breaker, float $extraWord, float $extraLetter, ?LineStyle $styles): ?LineSpacing
    {
        if ($this->text === '' || ($this->tabs === [] && $breaker->wordSpacingPx === 0 && $breaker->letterSpacingPx === 0
            && $extraWord === 0.0 && $extraLetter === 0.0)) {
            return null;
        }
        $length = strlen($this->text);
        $end = $length - $this->hangingLength;
        $alignedEnd = $this->contentEnd($end);
        $contentEnd = $end === $length ? $alignedEnd : $this->contentEnd($length);
        $hasSpaces = $this->tabs !== [] || str_contains($this->text, ' ')
            || str_contains($this->text, InlineText::NO_BREAK_SPACE);
        $size = $styles->font->sizePx ?? $breaker->base->sizePx;
        $sizes = $styles->sizeChanges ?? [];
        if ($sizes === [] && $this->tabs === [] && $this->hangingLength === 0 && $this->finalSpacingPx === 0.0) {
            return new LineSpacing($hasSpaces ? $breaker->wordAt($size) + $extraWord : 0,
                $length > 1 ? $breaker->letterAt($size) + $extraLetter : 0);
        }
        $offsets = [0 => true] + $sizes + $this->tabs;
        foreach ($sizes as $at => $_) {
            $offsets[$at - 1] = true;
        }
        if ($sizes !== []) {
            foreach ($this->tabs as $at => $tab) {
                if ($tab->width === 0 && $at > 0) {
                    $offsets[$at - 1] = true;
                }
            }
        }
        if ($end < $length) {
            $offsets[$end] = true;
            $offsets[max(0, $alignedEnd - 1)] = true;
        }
        if ($contentEnd > 0) {
            $offsets[$contentEnd - 1] = true;
        }
        ksort($offsets);

        $tabs = $wordChanges = $letterChanges = [];
        $firstWord = $firstLetter = $previousWord = $previousLetter = 0;
        foreach ($offsets as $at => $_) {
            $size = $sizes[$at] ?? $size;
            $word = ($hasSpaces ? $breaker->wordAt($size) : 0) + ($at < $end ? $extraWord : 0);
            $letter = $breaker->letterAt($size);
            if (isset($this->tabs[$at])) {
                // Justification must preserve each tab's measured width.
                $tab = $this->tabs[$at];
                $tabs[$at] = $tab->adjustment / 1000 + $breaker->letterSpacingPx - $letter
                    - ($at < $end ? $extraWord : 0);
                if ($tab->width === 0 && $at + 1 < $alignedEnd) {
                    $tabs[$at] -= $extraLetter;
                }
            } elseif ($at === $contentEnd - 1) {
                $letter = $this->finalSpacingPx;
            } elseif ($sizes !== []) {
                $next = $at + 1;
                $right = $sizes[$next] ?? $size;
                while (($this->tabs[$next]->width ?? null) === 0) {
                    ++$next;
                    $right = $sizes[$next] ?? $right;
                }
                $letter = ($letter + $breaker->letterAt($right)) / 2;
            }
            // The gap before a hanging run falls outside justification and retains the author's letter spacing.
            if ($at + 1 < $alignedEnd) {
                $letter += $extraLetter;
            }
            if ($at === 0) {
                $firstWord = $word;
                $firstLetter = $letter;
            } else {
                if ($word != $previousWord) {
                    $wordChanges[$at] = $word;
                }
                if ($letter != $previousLetter
                    || ($at === $length - 1 && $this->finalSpacingPx !== 0.0 && !isset($this->tabs[$at]))) {
                    $letterChanges[$at] = $letter;
                }
            }
            $previousWord = $word;
            $previousLetter = $letter;
        }

        return new LineSpacing($firstWord, $firstLetter, $tabs, $wordChanges, $letterChanges);
    }
}
