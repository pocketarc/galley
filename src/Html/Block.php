<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Layout\StructureGroup;

final readonly class Block
{
    public bool $flowRoot;
    public int $marginTop;
    public int $marginBottom;
    public int|Length|null $marginLeft;
    public int|Length|null $marginRight;
    public int|Length $paddingLeft;
    public int|Length $paddingRight;
    public int $topInset;
    public int $bottomInset;
    public int $borderTop;
    public int $borderRight;
    public int $borderBottom;
    public int $borderLeft;
    public array $borderColors;
    public array $borderStyles;
    public bool $paints;
    public ?array $outline;
    public bool $clipX;
    public bool $clipY;
    public string $clipEdge;
    public int $clipMargin;
    public string $color;
    public ?string $background;
    public string $backgroundClip;
    public bool $borderBox;
    public int|Length|null $width;
    public int|Length|null $minimumWidth;
    public int|Length|null $maximumWidth;
    public ?int $height;
    public int $minimumHeight;
    public ?int $maximumHeight;
    public int $reservedHeight;
    public PageBreak $breakBefore;
    public PageBreak $breakAfter;
    public PageBreak $breakInside;

    public function __construct(
        array $style,
        BlockHeight $size,
        public iterable $children,
        public string $pageName,
        public TextAlignment $alignment,
        public TextRole $role,
        public ?Bookmark $bookmark,
        public ?Language $language = null,
        public ?StructureGroup $group = null,
        public bool $isRule = false,
        public ?Element $stringSource = null,
        public ?ListMarker $marker = null,
        public WrapMode $wrapping = WrapMode::AllowSplits,
        public bool $continuesParagraph = false,
        bool $root = false,
    ) {
        $this->flowRoot = $root || Stylesheet::isFlowRoot($style['display'] ?? null);
        $this->marginTop = $style['margin-top'] ?? 0;
        $this->marginBottom = $style['margin-bottom'] ?? 0;
        $this->marginLeft = array_key_exists('margin-left', $style) ? $style['margin-left'] : 0;
        $this->marginRight = array_key_exists('margin-right', $style) ? $style['margin-right'] : 0;
        $this->paddingLeft = $style['padding-left'] ?? 0;
        $this->paddingRight = $style['padding-right'] ?? 0;
        $this->borderTop = $style['border-top-width'] ?? 0;
        $this->borderRight = $style['border-right-width'] ?? 0;
        $this->borderBottom = $style['border-bottom-width'] ?? 0;
        $this->borderLeft = $style['border-left-width'] ?? 0;
        $this->topInset = $size->topInset;
        $this->bottomInset = $size->bottomInset;
        $colors = [];
        $styles = [];
        $visibleBorder = false;
        if (isset($style['border-top-color'])) {
            foreach (Declarations::BORDER_COLORS as $index => $name) {
                $color = $style[$name];
                $colors[] = $color;
                $styles[] = $style[Declarations::BORDER_STYLES[$index]] ?? 'none';
                if ($color !== Color::TRANSPARENT && ($style[Declarations::BORDER_WIDTHS[$index]] ?? 0) > 0) {
                    $visibleBorder = true;
                }
            }
        }
        $this->borderColors = $colors;
        $this->borderStyles = $styles;
        $this->color = $style['color'] ?? Color::BLACK;
        $this->background = $style['background-color'] ?? null;
        $this->backgroundClip = $style['background-clip'] ?? 'border-box';
        $this->clipX = ($style['overflow-x'] ?? 'visible') === 'clip';
        $this->clipY = ($style['overflow-y'] ?? 'visible') === 'clip';
        [$this->clipEdge, $this->clipMargin] = $style['overflow-clip-margin'] ?? ['padding-box', 0];
        $this->outline = $style['outline'] ?? null;
        $this->paints = $this->clipX || $this->clipY || $this->background !== null || $this->outline !== null || $visibleBorder;
        $this->borderBox = ($style['box-sizing'] ?? 'content-box') === 'border-box';
        $this->width = $style['width'] ?? null;
        $this->minimumWidth = $style['min-width'] ?? null;
        $this->maximumWidth = $style['max-width'] ?? null;
        $this->height = $size->height;
        $this->minimumHeight = $size->minimumHeight;
        $this->maximumHeight = $size->maximumHeight;
        $this->reservedHeight = $size->reservedHeight;
        $this->breakBefore = $style['break-before'] ?? PageBreak::Auto;
        $this->breakAfter = $style['break-after'] ?? PageBreak::Auto;
        $this->breakInside = $style['break-inside'] ?? PageBreak::Auto;
    }
}
