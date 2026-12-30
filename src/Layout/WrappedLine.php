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
        return $this->hangingLength === 0 ? $this->text : substr($this->text, 0, -$this->hangingLength);
    }

    public function printable(?string $text = null): string
    {
        $text ??= $this->text;

        return $this->tabs === [] ? $text : str_replace("\t", ' ', $text);
    }

    public function spacing(LineBreaker $breaker, float $extraWord, float $extraLetter): ?LineSpacing
    {
        if ($this->tabs === [] && $breaker->wordSpacingPx === 0 && $breaker->letterSpacingPx === 0
            && $extraWord === 0.0 && $extraLetter === 0.0) {
            return null;
        }
        $length = strlen($this->text);
        $end = $length - $this->hangingLength;
        $word = $this->tabs !== [] || str_contains($this->text, ' ') ? $breaker->wordSpacingPx : 0;
        $letter = $length > 1 ? $breaker->letterSpacingPx : $this->finalSpacingPx;
        $tabs = $wordChanges = $letterChanges = [];
        // A tab copies as a single space but must retain its measured width under justification.
        foreach ($this->tabs as $at => $adjustment) {
            $tabs[$at] = $adjustment / 1000 - ($at < $end ? $extraWord : 0);
        }
        if ($this->hangingLength > 0) {
            if ($extraWord !== 0.0) {
                $wordChanges[$end] = $word;
            }
            // The gap before a hanging run falls outside justification and retains the author's letter spacing.
            if ($extraLetter !== 0.0) {
                $letterChanges[$end - 1] = $letter;
            }
        }
        if ($length > 1 && $this->finalSpacingPx !== 0.0) {
            $letterChanges[$length - 1] = $this->finalSpacingPx;
        }

        return new LineSpacing($word + $extraWord, $letter + $extraLetter, $tabs, $wordChanges, $letterChanges);
    }
}
