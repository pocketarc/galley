<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class WrapContext
{
    private int $depth;

    public WrapMode $mode;

    private function __construct(private ?self $parent, public bool $noWrap, private bool $keepWords)
    {
        $this->depth = ($parent->depth ?? 0) + 1;
        $this->mode = $noWrap ? WrapMode::NoWrap : ($keepWords ? WrapMode::KeepWords : WrapMode::AllowSplits);
    }

    public static function child(?self $parent, array $style): ?self
    {
        $noWrap = $style['text-wrap-mode'] ?? $parent->noWrap ?? false;
        $keepWords = isset($style['overflow-wrap']) ? $style['overflow-wrap'] === 'normal' : ($parent->keepWords ?? false);

        return $noWrap === ($parent->noWrap ?? false) && $keepWords === ($parent->keepWords ?? false)
            ? $parent : new self($parent, $noWrap, $keepWords);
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
