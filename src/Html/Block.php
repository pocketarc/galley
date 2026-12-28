<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use PocketArc\Galley\Css\ComputedLength;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\OverflowMarker;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Layout\LayoutTarget;

final readonly class Block
{
    public iterable|Closure $children;
    public bool $flowRoot;
    public bool $containsLayout;
    public int|Length|ComputedLength $marginTop;
    public int|Length|ComputedLength $marginBottom;
    public int|Length|ComputedLength|null $marginLeft;
    public int|Length|ComputedLength|null $marginRight;
    public int|Length|ComputedLength $paddingLeft;
    public int|Length|ComputedLength $paddingRight;
    public int|Length|ComputedLength $paddingTop;
    public int|Length|ComputedLength $paddingBottom;
    public int $borderTop;
    public int $borderRight;
    public int $borderBottom;
    public int $borderLeft;
    public array $borderColors;
    public array $borderStyles;
    public bool $paints;
    public ?array $outline;
    public bool $scrollContainer;
    public string|OverflowMarker $textOverflow;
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
    public int $intrinsicHeight;
    public int $minimumHeight;
    public ?int $maximumHeight;
    public string $marginBreak;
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
        public ?Closure $openingPage = null,
        public array $decorations = [],
        public bool $separateOpening = false,
    ) {
        $this->scrollContainer = Declarations::scrollContainer($style);
        $this->textOverflow = $style['text-overflow'] ?? 'clip';
        $paint = $style['contain']->paint ?? false;
        $this->containsLayout = $style['contain']->layout ?? false;
        $this->flowRoot = $root || $paint || $this->containsLayout || $this->scrollContainer
            || in_array($style['display'] ?? null, ['flow-root', 'flow-root list-item'], true);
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
        $this->paddingTop = $style['padding-top'] ?? 0;
        $this->paddingBottom = $style['padding-bottom'] ?? 0;
        $this->borderColors = isset($style['border-top-color'])
            ? array_map(static fn (string $name) => $style[$name], Declarations::BORDER_COLORS) : [];
        $this->borderStyles = $this->borderColors === [] ? []
            : array_map(static fn (string $name) => $style[$name] ?? 'none', Declarations::BORDER_STYLES);
        $this->color = $style['color'] ?? Color::BLACK;
        $this->background = $style['background-color'] ?? null;
        $this->backgroundClip = $style['background-clip'] ?? 'border-box';
        // Paint containment clips during painting. Scroll-container behavior comes from the block's `overflow` value,
        // which this declaration leaves unchanged.
        $this->clipX = $paint || $this->scrollContainer || ($style['overflow-x'] ?? 'visible') === 'clip';
        $this->clipY = $paint || $this->scrollContainer || ($style['overflow-y'] ?? 'visible') === 'clip';
        [$edge, $margin] = $style['overflow-clip-margin'] ?? ['padding-box', 0];
        [$this->clipEdge, $this->clipMargin] = $this->scrollContainer && $edge === 'border-box'
            ? ['padding-box', 0] : [$edge, $margin];
        $this->outline = $style['outline'] ?? null;
        $this->paints = $this->clipX || $this->clipY || $this->background !== null || $this->outline !== null
            || $this->borderTop + $this->borderRight + $this->borderBottom + $this->borderLeft > 0;
        $this->borderBox = ($style['box-sizing'] ?? 'content-box') === 'border-box';
        $this->width = $style['width'] ?? null;
        $this->minimumWidth = $style['min-width'] ?? null;
        $this->maximumWidth = $style['max-width'] ?? null;
        [$height, $minimum, $maximum] = self::heightLimits($style, $containingHeight);
        $this->maximumHeight = $maximum === null ? null : max($minimum, $maximum);
        $this->minimumHeight = $minimum;
        $this->height = $height === null ? null : $minimum;
        $this->intrinsicHeight = $height === null ? ($style['contain-intrinsic-height'] ?? 0) : 0;
        $this->children = $children;
        $this->marginBreak = $style['margin-break'] ?? 'auto';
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
