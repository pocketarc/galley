<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\ListHints;
use PocketArc\Galley\Html\ListMarker;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Layout\StructureGroup;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\Paper;
use SplObjectStorage;
use stdClass;
use WeakMap;

final class Stylesheet
{
    // CSS Paged Media 3 §3.1 defines painting order independently of declaration order.
    private const array MARGIN_BOXES = [
        'top-left-corner' => [TextAlign::Right, 'middle'],
        'top-left' => [TextAlign::Left, 'middle'],
        'top-center' => [TextAlign::Center, 'middle'],
        'top-right' => [TextAlign::Right, 'middle'],
        'top-right-corner' => [TextAlign::Left, 'middle'],
        'right-top' => [TextAlign::Center, 'top'],
        'right-middle' => [TextAlign::Center, 'middle'],
        'right-bottom' => [TextAlign::Center, 'bottom'],
        'bottom-right-corner' => [TextAlign::Left, 'middle'],
        'bottom-right' => [TextAlign::Right, 'middle'],
        'bottom-center' => [TextAlign::Center, 'middle'],
        'bottom-left' => [TextAlign::Left, 'middle'],
        'bottom-left-corner' => [TextAlign::Right, 'middle'],
        'left-bottom' => [TextAlign::Center, 'bottom'],
        'left-middle' => [TextAlign::Center, 'middle'],
        'left-top' => [TextAlign::Center, 'top'],
    ];

    private const array BLOCK_DISPLAYS = ['block', 'flow-root'];
    private const array LIST_DISPLAYS = ['list-item', 'flow-root list-item'];
    private const int HEIGHT_CACHE_LIMIT = 8;
    private const array HEIGHT_PROPERTIES = [
        'height', 'min-height', 'max-height', 'box-sizing', 'padding-top', 'padding-bottom',
        'border-top-width', 'border-bottom-width', 'border-top-style', 'border-bottom-style',
    ];

    public readonly Font $font;
    public readonly int $fontSizePx;
    public readonly int $lineHeightPx;
    public readonly string $rootColor;
    public private(set) bool $needsPageNumbers = false;
    public private(set) bool $needsViewportCheck = false;
    public private(set) array $stringNames = [];
    private readonly ComputedFont $rootFont;
    private readonly TextTransform $rootTransform;
    private readonly LengthSum|string $rootUnderlineOffset;
    private readonly TextAlignment $rootDefaults;
    private array $pendingRules = [];
    private array $pendingCounterStyles = [];
    private array $pageRules = [];
    // Sheets with the same size and margins can have different backgrounds and margin labels.
    private array $pageStyles = [];
    private array $papers = [];
    private array $heightKeys = [];
    private array $remainingPages = [];
    private readonly WeakMap $fixedHeights;
    private readonly WeakMap $percentageRows;
    private SplObjectStorage $styles;
    private SplObjectStorage $pseudo;
    private SplObjectStorage $labelCounters;
    private bool $mayHideElements;
    private bool $needsDocumentOrder = false;
    private array $blockProperties = [];
    private int $quoteDepth = 0;
    private readonly bool $mayHavePageBorder;

    public function __construct(
        private readonly HTMLDocument $document,
        private readonly Paper $defaults,
        Font $font = Font::Courier,
    ) {
        $this->mayHideElements = $document->querySelector('[hidden]') !== null;
        $this->styles = new SplObjectStorage();
        $this->pseudo = new SplObjectStorage();
        $this->labelCounters = new SplObjectStorage();
        $this->fixedHeights = new WeakMap();
        $this->percentageRows = new WeakMap();
        foreach ($document->querySelectorAll('style') as $style) {
            $type = $style->getAttribute('type') ?? '';
            if ($type !== '' && strcasecmp($type, 'text/css') !== 0) {
                throw new InvalidArgumentException('Remove the type attribute from <style>, leave it empty or set it to "text/css".');
            }
            $media = Tokenizer::prepare($style->getAttribute('media') ?? '');
            $this->read($style->textContent, MediaMatch::evaluate($media, $defaults, $font), $font);
        }
        $this->applyRules();
        $this->mayHavePageBorder = $defaults->hasBorder() || array_any($this->pageRules, static fn (array $rules) =>
            array_any($rules, static fn (array $style) => array_any(Declarations::BORDER_STYLES,
                static fn (string $name) => self::reservesBorderWidth($style[$name][1] ?? null))));
        $root = $document->documentElement;
        // Galley can reprocess an element during pagination. Counter values and quotation depth must follow document order.
        if ($root !== null && ($this->needsDocumentOrder || $document->querySelector('q') !== null)) {
            $counters = new ElementCounters($this->hasAutomaticStart());
            // Both passes must visit the same boxes in the same order because the starting value depends on later boxes.
            if ($counters->counting) {
                $this->resolveGeneratedValues($root, $counters, 0, QuoteMark::DEFAULT_PAIRS);
                $counters->finishCounting();
            }
            $this->resolveGeneratedValues($root, $counters, 0, QuoteMark::DEFAULT_PAIRS);
        }
        $style = $root === null ? [] : ($this->styles[$root] ?? []);
        // Galley resolves lengths in media queries and in the root element's font-size against the initial font.
        // Other lengths use the element's font face after the cascade.
        $this->rootFont = ComputedFont::root($style, $font);
        $this->font = $this->rootFont->face;
        $this->rootDefaults = new TextAlignment($this->rootFont);
        $this->fontSizePx = $this->rootFont->sizePx;
        $this->lineHeightPx = $this->rootFont->lineHeightPx;
        $this->rootColor = Color::resolve($style['color'][1] ?? null, Color::BLACK);
        $this->rootTransform = $style['text-transform'][1] ?? TextTransform::None;
        $this->rootUnderlineOffset = $style['text-underline-offset'][1] ?? 'auto';
    }

    public function rootAlignment(?Element $root, Paper $paper): TextAlignment
    {
        if ($root === null || $this->hidesSubtree($root)) {
            return $this->rootDefaults;
        }

        return $this->rootDefaults->forChild($this->properties($root, $paper));
    }

    public function paperFor(string $name, int $index): Paper
    {
        return $this->pageGeometry($name, $index)->paper;
    }

    private function pageGeometry(string $name, int $index): PageGeometry
    {
        [$key, $variant, $rules, $font] = $this->pageStyle($name, $index);
        $orientation = $rules['page-orientation'][1] ?? $this->defaults->orientation;
        $variant .= ':'.$orientation->value;

        return $this->papers[$key][$variant] ??= $this->resolvePaper($rules, $font, $orientation);
    }

    public function pageBackgroundFor(string $name, int $index): ?string
    {
        [, , $rules] = $this->pageStyle($name, $index);
        $background = $rules['background-color'][1] ?? null;

        return $background === Color::CURRENT ? $this->pageColor($rules) : $background;
    }

    public function pageBorderColorsFor(string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);

        $current = $this->pageColor($rules);

        return array_map(static fn (string $name) => Color::resolve($rules[$name][1] ?? null, $current),
            Declarations::BORDER_COLORS);
    }

    public function pageBorderStylesFor(string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);
        $default = $this->defaults->hasBorder() ? 'solid' : 'none';

        return array_map(static fn (string $name) => $rules[$name][1] ?? $default, Declarations::BORDER_STYLES);
    }

    public function pageOutlineFor(string $name, int $index): ?array
    {
        [, , $rules, $font] = $this->pageStyle($name, $index);

        return $this->outline($rules, $font, $this->pageColor($rules));
    }

    private function outline(
        array $rules,
        ComputedFont $font,
        string $current,
        string $prefix = '',
        ?Paper $viewport = null,
    ): ?array {
        $width = $this->lineWidth($font, $rules[$prefix.'outline-width'][1] ?? null, $viewport);
        $offset = $rules[$prefix.'outline-offset'][1] ?? null;
        // The inset depends on the final outline width, which a later shorthand or a more specific declaration can change.
        $distance = $offset === 'inset' ? -$width : ($offset?->computed($font, $this->rootFont, $viewport) ?? 0);
        $style = $rules[$prefix.'outline-style'][1] ?? 'none';
        if ($style === 'none' || $width === 0) {
            return null;
        }
        $color = Color::resolve($rules[$prefix.'outline-color'][1] ?? null, $current);

        return $color === Color::TRANSPARENT ? null : [$color, $width, $distance, $style];
    }

    public function display(Element $element): ?string
    {
        return $this->styles[$element]['display'][1] ?? null;
    }

    public function isListItem(Element|PseudoElement $element): bool
    {
        if ($element instanceof PseudoElement) {
            return self::isGeneratedItem($element->style);
        }
        $display = $this->display($element);

        return $display === null ? $element->localName === 'li' : in_array($display, self::LIST_DISPLAYS, true);
    }

    public function isBlock(Element|PseudoElement $element): bool
    {
        if ($element instanceof PseudoElement) {
            return self::isGeneratedBlock($element->style);
        }
        $display = $this->display($element) ?? Markup::defaultDisplay($element->localName);

        return in_array($display, [...self::BLOCK_DISPLAYS, ...self::LIST_DISPLAYS], true);
    }

    public function hasBlockDescendant(Element $element, bool $includeBlockSpans = true): bool
    {
        if (array_any($this->generatedBlocks($element), static fn (array $style) =>
            $includeBlockSpans || self::isGeneratedItem($style))) {
            return true;
        }
        for ($child = $element->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if (!$this->hidesSubtree($child) && (Markup::isContentBlock($child->localName)
                || $this->isListItem($child) || ($includeBlockSpans && $this->isBlock($child))
                || $this->hasBlockDescendant($child, $includeBlockSpans))) {
                return true;
            }
        }

        return false;
    }

    public function hidesSubtree(Element $element): bool
    {
        if (!$this->mayHideElements) {
            return false;
        }

        // Authors must be able to override [hidden] with a type selector alone.
        $display = $this->display($element);

        return $display === 'none' || ($display === null && $element->hasAttribute('hidden'));
    }

    private function layoutStyles(): iterable
    {
        if ($this->mayHideElements) {
            yield from $this->visibleStyles($this->document);
            return;
        }

        foreach ($this->styles as $element) {
            yield $this->styles[$element];
        }
        foreach ($this->pseudo as $element) {
            yield from $this->generatedBlocks($element);
        }
    }

    private static function isGeneratedBlock(array $style): bool
    {
        return self::isGeneratedItem($style) || in_array($style['display'][1] ?? null, self::BLOCK_DISPLAYS, true);
    }

    private static function isGeneratedItem(array $style): bool
    {
        return in_array($style['display'][1] ?? null, self::LIST_DISPLAYS, true);
    }

    private function generatedBlocks(Element $element): array
    {
        // Generated blocks have no nodes in the document tree but can still require page breaks.
        return array_filter($this->pseudo[$element] ?? [], static fn (array $style) =>
            self::isGeneratedBlock($style) && PseudoElement::content($element, $style) !== null);
    }

    private function visibleStyles(HTMLDocument|Element $parent): iterable
    {
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if ($this->hidesSubtree($child)) {
                continue;
            }
            if (isset($this->styles[$child])) {
                yield $this->styles[$child];
            }
            if (isset($this->pseudo[$child])) {
                yield from $this->generatedBlocks($child);
            }
            if ($child->firstElementChild !== null) {
                yield from $this->visibleStyles($child);
            }
        }
    }

    public function hasAvoidance(): bool
    {
        foreach ($this->layoutStyles() as $style) {
            foreach ($style as [, $value]) {
                if ($value === PageBreak::Avoid) {
                    return true;
                }
            }
        }

        return false;
    }

    public function needsSectionPlan(string $firstPageName = ''): bool
    {
        $sides = $this->hasPaperRule('left') || $this->hasPaperRule('right');
        $cover = $this->hasPaperRule('first');
        if (!$sides && !$cover) {
            return false;
        }
        $names = ['' => true];
        $forced = false;
        $minimum = false;
        foreach ($this->layoutStyles() as $style) {
            $minimum = $minimum || isset($style['min-height']);
            $names[$style['page'][1] ?? ''] = true;
            $forced = $forced || ($style['break-before'][1] ?? null) === PageBreak::Forced
                || ($style['break-after'][1] ?? null) === PageBreak::Forced;
        }
        if (!$forced && count($names) === 1) {
            return false;
        }
        // Cover size can affect how much of an element's minimum height
        // remains after a forced break.
        if ($minimum && $cover && $this->differsFromRightPage($firstPageName, 0)) {
            return true;
        }

        return $sides && array_any(array_keys($names), fn (string $name) => $this->differsFromRightPage($name, 1));
    }

    private function differsFromRightPage(string $name, int $index): bool
    {
        try {
            $paper = $this->paperFor($name, $index);
            $right = $this->paperFor($name, 2);
        } catch (InvalidArgumentException) {
            return true;
        }

        return $paper->printableHeightPx !== $right->printableHeightPx
            || $paper->printableWidthPx !== $right->printableWidthPx;
    }

    private function hasPaperRule(string $kind): bool
    {
        foreach ($this->pageRules as $rules) {
            if (isset($rules[$kind]) && array_any(array_keys($rules[$kind]), fn (string $property) =>
                $this->affectsPaper($property) || $property === 'line-height' || str_starts_with($property, 'font-'))) {
                return true;
            }
        }

        return false;
    }

    private function affectsPaper(string $property): bool
    {
        if ($this->mayHavePageBorder && (in_array($property, Declarations::BORDER_STYLES, true)
            || in_array($property, Declarations::BORDER_WIDTHS, true))) {
            return true;
        }

        return $property === 'size' || $property === 'box-sizing'
            || in_array($property, Declarations::PAGE_DIMENSIONS, true)
            || str_starts_with($property, 'margin-') || str_starts_with($property, 'padding-');
    }

    private static function side(int $index): string
    {
        return $index % 2 === 0 ? 'right' : 'left';
    }

    private function pageStyle(string $name, int $index): array
    {
        if (!isset($this->pageRules[$name])) {
            $name = '';
        }
        $side = self::side($index);
        $position = $index === 0 ? 'first' : $side;
        if (isset($this->pageStyles[$name][$position])) {
            return $this->pageStyles[$name][$position];
        }

        $matches = [];
        foreach ($name === '' ? [''] : ['', $name] as $key) {
            $matches[] = $this->pageRules[$key]['all'] ?? [];
            $matches[] = $this->pageRules[$key][$side] ?? [];
            if ($index === 0) {
                $matches[] = $this->pageRules[$key]['first'] ?? [];
            }
        }

        $style = [];
        foreach ($matches as $rules) {
            foreach ($rules as $property => $entry) {
                if (!isset($style[$property]) || $entry[0] > $style[$property][0]) {
                    $style[$property] = $entry;
                }
            }
        }

        $named = false;
        $firstOnly = false;
        $bySide = false;
        $usesFont = false;
        foreach ($style as $property => [[, $byName, $firstCount, $sideCount], $value]) {
            if (!$this->affectsPaper($property)) {
                continue;
            }
            $named = $named || $byName;
            $firstOnly = $firstOnly || $firstCount > 0;
            $bySide = $bySide || $sideCount > 0;
            $usesFont = $usesFont || (($value instanceof Length || $value instanceof LengthSum) && $value->usesPageFont())
                || ($property === 'size' && is_array($value) && ($value[0]->usesPageFont() || $value[1]->usesPageFont()));
        }

        $font = $this->rootFont->child($style, $this->rootFont);
        $variant = $firstOnly ? 'first' : ($bySide ? $side : 'all');
        // The same size rule can yield different page dimensions depending on the page font and line height.
        if ($usesFont) {
            $variant .= ':'.$font->face->value.':'.$font->sizePx.':'.$font->lineHeightPx;
        }

        return $this->pageStyles[$name][$position] = [$named ? $name : '', $variant, $style, $font];
    }

    private function pageColor(array $rules): string
    {
        return Color::resolve($rules['color'][1] ?? null, $this->rootColor);
    }

    public function marginsFor(
        string $name, int $index, ?TextAlignment $rootAlignment = null, ?Paper $viewport = null,
    ): array {
        [, , $rules, $font] = $this->pageStyle($name, $index);
        $pageColor = $this->pageColor($rules);
        $transform = $rules['text-transform'][1] ?? $this->rootTransform;
        $viewport ??= $this->paperFor($name, 0);
        $rootAlignment ??= $this->rootAlignment($this->document->documentElement, $viewport);
        $alignment = $this->pageAlignment($rootAlignment, $rules, $font);
        $spacing = [
            'word-spacing' => $rootAlignment->wordSpacing,
            'letter-spacing' => $rootAlignment->letterSpacing,
        ];
        $boxes = [];
        foreach (self::MARGIN_BOXES as $box => [$horizontal, $vertical]) {
            $prefix = '@'.$box.'.';
            $content = $rules[$prefix.'content'][1] ?? null;
            if ($content === null) {
                continue;
            }
            $boxFont = $font->child($rules, $this->rootFont, $prefix);
            $color = Color::resolve($rules[$prefix.'color'][1] ?? null, $pageColor);
            $background = $rules[$prefix.'background-color'][1] ?? null;
            $boxes[$box] = [
                'font' => $boxFont->face,
                'font-size' => $boxFont->sizePx,
                'line-height' => $boxFont->lineHeightPx,
                'content' => $content,
                'text-align' => $this->pageAlignment($alignment, $rules, $boxFont, $prefix, $horizontal),
                'text-transform' => $rules[$prefix.'text-transform'][1] ?? $transform,
                'vertical-align' => $rules[$prefix.'vertical-align'][1] ?? $vertical,
                'color' => $color,
                'background-color' => $background === Color::CURRENT ? $color : $background,
                'background-clip' => $rules[$prefix.'background-clip'][1] ?? 'border-box',
                'box-sizing' => $rules[$prefix.'box-sizing'][1] ?? 'content-box',
                'z-index' => $rules[$prefix.'z-index'][1] ?? 0,
                'outline' => $this->outline($rules, $boxFont, $color, $prefix),
                'decorations' => $this->marginDecorations($rules, $prefix, $color, $boxFont, $font, $viewport),
            ];
            foreach (Declarations::PAGE_DIMENSIONS as $property) {
                $boxes[$box][$property] = $this->boxLength($boxFont, $rules[$prefix.$property][1] ?? null);
            }
            foreach (['top', 'right', 'bottom', 'left'] as $i => $side) {
                foreach (['padding', 'margin'] as $property) {
                    $rule = $rules[$prefix.$property.'-'.$side] ?? null;
                    $boxes[$box][$property][] = $rule === null ? 0 : $this->boxLength($boxFont, $rule[1]);
                }
                $style = $rules[$prefix.Declarations::BORDER_STYLES[$i]][1] ?? 'none';
                $boxes[$box]['border-style'][] = $style;
                $boxes[$box]['border-color'][] = Color::resolve($rules[$prefix.Declarations::BORDER_COLORS[$i]][1] ?? null, $color);
                $boxes[$box]['border-width'][] = self::reservesBorderWidth($style)
                    ? $this->lineWidth($boxFont, $rules[$prefix.Declarations::BORDER_WIDTHS[$i]][1] ?? null)
                    : 0;
            }
            foreach ($spacing as $property => $inherited) {
                $value = ($rules[$prefix.$property][1] ?? null)?->computed($boxFont, $this->rootFont)
                    ?? ($rules[$property][1] ?? null)?->computed($font, $this->rootFont)
                    ?? $inherited;
                $boxes[$box][$property] = is_int($value) ? $value : $value->resolvePercentage($boxFont->sizePx);
            }
        }

        return [
            'reset' => $rules['counter-reset'][1] ?? [],
            'increment' => $rules['counter-increment'][1] ?? [['page', 1]],
            'set' => $rules['counter-set'][1] ?? [],
            'boxes' => $boxes,
        ];
    }

    private function pageAlignment(
        TextAlignment $parent, array $rules, ComputedFont $font, string $prefix = '', ?TextAlign $default = null,
    ): TextAlignment {
        $all = $rules[$prefix.'text-align-all'] ?? null;
        $last = $rules[$prefix.'text-align-last'] ?? null;
        $lastValue = $last === null && $default !== null ? TextAlign::Auto : ($last[1] ?? null);
        $indent = $prefix === '' ? null : (
            ($rules[$prefix.'text-indent'][1] ?? null)?->computed($font, $this->rootFont)
            ?? ($rules['text-indent'][1] ?? null)?->computed($parent->font, $this->rootFont)
        );

        return $parent->forChild([
            'font' => $font,
            'text-indent' => $indent,
            'text-align-all' => $all === null ? $default : $all[1],
            'text-align-last' => $lastValue === 'match-parent' ? null : $lastValue,
            'text-justify' => $rules[$prefix.'text-justify'][1] ?? null,
        ]);
    }

    private function marginDecorations(
        array $rules, string $prefix, string $color, ComputedFont $font, ComputedFont $page, Paper $viewport,
    ): ?TextDecoration {
        $lines = $rules[$prefix.'text-decoration-line'][1] ?? [];
        if ($lines === [] || $lines === 'inherit') {
            return null;
        }
        $style = ['color' => $color, 'text-decoration-line' => $lines];
        foreach (['text-decoration-color', 'text-decoration-style', 'text-decoration-thickness'] as $property) {
            $value = $rules[$prefix.$property][1] ?? null;
            $style[$property] = $value instanceof LengthSum
                ? $value->computed($font, $this->rootFont, $viewport) : $value;
        }
        if (in_array('underline', $lines, true)) {
            $offset = $rules[$prefix.'text-underline-offset'][1] ?? 'inherit';
            $source = $font;
            if ($offset === 'inherit') {
                $offset = $rules['text-underline-offset'][1] ?? 'inherit';
                $source = $page;
            }
            if ($offset === 'inherit') {
                $offset = $this->rootUnderlineOffset;
                $source = $this->rootFont;
            }
            $style['text-underline-offset'] = $offset instanceof LengthSum
                ? $offset->computed($source, $this->rootFont, $viewport) : $offset;
        }

        return TextDecoration::forElement($prefix, $style, new TextAlignment($font), null);
    }

    private function boxLength(ComputedFont $font, ?Length $length): Length|int|null
    {
        return $length?->isPercentage() ? $length : $this->pixels($font, $length);
    }

    private function pixels(ComputedFont $font, ?Length $length, ?int $percentOf = null): ?int
    {
        return $length === null ? null : $font->pixels($length, $this->rootFont, $percentOf);
    }

    private function lineWidth(ComputedFont $font, Length|LengthSum|null $width, ?Paper $viewport = null): int
    {
        return match (true) {
            $width instanceof LengthSum => max(0, $width->computed($font, $this->rootFont, $viewport)),
            $width instanceof Length => $font->pixels($width, $this->rootFont, viewport: $viewport),
            default => Declarations::MEDIUM_LINE_WIDTH_PX,
        };
    }

    private static function reservesBorderWidth(?string $style): bool
    {
        return $style === 'solid' || $style === 'double';
    }

    private function pageBorderWidths(array $page, ComputedFont $font): array
    {
        $paper = $this->defaults;
        $hasDefaults = $paper->hasBorder();
        $defaultStyle = $hasDefaults ? 'solid' : 'none';
        $widths = $hasDefaults
            ? [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx]
            : array_fill(0, 4, Declarations::MEDIUM_LINE_WIDTH_PX);
        foreach (Declarations::BORDER_WIDTHS as $index => $name) {
            if (!self::reservesBorderWidth($page[Declarations::BORDER_STYLES[$index]] ?? $defaultStyle)) {
                $widths[$index] = 0;
            } elseif (isset($page[$name])) {
                $widths[$index] = $this->lineWidth($font, $page[$name]);
            }
        }

        return $widths;
    }

    private function resolvePaper(array $rules, ComputedFont $font, PageOrientation $orientation): PageGeometry
    {
        $page = array_map(static fn (array $entry) => $entry[1], $rules);
        $defaults = $this->defaults;
        $width = $defaults->widthPx;
        $height = $defaults->heightPx;
        $size = $page['size'] ?? 'auto';
        if (is_array($size)) {
            $width = $this->pixels($font, $size[0]);
            $height = $this->pixels($font, $size[1]);
        } elseif (($size === 'portrait' && $width > $height) || ($size === 'landscape' && $height > $width)) {
            [$width, $height] = [$height, $width];
        }
        $top = $this->pageMargin($font, $page, 'margin-top', $height, $defaults->marginTopPx);
        $right = $this->pageMargin($font, $page, 'margin-right', $width, $defaults->marginRightPx);
        $bottom = $this->pageMargin($font, $page, 'margin-bottom', $height, $defaults->marginBottomPx);
        $left = $this->pageMargin($font, $page, 'margin-left', $width, $defaults->marginLeftPx);
        $paddingTop = $this->pixels($font, $page['padding-top'] ?? null, $height) ?? $defaults->paddingTopPx;
        $paddingRight = $this->pixels($font, $page['padding-right'] ?? null, $width) ?? $defaults->paddingRightPx;
        $paddingBottom = $this->pixels($font, $page['padding-bottom'] ?? null, $height) ?? $defaults->paddingBottomPx;
        $paddingLeft = $this->pixels($font, $page['padding-left'] ?? null, $width) ?? $defaults->paddingLeftPx;
        [$borderTop, $borderRight, $borderBottom, $borderLeft] = $this->pageBorderWidths($page, $font);
        [$width, $left, $right, $widthChange] = $this->pageAxis($font, $page, 'width', $width, $left, $right,
            $paddingLeft + $paddingRight, $borderLeft + $borderRight);
        [$height, $top, $bottom, $heightChange] = $this->pageAxis($font, $page, 'height', $height, $top, $bottom,
            $paddingTop + $paddingBottom, $borderTop + $borderBottom);

        $paper = new Paper($width, $height, 0, $top, $right, $bottom, $left,
            paddingTopPx: $paddingTop, paddingRightPx: $paddingRight,
            paddingBottomPx: $paddingBottom, paddingLeftPx: $paddingLeft,
            borderTopPx: $borderTop, borderRightPx: $borderRight, borderBottomPx: $borderBottom, borderLeftPx: $borderLeft,
            orientation: $orientation);

        return new PageGeometry($paper, $widthChange, $heightChange);
    }

    private function pageMargin(ComputedFont $font, array $page, string $edge, int $size, int $default): ?int
    {
        return array_key_exists($edge, $page) ? $this->pixels($font, $page[$edge], $size) : $default;
    }

    private function pageAxis(
        ComputedFont $font, array $page, string $axis, int $size, ?int $start, ?int $end, int $padding, int $borders,
    ): array {
        $margins = ($start ?? 0) + ($end ?? 0);
        // Percentage margins remain relative to the original sheet size when a size limit applies.
        $borderBox = ($page['box-sizing'] ?? 'content-box') === 'border-box';
        $outside = $margins + ($borderBox ? 0 : $padding + $borders);
        $length = $this->pixels($font, $page[$axis] ?? null, $size);
        $maximum = $this->pixels($font, $page['max-'.$axis] ?? null, $size);
        $minimum = $this->pixels($font, $page['min-'.$axis] ?? null, $size);
        $constrain = static function (int $available) use ($length, $minimum, $maximum): int {
            $extent = $length ?? $available;
            if ($maximum !== null) {
                $extent = min($extent, $maximum);
            }

            return $minimum === null ? $extent : max($extent, $minimum);
        };
        $used = $constrain($size - $outside);
        $change = $borderBox
            ? static fn (int $other) => $borders - $other
            : static fn (int $other) => $constrain($size - $outside + $borders - $other) - $used;

        $required = $outside + $used;
        if ($start !== null && $end !== null) {
            return [$required, $start, $end, $change];
        }

        $free = max(0, $size - $required);
        if ($start === null && $end === null) {
            if ($free % 2 !== 0) {
                throw new InvalidArgumentException(
                    'To split the remaining space equally between two automatic page margins, the number of pixels must be even.'
                    .' Adjust the sheet or content size by one pixel.',
                );
            }
            $free = intdiv($free, 2);
        }

        return [max($required, $size), $start ?? $free, $end ?? $free, $change];
    }

    public function pageName(Element|PseudoElement $element): ?string
    {
        return $element instanceof PseudoElement ? ($element->style['page'][1] ?? null)
            : ($this->styles[$element]['page'][1] ?? null);
    }

    public function stringSet(Element $element): array
    {
        return $this->styles[$element]['string-set'][1] ?? [];
    }

    public function stringAssignments(Element $element, array $pseudo = []): ?array
    {
        return GeneratedText::resolveAssignments($this->stringSet($element), $element, $this->stringNames,
            $pseudo, $this->labelCounters[$element] ?? []);
    }

    public function whiteSpaceCollapse(Element|PseudoElement $element, string $inherited): string
    {
        if ($element instanceof PseudoElement) {
            return $element->style['white-space-collapse'][1] ?? $inherited;
        }
        if ($element->localName === 'body') {
            $inherited = $this->styles[$this->document->documentElement]['white-space-collapse'][1] ?? 'collapse';
        }
        $rule = $this->styles[$element]['white-space-collapse'] ?? null;
        if ($rule === null && $element->localName === 'pre') {
            return 'preserve';
        }

        return $rule[1] ?? $inherited;
    }

    public function allowsBreak(Element $element, bool $inheritedNoWrap): bool
    {
        return !($this->styles[$element]['text-wrap-mode'][1] ?? $inheritedNoWrap);
    }

    private function elementStyle(Element $element): array
    {
        return ($this->styles[$element] ?? []) + match ($element->localName) {
            'hr' => [
                'color' => [[], '808080'],
                'margin-left' => [[], null],
                'margin-right' => [[], null],
            ] + array_fill_keys(Declarations::BORDER_STYLES, [[], 'solid'])
                + array_fill_keys(Declarations::BORDER_WIDTHS, [[], Length::parse('1px')]),
            'dd' => ['margin-left' => [[], 40]],
            'ol', 'ul', 'menu' => ['padding-left' => [[], 40]],
            'pre' => ['font-family' => [[], Font::Courier], 'text-wrap-mode' => [[], true]],
            'strong', 'b' => ['font-weight' => [[], 'bolder']],
            'em', 'i', 'cite', 'dfn', 'var', 'address' => ['font-style' => [[], 'italic']],
            'code', 'kbd', 'samp' => ['font-family' => [[], Font::Courier]],
            'abbr' => $element->hasAttribute('title') ? [
                'text-decoration-line' => [[], ['underline']],
                'text-decoration-style' => [[], 'dotted'],
            ] : [],
            'mark' => ['color' => [[], Color::BLACK], 'background-color' => [[], 'ffff00']],
            'small' => ['font-size' => [[], FontSizeKeyword::Smaller]],
            'sub', 'sup' => [
                'font-size' => [[], FontSizeKeyword::Smaller],
                'vertical-align' => [[], $element->localName === 'sub' ? 'sub' : 'super'],
            ],
            default => [],
        };
    }

    public static function isFlowRoot(?string $display): bool
    {
        return $display === 'flow-root' || $display === 'flow-root list-item';
    }

    public function hasVerticalMargin(Element|PseudoElement $element): bool
    {
        $style = $element instanceof PseudoElement ? $element->style : $this->elementStyle($element);

        return (isset($style['margin-top'][1]) && !$style['margin-top'][1]->isZero())
            || (isset($style['margin-bottom'][1]) && !$style['margin-bottom'][1]->isZero());
    }

    public function firstPageHeight(string $name): FirstPageHeight
    {
        return new FirstPageHeight($this->paperFor($name, 0)->printableHeightPx, $this->mayHavePageBorder);
    }

    private function heightKey(string $name): stdClass
    {
        if (!isset($this->pageRules[$name])) {
            $name = '';
        }
        $entry = $this->heightKeys[$name] ?? null;
        if ($entry === null) {
            try {
                $paper = $this->paperFor($name, 0);
                $size = [$paper->printableWidthPx, $paper->printableHeightPx];
                $entry = array_find($this->heightKeys, static fn (array $item) => $item[0] === $size)
                    ?? [$size, new stdClass()];
            } catch (InvalidArgumentException $error) {
                $entry = [null, $error];
            }
            // Each cached page size can retain an entire chain of ancestor heights.
            if (count($this->heightKeys) >= self::HEIGHT_CACHE_LIMIT) {
                unset($this->heightKeys[array_key_first($this->heightKeys)]);
            }
            $this->heightKeys[$name] = $entry;
        } elseif (array_key_last($this->heightKeys) !== $name) {
            unset($this->heightKeys[$name]);
            $this->heightKeys[$name] = $entry;
        }
        if ($entry[1] instanceof InvalidArgumentException) {
            throw $entry[1];
        }

        return $entry[1];
    }

    public function finishPageCandidate(string $name, ?string $firstPage): void
    {
        if ($name === '' || $name === $firstPage || !isset($this->pageRules[$name])) {
            return;
        }
        $pass = $firstPage === null ? 0 : 1;
        if (!isset($this->remainingPages[$pass])) {
            $this->remainingPages[$pass] = [];
            foreach ($this->layoutStyles() as $style) {
                $page = $style['page'][1] ?? null;
                if ($page !== null && isset($this->pageRules[$page])) {
                    $this->remainingPages[$pass][$page] = ($this->remainingPages[$pass][$page] ?? 0) + 1;
                }
            }
        }
        if (--$this->remainingPages[$pass][$name] === 0) {
            unset($this->remainingPages[$pass][$name], $this->heightKeys[$name]);
        }
    }

    public function firstPageContext(
        Element|PseudoElement $element, ?Closure $parent, ?ComputedFont $inherited = null,
    ): array {
        $style = $element instanceof PseudoElement ? $element->style : $this->elementStyle($element);
        $font = $inherited?->child($style, $this->rootFont) ?? $this->rootFont;
        if (!$this->isBlock($element)) {
            return [$parent, $font];
        }
        $height = $style['height'][1] ?? null;
        if ($height === null || ($height->isPercentage() && $parent === null)) {
            return [null, $font];
        }
        $minimum = $style['min-height'][1] ?? null;
        $maximum = $style['max-height'][1] ?? null;
        $zeroLimit = $maximum?->isZero() && (!$maximum->isPercentage() || $parent !== null);
        if (($height->isZero() || $zeroLimit) && ($minimum === null || $minimum->isZero())) {
            $zero = static fn (string $name) => new FirstPageHeight(0);
            $this->fixedHeights[$zero] = true;

            return [$zero, $font];
        }
        if (!$height->isPercentage() && !$minimum?->isPercentage() && !$maximum?->isPercentage()) {
            $parent = null;
        }
        $style = array_intersect_key($style, array_flip(self::HEIGHT_PROPERTIES));
        $borderBox = ($style['box-sizing'][1] ?? null) === 'border-box';
        $viewportBorder = false;
        foreach (['top', 'bottom'] as $side) {
            if (!$borderBox) {
                unset($style['padding-'.$side]);
            }
            $width = 'border-'.$side.'-width';
            if (!$borderBox || !self::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                unset($style[$width], $style['border-'.$side.'-style']);
            } elseif (isset($style[$width]) && $style[$width][1]->usesViewport()) {
                $viewportBorder = true;
            }
        }
        $viewportLengths = [];
        foreach ($style as $property => [, $length]) {
            if (!str_starts_with($property, 'border-') && $length instanceof Length && $length->usesViewport()) {
                $viewportLengths[$property] = $length;
            }
        }

        // An empty block can name the first page only if it generates a row.
        // Its height may depend on the candidate page's dimensions.
        $fixed = !$viewportBorder && $viewportLengths === [] && ($parent === null || isset($this->fixedHeights[$parent]));
        $resolve = function (string $name) use (
            $element, $style, $font, $parent, $viewportLengths, $viewportBorder, $fixed,
        ): FirstPageHeight {
            static $content = new WeakMap();
            $key = $fixed ? $this : $this->heightKey($name);
            if (!isset($content[$key])) {
                try {
                    $paper = $viewportBorder || $viewportLengths !== [] ? $this->paperFor($name, 0) : $this->defaults;
                    $values = $this->computedProperties($element, $style, $paper, Color::BLACK, new TextAlignment($font));
                    $content[$key] = FirstPageHeight::forBlock($values, $parent === null ? null : $parent($name),
                        $this->mayHavePageBorder ? $viewportLengths : [], $viewportBorder);
                } catch (InvalidArgumentException $error) {
                    $content[$key] = $error;
                }
            }
            if ($content[$key] instanceof InvalidArgumentException) {
                throw $content[$key];
            }

            return $content[$key];
        };
        if ($fixed) {
            $this->fixedHeights[$resolve] = true;
        }

        return [$resolve, $font];
    }

    public function reservesSpace(
        Element|PseudoElement $element,
        bool $childMargins = false,
        ?Closure $parentHeight = null,
        string $pageName = '',
        ?ComputedFont $font = null,
        ?string $firstPage = null,
    ): bool {
        $style = $element instanceof PseudoElement ? $element->style : $this->elementStyle($element);
        if ($childMargins && self::isFlowRoot($style['display'][1] ?? null)) {
            return true;
        }
        if (isset($style['marker']) && ($style['list-style-position'][1] === 'outside' || $this->hasInsideMarker($element))) {
            return true;
        }
        $percentage = false;
        $maximum = $style['max-height'][1] ?? null;
        if ($maximum?->isPercentage() && $parentHeight === null) {
            $maximum = null;
        }
        foreach (['height', 'min-height', 'padding-top', 'padding-bottom'] as $name) {
            $length = $style[$name][1] ?? null;
            if ($length === null || $length->isZero() || ($name === 'height' && $maximum?->isZero())) {
                continue;
            }
            if (!$length->isPercentage() && !($name === 'height' && $maximum?->isPercentage())) {
                return true;
            }
            $percentage = true;
        }

        foreach (['top', 'bottom'] as $side) {
            if (!self::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                continue;
            }
            $width = $style['border-'.$side.'-width'][1] ?? null;
            if ($width instanceof LengthSum) {
                $usesViewport = $width->usesViewport();
                try {
                    $viewport = $usesViewport ? $this->paperFor($firstPage ?? $pageName, 0) : null;
                    if ($this->lineWidth($font ?? $this->rootFont, $width, $viewport) > 0) {
                        return true;
                    }
                } catch (InvalidArgumentException $error) {
                    if (!$usesViewport || $firstPage !== null) {
                        throw $error;
                    }
                }
                $this->needsViewportCheck = $this->needsViewportCheck || $usesViewport;
            } elseif (!$width?->isZero()) {
                return true;
            }
        }

        if (!$percentage || $parentHeight === null) {
            return false;
        }
        $cached = $this->percentageRows[$parentHeight][$pageName] ?? null;
        if ($cached !== null && $cached[0] === $firstPage) {
            return $cached[1];
        }
        $reserves = $this->percentageReservesSpace($parentHeight, $pageName, $firstPage);
        $this->percentageRows[$parentHeight] ??= [];
        $this->percentageRows[$parentHeight][$pageName] = [$firstPage, $reserves];

        return $reserves;
    }

    private function percentageReservesSpace(Closure $parentHeight, string $pageName, ?string $firstPage): bool
    {
        try {
            $candidate = $parentHeight($pageName);
        } catch (InvalidArgumentException $error) {
            if ($firstPage === null) {
                $this->needsViewportCheck = true;
                return false;
            }
            if ($firstPage === $pageName || $parentHeight($firstPage)->height > 0) {
                throw $error;
            }

            return false;
        }
        if ($candidate->height > 0 || !$candidate->checkBorders) {
            return $candidate->height > 0;
        }
        $this->needsViewportCheck = true;
        if ($firstPage === null || $firstPage === $pageName) {
            return false;
        }
        return $candidate->rowDependsOnBorders(
            $parentHeight($firstPage), $this->pageGeometry($pageName, 0), $this->pageGeometry($firstPage, 0),
        );
    }

    public function properties(
        Element|PseudoElement $element,
        Paper $paper,
        string $parentColor = Color::BLACK,
        ?TextAlignment $parent = null,
    ): array {
        $style = $element instanceof PseudoElement ? $element->style : $this->elementStyle($element);

        return $this->computedProperties($element, $style, $paper, $parentColor, $parent ?? $this->rootDefaults);
    }

    private function computedProperties(
        Element|PseudoElement $element, array $style, Paper $paper, string $parentColor, TextAlignment $parent,
    ): array {
        $properties = [];
        $setsFont = isset($style['font-family']) || isset($style['font-weight']) || isset($style['font-style'])
            || isset($style['font-size']) || isset($style['line-height']);
        $font = $setsFont && $element !== $this->document->documentElement
            ? $parent->font->child($style, $this->rootFont) : $parent->font;
        $hasBorder = false;
        foreach (Declarations::BORDER_STYLES as $index => $name) {
            $width = Declarations::BORDER_WIDTHS[$index];
            if (self::reservesBorderWidth($style[$name][1] ?? null)) {
                $hasBorder = true;
                $style[$width] = [[], $this->lineWidth($font, $style[$width][1] ?? null, $paper)];
            } elseif (isset($style[$width])) {
                unset($style[$width]);
            }
        }
        foreach ($style as $name => [, $value]) {
            if ($name === 'max-height' && $value === null) {
                continue;
            }
            if (str_starts_with($name, 'outline-') || (!$hasBorder && str_starts_with($name, 'border-'))) {
                continue;
            }
            if ($name === 'string-set' && ($this->stringNames === []
                || !array_any($value, fn (array $set) => isset($this->stringNames[$set[0]])))) {
                continue;
            }
            if ($name === 'bookmark-label' && isset($this->labelCounters[$element])) {
                $value = $value->withCounters($this->labelCounters[$element]);
            } elseif ($name === 'overflow-wrap' && $value === null && $element === $this->document->documentElement) {
                $value = 'normal';
            } elseif ($name === 'font-size') {
                $value = $font->sizePx;
            } elseif ($name === 'font-style') {
                $value = $font->style;
            } elseif ($name === 'line-height') {
                $value = $font->lineHeightPx;
            } elseif ($name === 'overflow-clip-margin') {
                [$edge, $length] = $value;
                $value = [$edge, $length?->computed($font, $this->rootFont, $paper) ?? 0];
            } elseif ($name === 'text-align-last' && $value === 'match-parent') {
                // For text-align-last on the root element, match-parent computes to start and inherit to auto.
                $value = $element === $this->document->documentElement ? TextAlign::Left : null;
            } elseif ($value instanceof TextIndent || $value instanceof LengthSum) {
                $value = $value->computed($font, $this->rootFont, $paper);
                if ($name === 'vertical-align' && $value instanceof LengthSum) {
                    $value = $value->resolvePercentage($font->lineHeightPx);
                }
                // CSS clamps negative calculations to zero and rejects negative literals.
                if ($name === 'tab-size' && is_int($value)) {
                    $value = max(0, $value);
                }
            } elseif ($name === 'tab-size' && $value instanceof Length && $value->isNumber()) {
                $properties[$name] = $value;
                continue;
            } elseif ($value instanceof Length && $value->isPercentage() && in_array($name, ['height', 'min-height', 'max-height'], true)) {
                // Even `0%` behaves like `auto` when the containing block's height depends on its contents.
                $properties[$name] = $value;
                continue;
            } elseif ($value instanceof Length && $value->isZero()) {
                $value = 0;
            } elseif ($value instanceof Length && !$value->isPercentage()) {
                $value = $font->pixels($value, $this->rootFont, viewport: $paper);
            }
            $properties[$name] = $value;
        }
        if ($setsFont) {
            $properties['font'] = $font;
        }
        $properties['color'] = Color::resolve($properties['color'] ?? null, $parentColor);
        if (isset($style['outline-style']) || isset($style['outline-width']) || isset($style['outline-offset'])) {
            $outline = $this->outline($style, $font, $properties['color'], viewport: $paper);
            if ($outline !== null) {
                $properties['outline'] = $outline;
            }
        }
        if (($properties['background-color'] ?? null) === Color::CURRENT) {
            $properties['background-color'] = $properties['color'];
        }
        if ($hasBorder) {
            foreach (Declarations::BORDER_COLORS as $name) {
                $properties[$name] = Color::resolve($properties[$name] ?? null, $properties['color']);
            }
        }

        return $properties;
    }

    private function read(string $css, MediaMatch $media, Font $initialFont): void
    {
        $strings = [];
        // Replacing a comment with a space can introduce a descendant combinator.
        $source = Tokenizer::prepare($css, $strings);
        $css = str_replace("\v", ' ', $source);
        $offset = 0;
        $parents = [];
        while ($offset < strlen($css)) {
            if (!preg_match('/([^{}]+)\{\s*|\}\s*/A', $css, $rule, 0, $offset)) {
                throw new InvalidArgumentException('Invalid CSS rule.');
            }
            $start = $offset;
            $offset += strlen($rule[0]);
            if (!isset($rule[1])) {
                $media = array_pop($parents) ?? throw new InvalidArgumentException('Invalid CSS rule.');
                continue;
            }
            $prelude = trim($rule[1]);
            if (preg_match('/\A@media(?=\s|\(|\z)/i', $prelude)) {
                $parents[] = $media;
                $query = MediaMatch::evaluate(trim(substr($prelude, 6)), $this->defaults, $initialFont);
                $media = $query->within($media);
                continue;
            }

            if (preg_match('/\A@page(?=\s|:|\z)/i', $prelude)) {
                $this->pendingRules[] = [trim(substr($prelude, 5)), self::pageBlocks($source, $offset), $strings, $media];
                continue;
            }
            if (!preg_match('/([^{}]*)\}\s*/A', $css, $block, 0, $offset)) {
                throw new InvalidArgumentException('Invalid CSS rule.');
            }
            $offset += strlen($block[0]);

            if (preg_match('/\A@counter-style\s+(\S+)\z/i', $prelude, $parts)) {
                $name = CounterStyle::key($parts[1]);
                $this->pendingCounterStyles[] = [$name, $block[1], $strings, $media];
                continue;
            }

            $selectors = substr($source, $start, strlen($rule[1]));
            $body = substr($source, $start + strlen($rule[0]), strlen($block[1]));
            $this->pendingRules[] = [$selectors, $body, $strings, $media];
        }
        if ($parents !== []) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }
    }

    private function counterStyles(): array
    {
        // A counter style can be defined after its first use, even in a later <style> element.
        $activeNames = $allNames = [];
        foreach ($this->pendingCounterStyles as [$name, , , $media]) {
            $allNames[$name] = true;
            if ($media !== MediaMatch::None) {
                $activeNames[$name] = true;
            }
        }

        $active = $inactive = [];
        foreach ($this->pendingCounterStyles as [$name, $css, $strings, $media]) {
            if ($media === MediaMatch::None) {
                $inactive[$name] = Declarations::counterStyle($name, $css, $strings, $allNames);
            } else {
                $active[$name] = Declarations::counterStyle($name, $css, $strings, $activeNames);
            }
        }
        $this->pendingCounterStyles = [];

        $active = CounterExtension::resolve($active);

        return [$active, $inactive === [] ? $active : CounterExtension::resolve($active + $inactive)];
    }

    private function applyRules(): void
    {
        [$activeStyles, $allStyles] = $this->counterStyles();
        $markers = [];
        foreach ($this->pendingRules as [$list, $blocks, $strings, $media]) {
            $styles = $media === MediaMatch::None ? $allStyles : $activeStyles;
            if (is_string($blocks)) {
                $declarations = $generated = null;
                $validated = [];
                foreach (Selector::listFromTokens($list, $strings) as $selector) {
                    $side = $selector->pseudoElement;
                    if ($side !== null) {
                        $generated ??= Declarations::parse($blocks, DeclarationContext::PseudoElement, $strings, $styles);
                        if (!array_key_exists($side, $validated)) {
                            $validated[$side] = self::validate($generated, $side, $media !== MediaMatch::None);
                        }
                        if (str_ends_with($side, 'marker')) {
                            $markers[] = [$selector, $generated, $media];
                        } else {
                            $this->applyPseudo($selector, $generated, $media, $validated[$side]);
                        }
                        continue;
                    }
                    $declarations ??= Declarations::parse($blocks, strings: $strings, counterStyles: $styles);
                    foreach ($selector->elements($this->document) as $element) {
                        $this->apply($element, $declarations, $selector->specificity, $media);
                    }
                }
                continue;
            }
            $declarations = [];
            foreach ($blocks as [$box, $css]) {
                $parsed = $box === null ? Declarations::parse($css, DeclarationContext::Page, $strings)
                    : Declarations::marginBox($box, $css, $strings, $styles);
                array_push($declarations, ...$parsed);
            }
            $this->readPage($list, $declarations, $media);
        }
        $this->pendingRules = [];
        foreach ($this->document->querySelectorAll('[style]') as $element) {
            $strings = [];
            $css = Tokenizer::prepare($element->getAttribute('style') ?? '', $strings);
            $declarations = Declarations::parse($css, strings: $strings, counterStyles: $activeStyles);
            $this->apply($element, $declarations, [1, 0, 0, 0]);
        }
        // Block properties depend on the final display value because a later CSS rule can turn an inline element into a block or list item.
        foreach ($this->blockProperties as [$element, $property, $side]) {
            if ($side !== null) {
                if (!self::isGeneratedBlock($this->pseudo[$element][$side])) {
                    throw new InvalidArgumentException("Galley does not support {$property} on ::{$side}.");
                }
            } elseif (!$this->isBlock($element)) {
                throw new InvalidArgumentException("Unsupported CSS property on <{$element->localName}>: {$property}.");
            }
        }
        $this->blockProperties = [];
        foreach ($markers as [$selector, $generated, $media]) {
            $this->applyPseudo($selector, $generated, $media);
        }
        foreach ($this->document->querySelectorAll('ol, ul, menu, li') as $element) {
            $properties = $this->styles[$element] ?? [];
            $properties += ListHints::forElement($element, $activeStyles);
            $this->styles[$element] = $properties;
            $this->needsDocumentOrder = true;
        }
        foreach ($this->pageRules as $variants) {
            foreach ($variants as $rules) {
                foreach ($rules as [, $value]) {
                    if ($value instanceof MarginContent) {
                        $this->stringNames += $value->stringNames;
                    }
                }
            }
        }
    }

    private function applyPseudo(
        Selector $selector, array $declarations, MediaMatch $media, ?string $blockProperty = null,
    ): void {
        $side = $selector->pseudoElement;
        $markerParent = match ($side) {
            'before::marker' => 'before',
            'after::marker' => 'after',
            default => null,
        };
        foreach ($selector->elements($this->document) as $element) {
            $tag = $element->localName;
            if (($side === 'marker' && !$this->isListItem($element))
                || ($markerParent !== null && !self::isGeneratedItem($this->pseudo[$element][$markerParent] ?? []))) {
                continue;
            }
            if ($tag !== 'body' && !Markup::isContentBlock($tag) && !Markup::isInlineText($tag)) {
                throw new InvalidArgumentException("Galley cannot generate text on <{$tag}>.");
            }
            if ($media !== MediaMatch::None) {
                $rules = $this->pseudo[$element] ?? [];
                $rules[$side] ??= [];
                self::cascade($rules[$side], $declarations, $selector->specificity);
                $this->pseudo[$element] = $rules;
                if ($blockProperty !== null) {
                    $this->blockProperties[spl_object_id($element).$side] ??= [$element, $blockProperty, $side];
                }
                $content = $rules[$side]['content'][1] ?? null;
                if (self::isGeneratedItem($rules[$side])
                    || ($content instanceof GeneratedText && ($content->hasQuotes || $content->counterNames !== []))) {
                    $this->needsDocumentOrder = true;
                }
            }
        }
    }

    private function hasAutomaticStart(): bool
    {
        $automatic = static fn (array $style) => array_any(ElementCounters::effectiveResets($style),
            static fn (array $reset) => $reset[1] === null);
        foreach ($this->styles as $element) {
            if ($automatic($this->styles[$element])) {
                return true;
            }
        }
        foreach ($this->pseudo as $element) {
            if (array_any($this->pseudo[$element], $automatic)) {
                return true;
            }
        }

        return false;
    }

    private function resolveGeneratedValues(
        Element $element, ElementCounters $counters, int $depth, array $quotes,
        CounterStyle|CounterSymbols|GeneratedText|ListSymbol $listType = ListSymbol::Disc, string $position = 'outside',
    ): void {
        // Galley can read running titles from <title> and <meta> even when <head> is hidden.
        if ($element->localName === 'head') {
            if ($counters->counting) {
                return;
            }
            for ($child = $element->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
                $this->captureLabelCounters($child, $counters);
            }
            return;
        }
        $hidden = $this->hidesSubtree($element) || Markup::isMetadata($element->localName);
        if (!$hidden) {
            $properties = $this->styles[$element] ?? [];
            $item = $this->isListItem($element);
            $counters->apply($properties, $depth, $item);
        }
        // Processing a prefix or child can change the counter before Galley lays out the heading.
        if (!$counters->counting) {
            $this->captureLabelCounters($element, $counters);
        }
        if ($hidden) {
            return;
        }
        $quotes = $properties['quotes'][1] ?? $quotes;
        $listType = $properties['list-style-type'][1] ?? $listType;
        $position = $properties['list-style-position'][1] ?? $position;
        $sides = $this->pseudoElements($element);
        // The marker uses the item counter's value before ::before or a child element changes it.
        if ($item && !$counters->counting) {
            $this->attachMarker($properties, $element, $sides['marker'] ?? [],
                $counters, $depth + 1, $quotes, $listType, $position);
            $this->styles[$element] = $properties;
        }
        if ($element->localName === 'q') {
            // Authors can style quotation marks without overriding their default content.
            $sides['before']['content'] ??= [[], GeneratedText::quotation(QuoteMark::Open)];
            $sides['after']['content'] ??= [[], GeneratedText::quotation(QuoteMark::Close)];
        }
        if (isset($sides['before'])) {
            $this->resolvePseudoValues($element, $sides['before'], $sides['before::marker'] ?? [],
                $counters, $depth + 1, $quotes, $listType, $position);
        }
        for ($child = $element->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            $this->resolveGeneratedValues($child, $counters, $depth + 1, $quotes, $listType, $position);
        }
        if (isset($sides['after'])) {
            $this->resolvePseudoValues($element, $sides['after'], $sides['after::marker'] ?? [],
                $counters, $depth + 1, $quotes, $listType, $position);
        }
        $counters->leave($depth + 1);
        if (!$counters->counting && $sides !== []) {
            $this->pseudo[$element] = $sides;
        }
    }

    private function attachMarker(
        array &$properties, Element $element, array $rules, ElementCounters $counters, int $depth, array $quotes,
        CounterStyle|CounterSymbols|GeneratedText|ListSymbol $listType, string $position,
    ): void {
        if (isset($rules['content']) && $rules['content'][1] === null) {
            return;
        }
        $content = PseudoElement::content($element, $rules);
        $marker = match (true) {
            $content !== null => $this->resolveContent($content, $counters, $depth, $rules['quotes'][1] ?? $quotes),
            $listType === ListSymbol::None => null,
            $listType instanceof ListSymbol, $listType instanceof GeneratedText => $listType,
            $listType instanceof CounterSymbols => $listType->marker($counters->listNumber()),
            default => $listType->format($counters->listNumber()).'. ',
        };
        if ($marker !== null) {
            $properties['marker'] = [[], $marker];
            $properties['list-style-position'] = [[], $position];
        }
    }

    public function hasInsideMarker(Element|PseudoElement $element): bool
    {
        $style = $element instanceof PseudoElement ? $element->style : ($this->styles[$element] ?? []);
        $marker = $style['marker'][1] ?? null;
        $origin = $element instanceof PseudoElement ? $element->origin : $element;

        return $marker !== null && $style['list-style-position'][1] === 'inside'
            && (!$marker instanceof GeneratedText || $marker->expand($origin) !== '');
    }

    public function listMarker(
        Element|PseudoElement $item, array $style, ComputedFont $font, TextTransform $transform, StructureGroup $group,
    ): ?ListMarker {
        $rules = $item instanceof PseudoElement ? $item->markerRules : ($this->pseudo[$item]['marker'] ?? []);
        $content = $style['marker'];
        $inside = $style['list-style-position'] === 'inside';
        // Expanding labels before layout would store a copy of a long shared prefix for each item.
        if ($content instanceof GeneratedText) {
            $content = $content->expand($item instanceof PseudoElement ? $item->origin : $item);
            if ($inside && $content === '') {
                return null;
            }
            if (preg_match('/[^\x20-\x7e]/', $content)) {
                throw new InvalidArgumentException('Keep the list marker on one line and use only printable ASCII characters.');
            }
        }

        return new ListMarker($content, Color::resolve($rules['color'][1] ?? null, $style['color']),
            $rules === [] ? $font : $font->child($rules, $this->rootFont), $transform, $inside, $group);
    }

    private function captureLabelCounters(Element $element, ElementCounters $counters): void
    {
        $style = $this->styles[$element] ?? [];
        $names = $style['bookmark-label'][1]->counterNames ?? [];
        // Repeated assignments on the same element can share one snapshot.
        foreach ($style['string-set'][1] ?? [] as [$name, $source]) {
            if (isset($this->stringNames[$name])) {
                foreach ($source->counterNames as $counter => $nested) {
                    $names[$counter] = $nested || ($names[$counter] ?? false);
                }
            }
        }
        if ($names !== []) {
            $values = $counters->snapshot($names);
            if ($values !== []) {
                $this->labelCounters[$element] = $values;
            }
        }
    }

    private function resolvePseudoValues(
        Element $element, array &$style, array $markerRules, ElementCounters $counters, int $depth, array $quotes,
        CounterStyle|CounterSymbols|GeneratedText|ListSymbol $listType, string $position,
    ): void {
        $content = PseudoElement::content($element, $style);
        if ($content === null) {
            return;
        }
        $item = self::isGeneratedItem($style);
        $counters->apply($style, $depth, $item);
        if ($counters->counting) {
            return;
        }
        $quotes = $style['quotes'][1] ?? $quotes;
        // The marker can change the quote depth Galley uses for opening and closing quotes in the generated text.
        if ($item) {
            $this->attachMarker($style, $element, $markerRules, $counters, $depth + 1, $quotes,
                $style['list-style-type'][1] ?? $listType, $style['list-style-position'][1] ?? $position);
            $counters->leave($depth + 1);
        }
        $style['content'][1] = $this->resolveContent($content, $counters, $depth, $quotes);
    }

    private function resolveContent(
        GeneratedText $content, ElementCounters $counters, int $depth, array $quotes,
    ): GeneratedText {
        if ($content->counterNames !== []) {
            $content = $content->withCounters($counters->snapshot($content->counterNames, $depth));
        }

        return $content->hasQuotes ? $content->withQuotes($quotes, $this->quoteDepth) : $content;
    }

    public function pseudoElements(Element $element): array
    {
        return $this->pseudo[$element] ?? [];
    }

    private static function pageBlocks(string $css, int &$offset): array
    {
        $blocks = [];
        while (preg_match('/([^{}]*)([{}])\s*/A', $css, $block, 0, $offset)) {
            $offset += strlen($block[0]);
            if ($block[2] === '}') {
                $blocks[] = [null, $block[1]];

                return $blocks;
            }
            $start = strrpos($block[1], ';');
            $start = $start === false ? 0 : $start + 1;
            $box = trim(substr($block[1], $start));
            $name = strtolower(substr($box, 1));
            if (!str_starts_with($box, '@') || !isset(self::MARGIN_BOXES[$name])
                || !preg_match('/([^{}]*)\}\s*/A', $css, $inner, 0, $offset)) {
                throw new InvalidArgumentException('The CSS @page rule is invalid.');
            }
            $offset += strlen($inner[0]);
            $blocks[] = [null, substr($block[1], 0, $start)];
            $blocks[] = [$name, $inner[1]];
        }

        throw new InvalidArgumentException('The CSS @page rule is invalid.');
    }

    private function readPage(string $list, array $declarations, MediaMatch $media): void
    {
        if ($media === MediaMatch::BySize) {
            $declarations = array_filter($declarations, static fn (array $entry) => $entry[0] !== 'size');
        }
        $needsNumbers = array_any($declarations, static fn (array $entry) =>
            str_starts_with($entry[0], 'counter-') || $entry[1] instanceof MarginContent);
        foreach (explode(',', $list) as $selector) {
            $selector = trim($selector);
            if (($selector === '' && $list !== '')
                || !preg_match('/\A([^:]*+)(?::(?:first|left|right))*+\z/i', $selector, $parts)
                || ($parts[1] !== '' && !Declarations::isCustomIdentifier($parts[1]))) {
                throw new InvalidArgumentException("Unsupported CSS selector: {$selector}.");
            }

            $name = $parts[1];
            $pseudo = strtolower(substr($selector, strlen($name)));
            $first = substr_count($pseudo, ':first');
            $left = substr_count($pseudo, ':left');
            $right = substr_count($pseudo, ':right');
            if ($media === MediaMatch::None || $declarations === [] || strtolower($name) === 'auto') {
                continue;
            }

            // Galley always starts on a right-hand page.
            if ($left > 0 && ($first > 0 || $right > 0)) {
                continue;
            }
            $kind = match (true) {
                $first > 0 => 'first',
                $left > 0 => 'left',
                $right > 0 => 'right',
                default => 'all',
            };
            $this->needsPageNumbers = $this->needsPageNumbers || $needsNumbers;
            $this->pageRules[$name][$kind] ??= [];
            self::cascade($this->pageRules[$name][$kind], $declarations, [$name !== '', $first, $left + $right]);
        }
    }

    public static function rootBoxProperty(string $property): bool
    {
        return in_array($property, ['box-sizing', 'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height'], true)
            || str_starts_with($property, 'margin-') || str_starts_with($property, 'padding-')
            || str_starts_with($property, 'border-') || $property === 'outline' || str_starts_with($property, 'outline-');
    }

    private static function validate(array $declarations, Element|string $target, bool $active): ?string
    {
        $blockProperty = null;
        $element = $target instanceof Element ? $target : null;
        $tag = $element->localName ?? 'span';
        $display = Markup::defaultDisplay($tag);
        $inline = Markup::isInlineText($tag);
        $content = $inline || ($display === 'block' && $tag !== 'html');
        $block = $active && $inline ? null : $display === 'block';
        if (!$active && ($target === 'before' || $target === 'after')) {
            // Inactive rules fall outside the print cascade, so only this rule's declarations can set display.
            $rule = [];
            self::cascade($rule, $declarations, []);
            $block = self::isGeneratedBlock($rule);
        }
        foreach ($declarations as [$property, $value]) {
            if (is_string($target) && str_ends_with($target, 'marker')) {
                if (!in_array($property, ['content', 'color', 'quotes', ...Declarations::FONT_LONGHANDS], true)) {
                    throw new InvalidArgumentException("Galley does not support {$property} on ::marker.");
                }
                continue;
            }
            $supported = match ($property) {
                'content' => $element === null,
                'quotes', 'counter-reset', 'counter-increment', 'counter-set' => $display === 'block' || $display === 'inline',
                'list-style-type', 'list-style-position', 'list-style-image' => $display === 'block' || $inline,
                'display' => $display !== null && ($value === 'none' || $value === $display
                    || (($content || $tag === 'html') && in_array($value, self::BLOCK_DISPLAYS, true))
                    || ($content && in_array($value, self::LIST_DISPLAYS, true))),
                'writing-mode', 'direction', 'white-space-collapse', 'text-wrap-mode',
                'overflow-wrap', 'word-break', 'hyphens', 'hyphenate-character', 'text-transform', 'tab-size', 'color' => $display !== null,
                'text-decoration-line', 'text-decoration-color', 'text-decoration-style',
                'text-decoration-thickness', 'text-underline-offset' => $display !== null,
                'vertical-align' => $inline,
                'background-color', 'background-clip' => $content,
                'overflow-x', 'overflow-y', 'overflow-clip-margin' => $tag === 'html' || $tag === 'body' ? false : $block,
                'bookmark-level', 'bookmark-label', 'bookmark-state' => TextRole::tryFrom($tag) !== null,
                'string-set' => $element !== null && ($content
                    || (($tag === 'title' || $tag === 'meta') && $element->parentElement?->localName === 'head')),
                'font-family', 'font-weight', 'font-style', 'font-size', 'line-height' => $display === 'block' || $inline,
                'page', 'text-align-all', 'text-align-last', 'text-justify', 'text-indent',
                'letter-spacing', 'word-spacing', 'line-break' => $block,
                'print-color-adjust' => $tag === 'html',
                default => $tag === 'html' ? self::rootBoxProperty($property) : $block,
            };
            if ($supported === null) {
                $blockProperty ??= $property;
                continue;
            }
            if (!$supported) {
                if ($element === null) {
                    throw new InvalidArgumentException("Galley does not support {$property} on ::{$target}.");
                }
                throw new InvalidArgumentException("Unsupported CSS property on <{$tag}>: {$property}.");
            }
        }

        return $blockProperty;
    }

    private function apply(
        Element $element,
        array $declarations,
        array $specificity,
        MediaMatch $media = MediaMatch::AnySize,
    ): void {
        $blockProperty = self::validate($declarations, $element, $media !== MediaMatch::None);
        if ($media === MediaMatch::None) {
            return;
        }
        if ($blockProperty !== null) {
            $this->blockProperties[spl_object_id($element)] ??= [$element, $blockProperty, null];
        }

        $properties = $this->styles[$element] ?? [];
        self::cascade($properties, $declarations, $specificity);
        $this->styles[$element] = $properties;
        $display = $properties['display'][1] ?? null;
        $this->needsDocumentOrder = $this->needsDocumentOrder || in_array($display, self::LIST_DISPLAYS, true)
            || !empty($properties['bookmark-label'][1]->counterNames)
            || array_any($properties['string-set'][1] ?? [], static fn (array $set) => $set[1]->counterNames !== []);
        $this->mayHideElements = $this->mayHideElements || $display === 'none';
    }

    private static function cascade(array &$properties, array $declarations, array $specificity): void
    {
        foreach ($declarations as [$property, $value, $important]) {
            $rank = [$important, ...$specificity];
            if (!isset($properties[$property]) || $rank >= $properties[$property][0]) {
                $properties[$property] = [$rank, $value];
            }
        }
    }
}
