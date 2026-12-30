<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class WrapContext
{
    private int $depth;

    private function __construct(private ?self $parent, public bool $noWrap)
    {
        $this->depth = ($parent->depth ?? 0) + 1;
    }

    public static function child(?self $parent, ?bool $noWrap): ?self
    {
        return $noWrap === null || $noWrap === ($parent->noWrap ?? false) ? $parent : new self($parent, $noWrap);
    }

    public static function preventsBreak(?self $left, ?self $right): bool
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

        return $left->noWrap ?? false;
    }
}
