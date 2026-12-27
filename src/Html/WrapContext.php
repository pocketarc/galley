<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class WrapContext
{
    private int $depth;

    public WrapMode $mode;

    private function __construct(
        private ?self $parent,
        public bool $noWrap,
        private bool $keepWords,
        private string $wordBreak,
        private string $hyphens,
        public string $hyphenCharacter,
    ) {
        $this->depth = ($parent->depth ?? 0) + 1;
        // The legacy value break-word takes precedence over overflow-wrap on this element.
        // Descendants that reset word-break still inherit the original overflow-wrap value.
        $this->mode = match (true) {
            $noWrap => WrapMode::NoWrap,
            $wordBreak === 'break-all' => $keepWords ? WrapMode::BreakAllStrict : WrapMode::BreakAll,
            $wordBreak === 'break-word' => WrapMode::AllowSplits,
            $keepWords => WrapMode::KeepWords,
            default => WrapMode::AllowSplits,
        };
    }

    public static function child(?self $parent, array $style): ?self
    {
        $noWrap = $style['text-wrap-mode'] ?? $parent->noWrap ?? false;
        $keepWords = isset($style['overflow-wrap']) ? $style['overflow-wrap'] === 'normal' : ($parent->keepWords ?? false);
        $wordBreak = $style['word-break'] ?? $parent->wordBreak ?? 'normal';
        $hyphens = $style['hyphens'] ?? $parent->hyphens ?? 'manual';
        $character = $style['hyphenate-character'] ?? $parent->hyphenCharacter ?? '-';

        return $noWrap === ($parent->noWrap ?? false) && $keepWords === ($parent->keepWords ?? false)
            && $wordBreak === ($parent->wordBreak ?? 'normal')
            && $hyphens === ($parent->hyphens ?? 'manual')
            && $character === ($parent->hyphenCharacter ?? '-')
            ? $parent : new self($parent, $noWrap, $keepWords, $wordBreak, $hyphens, $character);
    }

    public function allowsHyphenation(): bool
    {
        return !$this->noWrap && $this->wordBreak !== 'break-all' && $this->hyphens === 'manual';
    }

    public static function between(?self $left, ?self $right): WrapMode
    {
        while ($left !== $right) {
            $a = $left->depth ?? 0;
            $b = $right->depth ?? 0;
            if ($a >= $b) {
                $left = $left->parent;
            }
            if ($b >= $a) {
                $right = $right->parent;
            }
        }

        return $left->mode ?? WrapMode::AllowSplits;
    }
}
