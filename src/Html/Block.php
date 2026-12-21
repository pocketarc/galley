<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

final readonly class Block
{
    public int $leftInset;
    public int $rightInset;
    public ?int $width;
    public ?int $height;
    public int $minimumHeight;
    public bool $breakBefore;
    public bool $breakAfter;

    public function __construct(array $style, public iterable $children)
    {
        $this->leftInset = ($style['margin-left'] ?? 0) + ($style['padding-left'] ?? 0);
        $this->rightInset = ($style['margin-right'] ?? 0) + ($style['padding-right'] ?? 0);
        $this->width = $style['width'] ?? null;
        $this->height = $style['height'] ?? null;
        $this->minimumHeight = max($this->height ?? 0, $style['min-height'] ?? 0);
        $this->breakBefore = ($style['break-before'] ?? null) === 'page';
        $this->breakAfter = ($style['break-after'] ?? null) === 'page';
    }
}
