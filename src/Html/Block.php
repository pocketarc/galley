<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\ComputedLength;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Layout\LayoutTarget;

final readonly class Block
{
    public iterable $children;
    public bool $flowRoot;
    public int|Length|ComputedLength $marginTop;
    public int|Length|ComputedLength $marginBottom;
    public int|Length|ComputedLength|null $marginLeft;
    public int|Length|ComputedLength|null $marginRight;
    public int|Length|ComputedLength $paddingLeft;
    public int|Length|ComputedLength $paddingRight;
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
    public int|Length|ComputedLength|null $width;
    public int|Length|ComputedLength|null $minimumWidth;
    public int|Length|ComputedLength|null $maximumWidth;
    public ?int $height;
    public int $minimumHeight;
    public ?int $maximumHeight;
    public int $reservedHeight;
    public PageBreak $breakBefore;
    public PageBreak $breakAfter;
    public PageBreak $breakInside;
    public ?Bookmark $bookmark;
    public array $strings;
    public ?ListMarker $marker;

    public function __construct(
        array $style,
        iterable|Closure $children,
        public string $pageName,
        public TextAlignment $alignment,
        public TextRole $role,
        public ?Language $language = null,
        public WrapMode $wrapping = WrapMode::AllowSplits,
        public bool $continuesParagraph = false,
        ?int $containingHeight = null,
        bool $root = false,
        public ?LayoutTarget $target = null,
    ) {
        $this->flowRoot = $root || in_array($style['display'] ?? null, ['flow-root', 'flow-root list-item'], true);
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
        $this->topInset = $this->borderTop + ($style['padding-top'] ?? 0);
        $this->bottomInset = $this->borderBottom + ($style['padding-bottom'] ?? 0);
        $this->borderColors = isset($style['border-top-color'])
            ? array_map(static fn (string $name) => $style[$name], Declarations::BORDER_COLORS) : [];
        $this->borderStyles = $this->borderColors === [] ? []
            : array_map(static fn (string $name) => $style[$name] ?? 'none', Declarations::BORDER_STYLES);
        $this->color = $style['color'] ?? Color::BLACK;
        $this->background = $style['background-color'] ?? null;
        $this->backgroundClip = $style['background-clip'] ?? 'border-box';
        $this->clipX = ($style['overflow-x'] ?? 'visible') === 'clip';
        $this->clipY = ($style['overflow-y'] ?? 'visible') === 'clip';
        [$this->clipEdge, $this->clipMargin] = $style['overflow-clip-margin'] ?? ['padding-box', 0];
        $this->outline = $style['outline'] ?? null;
        $this->paints = $this->clipX || $this->clipY || $this->background !== null || $this->outline !== null
            || $this->borderTop + $this->borderRight + $this->borderBottom + $this->borderLeft > 0;
        $this->borderBox = ($style['box-sizing'] ?? 'content-box') === 'border-box';
        $this->width = $style['width'] ?? null;
        $this->minimumWidth = $style['min-width'] ?? null;
        $this->maximumWidth = $style['max-width'] ?? null;
        $insets = $this->topInset + $this->bottomInset;
        $includedHeight = $this->borderBox ? $insets : 0;
        [$height, $minimum, $maximum] = self::heightLimits($style, $containingHeight);
        $this->maximumHeight = $maximum === null ? null : max(0, max($minimum, $maximum) - $includedHeight);
        $this->minimumHeight = max(0, $minimum - $includedHeight);
        // A percentage height needs a definite content height. A percentage `min-height` alone still lets the parent grow with its contents.
        $this->height = $height === null ? null : $this->minimumHeight;
        $this->children = $children instanceof Closure ? $children($this->height) : $children;
        $this->reservedHeight = $minimum > 0 && !$this->borderBox
            ? $minimum + $insets
            : $minimum;
        $this->breakBefore = $style['break-before'] ?? PageBreak::Auto;
        $this->breakAfter = $style['break-after'] ?? PageBreak::Auto;
        $this->breakInside = $style['break-inside'] ?? PageBreak::Auto;
        $this->bookmark = Bookmark::forBlock($role, $style);
        $this->strings = $style['string-set'] ?? [];
        $this->marker = $style['marker'] ?? null;
    }

    public static function heightLimits(array $style, ?int $containingHeight): array
    {
        $height = self::resolveHeight($style['height'] ?? null, $containingHeight);
        $minimum = self::resolveHeight($style['min-height'] ?? null, $containingHeight) ?? 0;
        $maximum = self::resolveHeight($style['max-height'] ?? null, $containingHeight);
        if ($height !== null) {
            $minimum = max($minimum, min($height, $maximum ?? $height));
        }

        return [$height, $minimum, $maximum];
    }

    public static function resolveHeight(int|Length|ComputedLength|null $value, ?int $basis): ?int
    {
        return match (true) {
            $value === null || is_int($value) => $value,
            $basis === null => null,
            $value instanceof ComputedLength => max(0, $value->pixels($basis)),
            default => $value->percentageOf($basis, 1),
        };
    }
}
