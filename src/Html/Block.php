<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\TextAlign;

final readonly class Block
{
    public int|Length|null $marginLeft;
    public int|Length|null $marginRight;
    public int|Length $paddingLeft;
    public int|Length $paddingRight;
    public int $borderWidth;
    public ?string $borderColor;
    public string $color;
    public TextAlign $textAlign;
    public ?string $background;
    public bool $borderBox;
    public int|Length|null $width;
    public int|Length|null $minimumWidth;
    public int|Length|null $maximumWidth;
    public ?int $height;
    public int $minimumHeight;
    public int $reservedHeight;
    public PageBreak $breakBefore;
    public PageBreak $breakAfter;
    public PageBreak $breakInside;

    public function __construct(array $style, public iterable $children, public string $pageName)
    {
        $this->marginLeft = array_key_exists('margin-left', $style) ? $style['margin-left'] : 0;
        $this->marginRight = array_key_exists('margin-right', $style) ? $style['margin-right'] : 0;
        $this->paddingLeft = $style['padding-left'] ?? 0;
        $this->paddingRight = $style['padding-right'] ?? 0;
        $this->borderWidth = $style['border'][0] ?? 0;
        $this->borderColor = $style['border'][1] ?? null;
        $this->color = $style['color'] ?? Color::BLACK;
        $this->textAlign = $style['text-align'] ?? TextAlign::Left;
        $this->background = $style['background-color'] ?? null;
        $this->borderBox = ($style['box-sizing'] ?? 'content-box') === 'border-box';
        $this->width = $style['width'] ?? null;
        $this->minimumWidth = $style['min-width'] ?? null;
        $this->maximumWidth = $style['max-width'] ?? null;
        $includedHeight = $this->borderBox ? 2 * $this->borderWidth : 0;
        $minimum = max($style['height'] ?? 0, $style['min-height'] ?? 0);
        $this->height = isset($style['height']) ? max(0, $style['height'] - $includedHeight) : null;
        $this->minimumHeight = max(0, $minimum - $includedHeight);
        $this->reservedHeight = $minimum > 0 && !$this->borderBox
            ? $minimum + 2 * $this->borderWidth
            : $minimum;
        $this->breakBefore = $style['break-before'] ?? PageBreak::Auto;
        $this->breakAfter = $style['break-after'] ?? PageBreak::Auto;
        $this->breakInside = $style['break-inside'] ?? PageBreak::Auto;
    }
}
