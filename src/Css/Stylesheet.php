<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use ArrayObject;
use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Block;
use PocketArc\Galley\Html\Disclosure;
use PocketArc\Galley\Html\ElementStrings;
use PocketArc\Galley\Html\ExternalLink;
use PocketArc\Galley\Html\InternalLink;
use PocketArc\Galley\Html\LinkNames;
use PocketArc\Galley\Html\ListHints;
use PocketArc\Galley\Html\ListMarker;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Html\TextRole;
use PocketArc\Galley\Layout\BlockWidth;
use PocketArc\Galley\Layout\LayoutTarget;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\Paper;
use PocketArc\Galley\WinAnsi;
use SplObjectStorage;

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

    private const array BOX_DEFAULTS = [
        ...Declarations::BACKGROUND_DEFAULTS,
        'margin-top' => 0, 'margin-right' => 0, 'margin-bottom' => 0, 'margin-left' => 0,
        'padding-top' => 0, 'padding-right' => 0, 'padding-bottom' => 0, 'padding-left' => 0,
        'width' => null, 'height' => null, 'min-width' => null, 'min-height' => null,
        'max-width' => null, 'max-height' => null,
        'border-top-width' => Declarations::MEDIUM_LINE_WIDTH_PX, 'border-right-width' => Declarations::MEDIUM_LINE_WIDTH_PX,
        'border-bottom-width' => Declarations::MEDIUM_LINE_WIDTH_PX, 'border-left-width' => Declarations::MEDIUM_LINE_WIDTH_PX,
        'outline-width' => Declarations::MEDIUM_LINE_WIDTH_PX, 'outline-offset' => null,
        'break-before' => PageBreak::Auto, 'break-after' => PageBreak::Auto, 'break-inside' => PageBreak::Auto,
        'margin-break' => 'auto', 'page' => null, 'contain' => null, 'content-visibility' => 'visible',
        'contain-intrinsic-width' => null, 'contain-intrinsic-height' => null,
        'box-sizing' => 'content-box',
        'border-top-style' => 'none', 'border-right-style' => 'none', 'border-bottom-style' => 'none',
        'border-left-style' => 'none', 'outline-style' => 'none',
        'border-top-color' => Color::CURRENT, 'border-right-color' => Color::CURRENT,
        'border-bottom-color' => Color::CURRENT, 'border-left-color' => Color::CURRENT, 'outline-color' => 'auto',
    ];
    private const array OVERFLOW_DEFAULTS = [
        'overflow-x' => 'visible', 'overflow-y' => 'visible',
        'overflow-clip-margin' => ['padding-box', 0], 'text-overflow' => 'clip',
    ];
    private const array BLOCK_DISPLAYS = ['block', 'flow-root'];
    private const array LIST_DISPLAYS = ['list-item', 'flow-root list-item'];

    public readonly Font $font;
    public readonly int $fontSizePx;
    public readonly int $lineHeightPx;
    public readonly string $rootColor;
    public readonly TextAlignment $rootAlignment;
    public private(set) bool $needsPageNumbers = false;
    public private(set) bool $needsViewportCheck = false;
    public private(set) PageBreak $openingBreak = PageBreak::Auto;
    public bool $startsLeft { get => $this->openingBreak === PageBreak::Left; }
    private readonly Paper $pageViewport;
    private readonly ExactViewport $exactPageViewport;
    private readonly ComputedFont $rootFont;
    private readonly array $rootBox;
    private readonly TextTransform $rootTransform;
    private readonly array $rootQuotes;
    private array $initialCounters = [];
    private readonly LengthCalculation|string $rootUnderlineOffset;
    private readonly string $rootUnderlinePosition;
    private array $pendingRules = [];
    private int $declarationOrder = 0;
    private array $pendingCounters = [];
    private array $targetTexts = [];
    private ?array $namedAnchors = null;
    private array $pendingLabels = [];
    private array $targetLabels = [];
    private ?SplObjectStorage $counterTargets = null;
    private ?SplObjectStorage $layoutTargets = null;
    private ?SplObjectStorage $links = null;
    private bool $recordingTargets = false;
    private int $generatedTargetCount = 0;
    private bool $needsPageTotal = false;
    private bool $unprintablePage = false;
    private array $counterStyles = [];
    private BookmarkCounterStyles $bookmarkStyles;
    private array $inactiveStyles = [];
    private array $pageRules = [];
    private array $nthPageSelectors = [];
    private array $numberedPageSelectors = [];
    private array $lastPageMatches = [];
    private readonly bool $nthAffectsPaper;
    public readonly bool $mayVaryByPosition;
    // Sheets with the same size and margins can have different backgrounds and margin labels.
    private array $pageStyles = [];
    private array $papers = [];
    private SplObjectStorage $styles;
    private SplObjectStorage $generated;
    private ?SplObjectStorage $disclosures = null;
    private ?SplObjectStorage $discardingSubtrees = null;
    private bool $mayHideElements;
    private bool $hasInheritedBoxProperties = false;
    private bool $needsStyleResolution = false;
    private bool $hasPageVariables = false;
    private bool $hasVariableMarginContent = false;
    private bool $hasVariableTargets = false;
    private array $marginTargets = [];
    private array $rootVariables = [];
    private array $pageStrings = [];
    private bool $hasFontRelativeColors = false;
    private bool $hasElementCounters = false;
    private bool $hasListItems = false;
    private array $blockProperties = [];
    private bool $hasAutomaticStart = false;
    // Quotation depth follows document order even when a quotation spans paragraphs.
    private int $quoteDepth = 0;
    private readonly bool $mayHavePageBorder;

    public function __construct(
        private readonly HTMLDocument $document,
        private readonly Paper $defaults,
        Font $font = Font::Courier,
        private ?array $targetValues = null,
        array $marginTargets = [],
    ) {
        $this->pageViewport = new Paper($defaults->widthPx, $defaults->heightPx, 0);
        $this->exactPageViewport = new ExactViewport($defaults->exactWidthPx, $defaults->exactHeightPx);
        $this->mayHideElements = $document->querySelector('[hidden]') !== null;
        $this->styles = new SplObjectStorage();
        // A variable can carry a quoted family name or an escape across style elements. Keep each token number
        // associated with the same string throughout the document.
        $strings = [];
        $layers = new CascadeLayer();
        foreach ($document->querySelectorAll('style') as $style) {
            $type = $style->getAttribute('type') ?? '';
            if ($type !== '' && strcasecmp($type, 'text/css') !== 0) {
                throw new InvalidArgumentException('Remove the type attribute from <style>, leave it empty or set it to "text/css".');
            }
            $media = Tokenizer::prepare($style->getAttribute('media') ?? '', $strings);
            $match = MediaMatch::evaluate($media, $defaults, $font, $strings);
            $source = Tokenizer::prepare($style->textContent, $strings);
            $this->read($source, $match, $font, $strings, $layers);
        }
        $sections = $document->querySelectorAll('details');
        foreach ($sections as $details) {
            $disclosure = new Disclosure($document, $details);
            $this->disclosures ??= new SplObjectStorage();
            $this->disclosures[$details] = $this->disclosures[$disclosure->content] = $disclosure;
        }
        $layers->order();
        [$pseudo, $pseudoBlockProperties] = $this->applyRules($strings);
        $this->mayHavePageBorder = $defaults->hasBorder() || array_any($this->pageRules, static fn (array $rules) =>
            array_any($rules, static fn (array $style) => isset($style['all']) || array_any(Declarations::BORDER_STYLES,
                static fn (string $name) => ($style[$name][1] ?? null) === 'inherit'
                    || self::reservesBorderWidth($style[$name][1] ?? null))));
        $paperSelectors = $this->indexPageSelectors();
        $this->nthAffectsPaper = $paperSelectors !== [];
        // The regular planner uses sheets 2 and 3 as the size references for each side. The cover can have a different size.
        $this->mayVaryByPosition = array_any($paperSelectors, static fn (array $selector) =>
            !str_starts_with($selector[0], 'first')
            && array_any($selector[1], static fn (AnPlusB $formula) => !$formula->repeatsBySideAfterCover()));
        foreach ($document->querySelectorAll('[style]') as $element) {
            $css = Tokenizer::prepare($element->getAttribute('style') ?? '', $strings);
            $declarations = Declarations::parse($css, strings: $strings, styles: $this->counterStyles,
                bookmarks: $this->bookmarkStyles);
            $this->apply($element, $declarations, [1, 0, 0, 0]);
        }
        $reverted = null;
        if ($this->needsStyleResolution) {
            $reverted = $this->resolveStyles($pseudo, $strings);
            if ($this->hasPageVariables) {
                $this->pageStrings = $strings;
            }
        }

        unset($this->bookmarkStyles);
        foreach ($pseudoBlockProperties as [$element, $side, $property]) {
            $rules = $pseudo[$element][$side];
            if (isset($rules[$property]) && !self::zeroSpacing($property, $rules[$property][1])
                && !in_array($rules['display'][1] ?? null, [...self::BLOCK_DISPLAYS, ...self::LIST_DISPLAYS], true)) {
                throw new InvalidArgumentException("Galley does not support {$property} on ::before or ::after.");
            }
        }

        foreach ($this->blockProperties as [$element, $property]) {
            if (isset($this->styles[$element][$property]) && !$this->isBlock($element)
                && !self::zeroSpacing($property, $this->styles[$element][$property][1])) {
                throw new InvalidArgumentException("Unsupported CSS property on <{$element->localName}>: {$property}.");
            }
        }
        $this->blockProperties = [];
        foreach ($document->querySelectorAll('ol, ul, menu, li') as $element) {
            $properties = $this->styles[$element] ?? [];
            $properties += ListHints::forElement($element, $this->counterStyles, $reverted[$element] ?? []);
            $this->styles[$element] = $properties;
            $this->checkCounterReset($properties);
        }
        foreach ($sections as $details) {
            $this->prepareDisclosure($this->disclosures[$details]);
        }
        $root = $document->documentElement;
        $style = $root === null ? [] : ($this->styles[$root] ?? []);
        // Galley resolves lengths in media queries and in the root element's font-size against the initial font.
        // Other lengths use the element's font face after the cascade.
        $this->rootFont = ComputedFont::root($style, $font);
        // The size of the first sheet can depend on the page side a child inherits.
        if ($this->hasInheritedBoxProperties) {
            foreach ($this->styleElements() as $element) {
                $style = $this->styles[$element] ?? [];
                if (!self::inheritsBoxProperties($style)) {
                    continue;
                }
                $this->inheritElementBoxProperties($style, $this->styleParent($element));
                $this->styles[$element] = $style;
            }
        }
        $this->registerTargets(null, $marginTargets);
        if ($this->needsPageNumbers) {
            foreach ($this->pageRules as $selectors) {
                foreach ($selectors as $rules) {
                    $this->registerMarginTargets($rules);
                }
            }
        }
        $this->generate($pseudo);
        // Margin boxes can use a named counter style after page selection. Keep the styles until the page's
        // variables have been resolved.
        if (!$this->hasVariableMarginContent) {
            $this->counterStyles = [];
        }
        $style = $root === null ? [] : ($this->styles[$root] ?? []);
        $this->computeColors($style, $this->rootFont);
        $this->font = $this->rootFont->face;
        $this->fontSizePx = $this->rootFont->sizePx;
        $this->lineHeightPx = $this->rootFont->lineHeightPx;
        $this->rootBox = array_intersect_key($style, self::BOX_DEFAULTS);
        $this->rootColor = Color::resolve($style['color'][1] ?? null, Color::BLACK);
        $this->rootTransform = $style['text-transform'][1] ?? TextTransform::None;
        $this->rootQuotes = $style['quotes'][1] ?? QuoteMark::DEFAULT_PAIRS;
        $this->rootUnderlineOffset = $style['text-underline-offset'][1] ?? 'auto';
        $this->rootUnderlinePosition = $style['text-underline-position'][1] ?? 'auto';
        // For text-align-last on the root, 'match-parent' resolves to 'start'
        // and 'inherit' to 'auto'.
        $last = $style['text-align-last'][1] ?? TextAlign::Auto;
        $this->rootAlignment = new TextAlignment(
            $this->rootFont,
            $style['text-align-all'][1] ?? TextAlign::Left,
            $last === 'match-parent' ? TextAlign::Left : $last,
            $style['text-justify'][1] ?? 'auto',
            $style['text-indent'][1] ?? null,
            $style['word-spacing'][1] ?? null,
            $style['letter-spacing'][1] ?? null,
            $style['line-break'][1] ?? false,
            wrapStyle: $style['text-wrap-style'][1] ?? 'auto',
            // Existing page breaks remain unless a minimum is set in the stylesheet.
            widows: isset($style['widows']) ? ($style['widows'][1] ?? 2) : 1,
            orphans: isset($style['orphans']) ? ($style['orphans'][1] ?? 2) : 1,
        );
    }

    public function initialCounters(): array
    {
        return $this->initialCounters;
    }

    private static function atKeyword(string $source, int &$offset, array $strings): ?string
    {
        if (($source[$offset] ?? '') !== '@'
            || !preg_match(Tokenizer::ESCAPABLE_IDENTIFIER_TOKEN, $source, $token, 0, $offset + 1)) {
            return null;
        }
        $offset += 1 + strlen($token[1]);

        return strtolower(Tokenizer::keyword($token[1], $strings));
    }

    public static function supportsAtRule(string $keyword, array $strings = []): bool
    {
        $offset = 0;
        $name = self::atKeyword($keyword, $offset, $strings);

        return $name !== null && $offset === strlen($keyword)
            && (in_array($name, ['media', 'supports', 'page', 'counter-style', 'layer'], true) || isset(self::MARGIN_BOXES[$name]));
    }

    public function paperFor(?string $name, int $index, bool $perSheet = false): Paper
    {
        [$key, $variant, $rules, $font] = $this->pageStyle($name, $index);
        $orientation = $rules['page-orientation'][1] ?? $this->defaults->orientation;
        $variant .= ':'.$orientation->value;

        $paper = $this->papers[$key][$variant] ??= $this->resolvePaper($rules, $font, $orientation);
        if (!$perSheet && $this->mayVaryByPosition && $index >= 3 && $name !== null) {
            // For each page name, the break planner repeats the layouts that sheets 2 and 3 would have with that name.
            $reference = $this->paperFor($name, $index % 2 === 1 ? 1 : 2);
            if ($paper->printableWidthPx !== $reference->printableWidthPx
                || $paper->printableHeightPx !== $reference->printableHeightPx) {
                throw new NonRepeatingPageSize();
            }
        }

        return $paper;
    }

    public function pageVisible(?string $name, int $index): bool
    {
        [, , $rules] = $this->pageStyle($name, $index);

        return ($rules['visibility'][1] ?? 'visible') === 'visible';
    }

    public function pageBackgroundFor(?string $name, int $index): ?string
    {
        [, , $rules] = $this->pageStyle($name, $index);
        $background = $rules['background-color'][1] ?? null;

        return $background === null ? null : Color::resolve($background, $this->pageColor($rules));
    }

    public function pageBorderColorsFor(?string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);

        $current = $this->pageColor($rules);

        return array_map(static fn (string $name) => Color::resolve($rules[$name][1] ?? null, $current),
            Declarations::BORDER_COLORS);
    }

    public function pageBorderStylesFor(?string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);
        $default = $this->defaults->hasBorder() ? 'solid' : 'none';

        return array_map(static fn (string $name) => $rules[$name][1] ?? $default, Declarations::BORDER_STYLES);
    }

    public function pageOutlineFor(?string $name, int $index): ?array
    {
        [, , $rules, $font] = $this->pageStyle($name, $index);

        return $this->outline($rules, $font, $this->pageColor($rules), viewport: $this->pageViewport);
    }

    private static function outlineColor(array $rules, string $prefix = ''): string
    {
        $color = $rules[$prefix.'outline-color'][1] ?? 'auto';
        if ($color !== 'auto') {
            return $color;
        }

        return ($rules[$prefix.'outline-style'][1] ?? null) === 'auto' ? Color::ACCENT : Color::CURRENT;
    }

    private function outline(
        array $rules,
        ComputedFont $font,
        string $current,
        string $prefix = '',
        ?Paper $viewport = null,
    ): ?array {
        $style = $rules[$prefix.'outline-style'][1] ?? 'none';
        if ($style === 'none') {
            return null;
        }
        // CSS UI says to ignore the specified width for automatic outlines. Galley chooses three pixels for
        // painting and the inset offset.
        $width = $style === 'auto' ? Declarations::MEDIUM_LINE_WIDTH_PX
            : $this->lineWidth($font, $rules[$prefix.'outline-width'][1] ?? null, $viewport);
        if ($width === 0) {
            return null;
        }
        $color = Color::resolve(self::outlineColor($rules, $prefix), $current);
        $offset = $rules[$prefix.'outline-offset'][1] ?? null;
        // The inset follows the final outline width, including changes from a later shorthand or a more specific declaration.
        $distance = match ($offset) {
            'inset' => -$width,
            null => 0,
            default => $this->linePixels($font, $offset, $viewport),
        };

        return $color === Color::TRANSPARENT ? null : [$color, $width, $distance, $style];
    }

    public function metadataStrings(): iterable
    {
        foreach ($this->document->querySelectorAll('head > title, head meta') as $element) {
            $strings = $this->unprintedStrings($element);
            if ($strings !== null) {
                yield $strings;
            }
        }
    }

    public function hiddenStrings(Element $element): ?ElementStrings
    {
        if (!$this->needsPageNumbers || ($this->styles[$element]['display'][1] ?? null) !== 'none'
            || ($element->localName !== 'body' && !Markup::isContentBlock($element->localName)
                && !Markup::isInlineText($element->localName))) {
            return null;
        }

        return $this->unprintedStrings($element);
    }

    private function unprintedStrings(Element $element): ?ElementStrings
    {
        $sources = $this->styles[$element]['string-set'][1] ?? [];
        $assignments = GeneratedText::resolveAssignments($sources, $element, $this);

        return $assignments === [] ? null : new ElementStrings($assignments, $element, $this);
    }

    public function fragmentTarget(string $fragment): ?Element
    {
        // An ID match takes precedence even when the named anchor appears first.
        $target = $this->document->getElementById($fragment);
        if ($target !== null && $target->id === $fragment) {
            return $target;
        }
        if ($this->namedAnchors === null) {
            $this->namedAnchors = [];
            foreach ($this->document->querySelectorAll('a[name]') as $anchor) {
                $this->namedAnchors[$anchor->getAttribute('name')] ??= $anchor;
            }
        }

        return $this->namedAnchors[$fragment] ?? null;
    }

    private function targetKey(Element $target): string
    {
        // A duplicate ID does not prevent a name match. Keep the named anchor's measurements separate from the first element with that ID.
        if ($target->localName === 'a' && $target->hasAttribute('name')
            && ($target->id === '' || $this->document->getElementById($target->id) !== $target)) {
            return 'name:'.$target->getAttribute('name');
        }

        return 'id:'.$target->id;
    }

    public function hasLayoutTargets(): bool
    {
        return $this->layoutTargets !== null || $this->needsPageTotal;
    }

    public function needsOnlyPageTotal(): bool
    {
        return $this->needsPageTotal && $this->layoutTargets === null;
    }

    public function mayHaveVariableTargets(): bool
    {
        return $this->hasVariableMarginContent && ($this->hasVariableTargets
            || array_any($this->rootVariables, static fn (?string $value) => stripos($value ?? '', 'target-') !== false));
    }

    public function variableMarginTargets(): array
    {
        return $this->marginTargets;
    }

    public function hasChangedInitial(array $initials): bool
    {
        $previous = $this->targetValues['initials'] ?? [];
        if ($initials === $previous) {
            return false;
        }
        foreach ($this->layoutTargets ?? [] as $element) {
            $target = $this->layoutTargets[$element];
            if ($target->initialInContent && ($initials[$target->key] ?? '') !== ($previous[$target->key] ?? '')) {
                return true;
            }
        }

        return false;
    }

    public function acceptMeasurements(array $actual): bool
    {
        // On the first pass, Galley estimates 1 for page numbers and the total sheet count, and an empty string for
        // first letters. Missing destinations produce no text on later passes.
        $expectedTotal = $this->targetValues['total'] ?? 1;
        if ($this->needsPageTotal && $actual['total'] !== $expectedTotal) {
            return false;
        }
        foreach ($this->layoutTargets ?? [] as $element) {
            $target = $this->layoutTargets[$element];
            if (!$target->pageInContent && !$target->totalInContent) {
                continue;
            }
            $expected = $this->targetValues === null ? 1 : ($this->targetValues['pages'][$target->key] ?? null);
            $number = $actual['pages'][$target->key] ?? null;
            if ($target->pageInContent && $number !== $expected) {
                return false;
            }
            if ($target->totalInContent) {
                $before = $expected === null ? null : $expectedTotal;
                $after = $number === null ? null : $actual['total'];
                if ($before !== $after) {
                    return false;
                }
            }
        }
        if ($this->hasChangedInitial($actual['initials'])) {
            return false;
        }

        // References used only in bookmark-label or string-set cannot affect the flow of body text, so Galley can
        // read them during final rendering.
        $this->targetValues = $actual;

        return true;
    }

    public function layoutTarget(Element $element): ?LayoutTarget
    {
        return $this->layoutTargets[$element] ?? null;
    }

    private function requireTarget(Element $element): LayoutTarget
    {
        $this->layoutTargets ??= new SplObjectStorage();

        return $this->layoutTargets[$element] ??= new LayoutTarget($this->targetKey($element));
    }

    public function trackTarget(string $name): ?LayoutTarget
    {
        $element = $this->fragmentTarget($name);

        return $element !== null && $this->visibleTarget($element) ? $this->requireTarget($element) : null;
    }

    public function finishLayoutTargets(
        bool $internalLinks = false, array $namedDestinations = [], bool $externalLinks = false,
    ): void {
        if ($this->unprintablePage) {
            throw new InvalidArgumentException("A character in the page reference is missing from Galley's built-in fonts.");
        }
        $this->needsPageTotal = false;
        $this->layoutTargets = null;
        foreach ($namedDestinations as $name) {
            $target = $this->trackTarget($name);
            if ($target !== null) {
                $target->names[$name] = $name;
            }
        }
        if (!$internalLinks && !$externalLinks) {
            return;
        }
        $names = new LinkNames($this->document, $this);
        foreach ($this->document->querySelectorAll('a[href]') as $anchor) {
            if (!$this->visibleTarget($anchor)) {
                continue;
            }
            $link = $internalLinks ? $this->internalLink($anchor, $names) : null;
            if ($externalLinks && $link === null) {
                $link = ExternalLink::forAnchor($anchor, $names);
            }
            if ($link !== null) {
                $this->links ??= new SplObjectStorage();
                $this->links[$anchor] = $link;
            }
        }
    }

    private function internalLink(Element $anchor, LinkNames $names): ?InternalLink
    {
        $url = $anchor->getAttribute('href') ?? '';
        $target = LocalLink::target($url, $this);
        if ($target === null) {
            return LocalLink::fallsBackToTop($url) ? new InternalLink(null, $names->forAnchor($anchor)) : null;
        }
        if (!$this->visibleTarget($target)) {
            return null;
        }

        return new InternalLink($this->requireTarget($target)->key, $names->forAnchor($anchor));
    }

    public function linkFor(Element $anchor): InternalLink|ExternalLink|null
    {
        return $this->links[$anchor] ?? null;
    }

    public function targetInitial(Element $target): string
    {
        return $this->targetValues['initials'][$this->targetKey($target)] ?? '';
    }

    public function targetCounter(Element $target, CounterReference $counter): CounterValue|string
    {
        if ($counter->isPageCounter()) {
            if ($this->targetValues === null) {
                return $this->layoutTarget($target)?->page ? new CounterValue($counter, [1]) : '';
            }
            $number = $this->targetValues['pages'][$this->targetKey($target)] ?? null;
            if ($number === null) {
                return '';
            }

            return new CounterValue($counter, [$counter->name === 'pages' ? $this->targetValues['total'] : $number]);
        }
        $levels = $this->counterTargets[$target][$counter->name] ?? null;

        return is_array($levels) ? new CounterValue($counter, $levels) : '';
    }

    public function targetText(Element $target): string
    {
        $key = $this->targetKey($target);
        if (isset($this->targetTexts[$key])) {
            return $this->targetTexts[$key];
        }
        if (!$this->visibleTarget($target)) {
            return $this->targetTexts[$key] = '';
        }

        // Read only the original text, including self-references and references to later elements.
        return $this->targetTexts[$key] = ElementStrings::plainText($target, $this);
    }

    public function isBlock(Element $element): bool
    {
        $display = $this->styles[$element]['display'][1] ?? Markup::defaultDisplay($element->localName);

        return in_array($display, [...self::BLOCK_DISPLAYS, ...self::LIST_DISPLAYS], true);
    }

    private function prepareDisclosure(Disclosure $disclosure): void
    {
        $summary = $disclosure->summary;
        $open = $disclosure->details->hasAttribute('open');
        $content = $this->styles[$disclosure->content] ?? [];
        $content['content-visibility'] ??= [[], $open ? 'visible' : 'hidden'];
        $this->styles[$disclosure->content] = $content;
        $this->mayHideElements = $this->mayHideElements || $content['content-visibility'][1] === 'hidden';
        $this->hasListItems = true;

        $properties = $this->styles[$summary] ?? [];
        if (!$summary->hasAttribute('hidden') || self::untilFound($summary)) {
            $properties['display'] ??= [[], 'list-item'];
        }
        $this->styles[$summary] = $properties + [
            // Summary markers must not advance the surrounding list counter.
            'counter-increment' => [[], [['list-item', 0]]],
            'list-style-type' => [[], $open ? ListSymbol::DisclosureOpen : ListSymbol::DisclosureClosed],
            'list-style-position' => [[], 'inside'],
        ];
    }

    private function isListItem(Element $element): bool
    {
        $display = $this->styles[$element]['display'][1] ?? null;

        return $display === null ? $element->localName === 'li' : in_array($display, self::LIST_DISPLAYS, true);
    }

    public function hidesSubtree(Element $element): bool
    {
        if (!$this->mayHideElements) {
            return false;
        }

        // Authors must be able to override [hidden] with a type selector alone.
        $display = $this->styles[$element]['display'][1] ?? null;

        return $display === 'none' || ($display === null && $element->hasAttribute('hidden') && !self::untilFound($element));
    }

    private static function untilFound(Element $element): bool
    {
        return strcasecmp($element->getAttribute('hidden') ?? '', 'until-found') === 0;
    }

    private function skipsContent(Element $element): bool
    {
        if (!$this->mayHideElements) {
            return false;
        }
        $visibility = $this->styles[$element]['content-visibility'][1] ?? null;

        return $visibility === null ? self::untilFound($element) : $visibility === 'hidden';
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
    }

    private function visibleStyles(HTMLDocument|Element $parent): iterable
    {
        foreach ($this->childNodes($parent, generated: false) as $child) {
            if (!$child instanceof Element || $this->hidesSubtree($child)) {
                continue;
            }
            if (isset($this->styles[$child])) {
                yield $this->styles[$child];
            }
            // Generated blocks can cause page breaks.
            // Pseudo-elements are absent from the document tree and cannot be selected there.
            foreach ($this->generated[$child] ?? [] as $side) {
                if ($side instanceof Element) {
                    yield $this->styles[$side];
                }
            }
            if ($child->firstElementChild !== null || isset($this->disclosures[$child])) {
                yield from $this->visibleStyles($child);
            }
        }
    }

    public function hasAvoidance(): bool
    {
        if ($this->rootAlignment->widows > 1 || $this->rootAlignment->orphans > 1) {
            return true;
        }
        foreach ($this->layoutStyles() as $style) {
            foreach ($style as $name => [, $value]) {
                if ($value === PageBreak::Avoid || (($name === 'widows' || $name === 'orphans') && $value > 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sectionRules(): array
    {
        // If the only break is before the first block, Galley can set the starting side in one pass without adding a sheet.
        $opening = $this->openingBreak->forcesPage();
        $forced = $later = $minimum = false;
        $names = ['' => ''];
        foreach ($this->layoutStyles() as $style) {
            $minimum = $minimum || isset($style['min-height']);
            $name = $style['page'][1] ?? '';
            $names[$name] = $name;
            if (($style['break-after'][1] ?? PageBreak::Auto)->forcesPage()) {
                $forced = $later = true;
            }
            if (($style['break-before'][1] ?? PageBreak::Auto)->forcesPage()) {
                $forced = true;
                $later = $later || !$opening;
                $opening = false;
            }
        }

        return [$names, $later, $forced, $minimum];
    }

    private function mayUseUnnamedPage(): bool
    {
        $root = $this->document->documentElement;
        if ($root === null || $this->pageName($root) !== null) {
            return false;
        }
        $body = $this->document->body;

        return $body === null || $this->pageName($body) === null || isset($this->generated[$root])
            || $this->containsLayout($root);
    }

    public function mayForceBreakAtAlternatingWidths(): bool
    {
        [$names, $later] = $this->sectionRules();
        if (!$this->mayUseUnnamedPage()) {
            unset($names['']);
        }
        if (!$later && count($names) <= 1) {
            return false;
        }
        // Left and right printable widths can differ in a later section even if they match in the first.
        foreach ($names as $name) {
            try {
                if ($this->paperFor($name, 1)->printableWidthPx !== $this->paperFor($name, 2)->printableWidthPx) {
                    return true;
                }
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return false;
    }

    public function needsSectionPlan(string $firstPageName = ''): bool
    {
        $sides = $this->nthAffectsPaper || $this->hasPaperRule('left') || $this->hasPaperRule('right');
        $cover = $this->nthAffectsPaper || $this->hasPaperRule('first')
            || $this->hasPaperRule($this->startsLeft ? 'first:left' : 'first:right');
        if (!$sides && !$cover) {
            return false;
        }
        [$names, , $forced, $minimum] = $this->sectionRules();
        if (!$forced && count($names) === 1) {
            return false;
        }
        // Cover size can affect how much of an element's minimum height
        // remains after a forced break.
        if ($minimum && $cover && $this->differsFromRightPage($firstPageName, 0)) {
            return true;
        }

        return $sides && array_any($names, fn (string $name) => $this->differsFromRightPage($name, 1));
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
        return array_any($this->pageRules, fn (array $rules) =>
            isset($rules[$kind]) && $this->hasPaperProperty($rules[$kind]));
    }

    private function hasPaperProperty(array $style): bool
    {
        return array_any(array_keys($style), fn (string $property) =>
            $property === 'all' || $this->affectsPaper($property) || $property === 'line-height'
            || str_starts_with($property, 'font-') || str_starts_with($property, '--'));
    }

    private function affectsPaper(string $property): bool
    {
        if ($this->mayHavePageBorder && (in_array($property, Declarations::BORDER_STYLES, true)
            || in_array($property, Declarations::BORDER_WIDTHS, true))) {
            return true;
        }

        return in_array($property, ['size', 'bleed', 'marks', 'box-sizing', 'width', 'height', 'min-width', 'max-width',
            'min-height', 'max-height'], true)
            || str_starts_with($property, 'margin-') || str_starts_with($property, 'padding-');
    }

    public function startOn(PageBreak $break): void
    {
        $this->openingBreak = $break;
    }

    private function computePageVariables(array &$style): bool
    {
        $boxes = [];
        $variablePaper = isset($style['all']);
        foreach ($style as $property => $entry) {
            if (str_starts_with($property, '@')) {
                [$box, $name] = explode('.', $property, 2);
                $boxes[$box][$name] = $entry;
                unset($style[$property]);
            } elseif (($entry[1] instanceof VariableValue || $entry[1] instanceof Rollback) && $this->affectsPaper($property)) {
                $variablePaper = true;
            }
        }

        $page = $this->computeSubstitutions($style, $this->rootVariables,
            fn (string $css) => Declarations::parse($css, page: true, strings: $this->pageStrings));
        foreach ($boxes as $box => $rules) {
            $variableContent = ($rules['content'][1] ?? null) instanceof VariableValue
                || ($rules['content'][1] ?? null) instanceof Rollback;
            $this->computeSubstitutions($rules, $page,
                fn (string $css) => Declarations::marginBox(null, $css, $this->pageStrings, $this->counterStyles));
            if ($variableContent && isset($rules['content'][1])) {
                array_push($this->marginTargets, ...$rules['content'][1]->measurements());
            }
            foreach ($rules as $name => $entry) {
                $style[$box.'.'.$name] = $entry;
            }
        }

        return $variablePaper;
    }

    private function indexPageSelectors(): array
    {
        $recurring = $paper = [];
        foreach ($this->nthPageSelectors as $key => $selector) {
            [$kind, $positions] = $selector;
            // For a fixed sheet number, we can check each remaining :nth() formula once. Side and blank-page filters
            // depend on layout.
            $fixed = array_find($positions, static fn (AnPlusB $formula) => $formula->fixedPosition() !== null);
            $number = $fixed?->fixedPosition();
            if ($number === null) {
                $recurring[$key] = $selector;
            } elseif ($number < 1 || !array_all($positions, static fn (AnPlusB $formula) => $formula->matches($number))) {
                continue;
            } else {
                $this->numberedPageSelectors[$number][$key] = [$kind, []];
            }
            if (!str_starts_with($kind, 'blank') && $this->hasPaperProperty($this->pageRules[''][$key])) {
                $paper[] = $selector;
            }
        }
        $this->nthPageSelectors = $recurring;

        return $paper;
    }

    private function pageMatches(int $index, string $side, ?string $pseudo, string $combined): array
    {
        // The page name does not affect which :nth() rules match. Galley resolves named styles separately.
        $last = $this->lastPageMatches[$combined] ?? null;
        if ($last !== null && $last[0] === $index) {
            return $last[1];
        }

        $position = $combined;
        $matches = [];
        // We can check single-sheet and recurring rules in either order because each declaration's rank includes its
        // source order.
        $selectors = $this->nthPageSelectors;
        if (isset($this->numberedPageSelectors[$index + 1])) {
            $selectors += $this->numberedPageSelectors[$index + 1];
        }
        foreach ($selectors as $key => [$kind, $positions]) {
            if (in_array($kind, ['all', $side, $pseudo, $combined], true)
                && array_all($positions, static fn (AnPlusB $formula) => $formula->matches($index + 1))) {
                $position .= ':'.$key;
                $matches[] = $this->pageRules[''][$key];
            }
        }

        $result = [$position, $matches];
        $this->lastPageMatches[$combined] = [$index, $result];

        return $result;
    }

    private function pageStyle(?string $name, int $index): array
    {
        $blank = $name === null;
        if ($blank || !isset($this->pageRules[$name])) {
            $name = '';
        }
        $left = $this->startsLeft ? 0 : 1;
        $side = $index % 2 === $left ? 'left' : 'right';
        $pseudo = $blank ? 'blank' : ($index === 0 ? 'first' : null);
        $combined = $pseudo === null ? $side : $pseudo.':'.$side;
        if ($this->nthPageSelectors === [] && !isset($this->numberedPageSelectors[$index + 1])) {
            $position = $combined;
            $matches = [];
        } else {
            [$position, $matches] = $this->pageMatches($index, $side, $pseudo, $combined);
        }
        if (isset($this->pageStyles[$name][$position])) {
            return $this->pageStyles[$name][$position];
        }

        foreach ($name === '' ? [''] : ['', $name] as $key) {
            $matches[] = $this->pageRules[$key]['all'] ?? [];
            $matches[] = $this->pageRules[$key][$side] ?? [];
            if ($pseudo !== null) {
                $matches[] = $this->pageRules[$key][$pseudo] ?? [];
                $matches[] = $this->pageRules[$key][$combined] ?? [];
            }
        }

        $style = [];
        foreach ($matches as $rules) {
            foreach ($rules as $property => $entry) {
                foreach ($entry[2] ?? [$entry] as [$rank, $value]) {
                    Rollback::add($style, $property, $rank, $value);
                }
            }
        }

        $variablePaper = $this->hasPageVariables && $this->computePageVariables($style);
        $this->inheritBoxProperties($style, $this->rootBox, $this->rootFont);
        $named = false;
        $byPosition = false;
        $bySide = false;
        $usesFont = false;
        foreach ($style as $property => [[, , , $byName, $positionCount, $sideCount], $value]) {
            if (!$this->affectsPaper($property)) {
                continue;
            }
            $named = $named || $byName;
            $byPosition = $byPosition || $positionCount > 0;
            $bySide = $bySide || $sideCount > 0;
            $usesFont = $usesFont || (($value instanceof Length || $value instanceof LengthCalculation) && $value->usesPageFont())
                || ($property === 'size' && is_array($value) && ($value[0]->usesPageFont() || $value[1]->usesPageFont()));
        }

        $font = $this->rootFont->child($style, $this->rootFont, viewport: $this->pageViewport);
        $this->computeColors($style, $font);
        // A named page or page selector can set a different variable value without changing the declaration
        // that uses it. Keep separate paper sizes when a variable sets a page dimension.
        if ($variablePaper) {
            return $this->pageStyles[$name][$position] = [$name, $position, $style, $font];
        }
        $variant = $byPosition ? $position : ($bySide ? $side : 'all');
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

    public function pageCountersFor(?string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);

        return self::pageCounters($rules);
    }

    public function marginsFor(?string $name, int $index, ?Paper $viewport = null): array
    {
        [, , $rules, $font] = $this->pageStyle($name, $index);
        $pageColor = $this->pageColor($rules);
        $alignment = $this->pageAlignment($this->rootAlignment, $rules, $font);
        $transform = $rules['text-transform'][1] ?? $this->rootTransform;
        $quotes = $rules['quotes'][1] ?? $this->rootQuotes;
        $boxes = [];
        foreach (self::MARGIN_BOXES as $box => [$horizontal, $vertical]) {
            $prefix = '@'.$box.'.';
            $content = $rules[$prefix.'content'][1] ?? null;
            if ($content === null) {
                continue;
            }
            $boxFont = $font->child($rules, $this->rootFont, $prefix, $this->pageViewport);
            $this->computeColors($rules, $boxFont, $prefix);
            $color = Color::resolve($rules[$prefix.'color'][1] ?? null, $pageColor);
            $this->inheritBoxProperties($rules, $rules, $font, $prefix);
            $background = $rules[$prefix.'background-color'][1] ?? null;
            $boxAlignment = $this->pageAlignment($alignment, $rules, $boxFont, $prefix, $horizontal);
            $counterRules = [];
            foreach (['counter-reset', 'counter-increment', 'counter-set'] as $counterProperty) {
                $entry = $rules[$prefix.$counterProperty] ?? null;
                $counterRules[$counterProperty] = $entry === null
                    ? []
                    : ($entry[1] ?? ($rules[$counterProperty][1] ?? []));
            }
            $indent = $boxAlignment->indent;
            $boxes[$box] = [
                'font' => $boxFont->face,
                'font-size' => $boxFont->sizePx,
                'line-height' => $boxFont->lineHeightPx,
                'content' => $content->resolve($this, $rules[$prefix.'quotes'][1] ?? $quotes),
                'text-align' => $boxAlignment,
                'word-spacing' => $boxAlignment->wordSpacing?->pixels(
                    $this->rootFont, $boxFont->sizePx, $this->labelViewport($rules, $prefix, 'word-spacing', $viewport),
                ) ?? 0,
                'letter-spacing' => $boxAlignment->letterSpacing?->pixels(
                    $this->rootFont, $boxFont->sizePx, $this->labelViewport($rules, $prefix, 'letter-spacing', $viewport),
                ) ?? 0,
                'text-indent' => $indent?->length->compute(
                    $boxAlignment->indentFont ?? $this->rootFont, $this->rootFont,
                    $this->labelViewport($rules, $prefix, 'text-indent', $viewport),
                ) ?? 0,
                'text-transform' => $rules[$prefix.'text-transform'][1] ?? $transform,
                'vertical-align' => $rules[$prefix.'vertical-align'][1] ?? $vertical,
                'color' => $color,
                'background-color' => $background === null ? null : Color::resolve($background, $color),
                'background-clip' => $rules[$prefix.'background-clip'][1] ?? 'border-box',
                'box-sizing' => $rules[$prefix.'box-sizing'][1] ?? 'content-box',
                'visible' => ($rules[$prefix.'visibility'][1] ?? $rules['visibility'][1] ?? 'visible') === 'visible',
                'z-index' => $rules[$prefix.'z-index'][1] ?? 0,
                'outline' => $this->outline($rules, $boxFont, $color, $prefix, $this->pageViewport),
                'decorations' => $this->marginDecorations($rules, $prefix, $color, $boxFont, $font, $viewport),
                ...$counterRules,
            ];
            foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
                $size = $rules[$prefix.$property][1] ?? null;
                $boxes[$box][$property] = $size === 'max-content' ? $size : $this->boxLength($boxFont, $size);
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
                    ? $this->lineWidth($boxFont, $rules[$prefix.Declarations::BORDER_WIDTHS[$i]][1] ?? null, $this->pageViewport)
                    : 0;
            }
        }

        return self::pageCounters($rules) + ['boxes' => $boxes];
    }

    private static function pageCounters(array $rules): array
    {
        // The automatic increment applies only to the page.
        // Margin boxes can inherit explicit increments from the page.
        $increments = $rules['counter-increment'][1] ?? [];
        if (!in_array('page', array_column($increments, 0), true)) {
            $increments[] = ['page', 1];
        }

        return [
            'reset' => $rules['counter-reset'][1] ?? [],
            'increment' => $increments,
            'set' => $rules['counter-set'][1] ?? [],
        ];
    }

    private function labelViewport(array $rules, string $prefix, string $property, ?Paper $first): ?Paper
    {
        // A single label can combine lengths inherited from html (the first page's printable area)
        // with lengths set in @page or a margin box (the full default paper dimensions).
        return isset($rules[$prefix.$property][1]) || isset($rules[$property][1]) ? $this->pageViewport : $first;
    }

    private function pageAlignment(
        TextAlignment $parent, array $rules, ComputedFont $font, string $prefix = '', ?TextAlign $default = null,
    ): TextAlignment {
        $all = $rules[$prefix.'text-align-all'] ?? null;
        $last = $rules[$prefix.'text-align-last'] ?? null;
        $lastValue = $last === null && $default !== null ? TextAlign::Auto : ($last[1] ?? null);

        return $parent->forChild([
            'font' => $font,
            'text-indent' => $rules[$prefix.'text-indent'][1] ?? null,
            'word-spacing' => $rules[$prefix.'word-spacing'][1] ?? null,
            'letter-spacing' => $rules[$prefix.'letter-spacing'][1] ?? null,
            'text-align-all' => $all === null ? $default : $all[1],
            'text-align-last' => $lastValue === 'match-parent' ? null : $lastValue,
            'text-justify' => $rules[$prefix.'text-justify'][1] ?? null,
        ]);
    }

    private function marginDecorations(
        array $rules, string $prefix, string $color, ComputedFont $font, ComputedFont $page, ?Paper $viewport,
    ): array {
        $lines = $rules[$prefix.'text-decoration-line'][1] ?? [];
        if ($lines === [] || $lines === 'inherit') {
            return [];
        }
        $style = ['color' => $color, 'text-decoration-line' => $lines];
        foreach (['text-decoration-color', 'text-decoration-style', 'text-decoration-thickness'] as $property) {
            $value = $rules[$prefix.$property][1] ?? null;
            $style[$property] = $value instanceof LengthCalculation
                ? $value->compute($font, $this->rootFont, $this->pageViewport) : $value;
        }
        if (in_array('underline', $lines, true)) {
            $style['text-underline-position'] = $rules[$prefix.'text-underline-position'][1]
                ?? $rules['text-underline-position'][1] ?? $this->rootUnderlinePosition;
            $offset = $rules[$prefix.'text-underline-offset'][1] ?? 'inherit';
            $source = $font;
            $basis = $this->pageViewport;
            if ($offset === 'inherit') {
                $offset = $rules['text-underline-offset'][1] ?? 'inherit';
                $source = $page;
            }
            if ($offset === 'inherit') {
                $offset = $this->rootUnderlineOffset;
                $source = $this->rootFont;
                $basis = $viewport;
            }
            $style['text-underline-offset'] = $offset instanceof LengthCalculation
                ? $offset->compute($source, $this->rootFont, $basis) : $offset;
        }

        return TextDecoration::forElement($prefix, $style, $font->sizePx, null)->active ?? [];
    }

    private function boxLength(ComputedFont $font, Length|LengthCalculation|int|null $length): Length|ComputedLength|int|null
    {
        if (is_int($length)) {
            return $length;
        }
        if ($length instanceof LengthCalculation) {
            return $length->compute($font, $this->rootFont, $this->pageViewport);
        }

        return $length?->isPercentage() ? $length : $this->pixels($font, $length, viewport: $this->pageViewport);
    }

    private function pixels(
        ComputedFont $font, Length|LengthCalculation|int|null $length, ?int $percentOf = null, ?Paper $viewport = null,
    ): ?int {
        if (is_int($length)) {
            return $length;
        }
        if ($length instanceof LengthCalculation) {
            return $length->pixels($font, $this->rootFont, $percentOf, $viewport);
        }

        return $length === null ? null : $font->pixels($length, $this->rootFont, $percentOf, $viewport);
    }

    private function lineWidth(
        ComputedFont $font, Length|LengthCalculation|int|null $width, ?Paper $viewport = null,
    ): int {
        return match (true) {
            $width === null => Declarations::MEDIUM_LINE_WIDTH_PX,
            is_int($width) => $width,
            default => max(0, $this->linePixels($font, $width, $viewport)),
        };
    }

    private function linePixels(ComputedFont $font, Length|LengthCalculation $length, ?Paper $viewport): int
    {
        if ($length instanceof Length) {
            return $font->pixels($length, $this->rootFont, viewport: $viewport);
        }

        $value = $length->fractions($font->sizePx, $font->face, $font->lineHeightPx, $this->rootFont, $viewport)
            ->evaluate();

        // Evaluate the full expression before snapping because fractional terms can combine or cancel.
        return $value->numerator === 0 ? 0 : $value->sign * max(1, intdiv($value->numerator, $value->denominator));
    }

    private static function reservesBorderWidth(VariableValue|Rollback|string|null $style): bool
    {
        return $style instanceof Rollback || $style instanceof VariableValue
            || in_array($style, Declarations::VISIBLE_LINE_STYLES, true);
    }

    private function defaultBorderWidths(): array
    {
        $paper = $this->defaults;

        return $paper->hasBorder()
            ? [$paper->borderTopPx, $paper->borderRightPx, $paper->borderBottomPx, $paper->borderLeftPx]
            : array_fill(0, 4, Declarations::MEDIUM_LINE_WIDTH_PX);
    }

    private function pageBorderWidths(array $page, ComputedFont $font): array
    {
        $defaultStyle = $this->defaults->hasBorder() ? 'solid' : 'none';
        $widths = $this->defaultBorderWidths();
        foreach (Declarations::BORDER_WIDTHS as $index => $name) {
            if (!self::reservesBorderWidth($page[Declarations::BORDER_STYLES[$index]] ?? $defaultStyle)) {
                $widths[$index] = 0;
            } elseif (isset($page[$name])) {
                $widths[$index] = $this->lineWidth($font, $page[$name], $this->pageViewport);
            }
        }

        return $widths;
    }

    private function resolvePaper(array $rules, ComputedFont $font, PageOrientation $orientation): Paper
    {
        $page = array_map(static fn (array $entry) => $entry[1], $rules);
        $defaults = $this->defaults;
        $width = $defaults->widthPx;
        $height = $defaults->heightPx;
        $exactWidth = $defaults->exactWidthPx;
        $exactHeight = $defaults->exactHeightPx;
        $size = $page['size'] ?? 'auto';
        if (is_array($size)) {
            [$width, $exactWidth] = $this->sheetDimension($font, $size[0]);
            [$height, $exactHeight] = $this->sheetDimension($font, $size[1]);
            if ($width <= 0 || $height <= 0) {
                throw new InvalidArgumentException('Each length in the page size descriptor must resolve to a positive pixel value.');
            }
        } elseif (($size === 'portrait' && $exactWidth->compare($exactHeight) > 0)
            || ($size === 'landscape' && $exactWidth->compare($exactHeight) < 0)) {
            [$width, $height] = [$height, $width];
            [$exactWidth, $exactHeight] = [$exactHeight, $exactWidth];
        }
        [$borderTop, $borderRight, $borderBottom, $borderLeft] = $this->pageBorderWidths($page, $font);
        $initialWidth = $width;
        $initialHeight = $height;
        [$width, $left, $right, $paddingLeft, $paddingRight] = $this->pageAxis(
            $font, $page, 'width', $width, $exactWidth, $borderLeft + $borderRight,
        );
        [$height, $top, $bottom, $paddingTop, $paddingBottom] = $this->pageAxis(
            $font, $page, 'height', $height, $exactHeight, $borderTop + $borderBottom,
        );

        $bleed = $page['bleed'] ?? ($defaults->automaticBleed ? 'auto' : $defaults->bleedPt);
        if ($bleed instanceof LengthCalculation) {
            $fraction = $this->pageFraction($font, $bleed);
            $bleed = $fraction->sign * $fraction->numerator / $fraction->denominator * Paper::POINTS_PER_PX;
        }

        return new Paper($width, $height, 0, $top, $right, $bottom, $left,
            paddingTopPx: $paddingTop, paddingRightPx: $paddingRight,
            paddingBottomPx: $paddingBottom, paddingLeftPx: $paddingLeft,
            borderTopPx: $borderTop, borderRightPx: $borderRight, borderBottomPx: $borderBottom, borderLeftPx: $borderLeft,
            orientation: $orientation,
            exactWidthPx: $width === $initialWidth ? $exactWidth : null,
            exactHeightPx: $height === $initialHeight ? $exactHeight : null,
            bleedPt: $bleed === 'auto' ? null : $bleed,
            marks: $page['marks'] ?? $defaults->marks);
    }

    private function sheetDimension(ComputedFont $font, Length|LengthCalculation $length): array
    {
        if ($length instanceof LengthCalculation) {
            $length = Length::pageLength($this->pageFraction($font, $length));
        }

        return [$font->pixels($length, $this->rootFont), $length->pagePixels];
    }

    private function pageFraction(
        ComputedFont $font, LengthCalculation $length, ?LengthScale $basis = null,
    ): LengthScale {
        return $length->fractions($font->sizePx, $font->face, $font->lineHeightPx, $this->rootFont, $this->exactPageViewport)
            ->evaluate($basis);
    }

    private function pageLength(
        ComputedFont $font, Length|LengthCalculation|int|null $length, LengthScale $basis,
    ): ?LengthScale {
        if ($length === null || is_int($length)) {
            return $length === null ? null : new LengthScale($length);
        }
        if ($length instanceof Length && $length->isPercentage()) {
            $length = LengthSum::single($length);
        }
        if ($length instanceof LengthCalculation) {
            return $this->pageFraction($font, $length, $basis);
        }

        return $length->pagePixels ?? new LengthScale($font->pixels($length, $this->rootFont, viewport: $this->pageViewport));
    }

    private function pageEdge(
        ComputedFont $font, array $page, string $edge, LengthScale $basis, int $margin, int $padding,
    ): array {
        $outer = array_key_exists('margin-'.$edge, $page)
            ? $this->pageLength($font, $page['margin-'.$edge], $basis) : new LengthScale($margin);
        if ($outer !== null) {
            // Check the sign before rounding so negative margins below half a pixel are rejected instead of becoming zero.
            Length::nonnegativeMargin($outer->sign * $outer->numerator);
        }
        $inner = $this->pageLength($font, $page['padding-'.$edge] ?? $padding, $basis);

        return [$outer, $inner === null || $inner->sign < 0 ? new LengthScale(0) : $inner];
    }

    private function pageAxis(
        ComputedFont $font, array $page, string $axis, int $size, LengthScale $basis, int $borders,
    ): array {
        $defaults = $this->defaults;
        if ($axis === 'width') {
            [$first, $before] = $this->pageEdge($font, $page, 'left', $basis, $defaults->marginLeftPx, $defaults->paddingLeftPx);
            [$last, $after] = $this->pageEdge($font, $page, 'right', $basis, $defaults->marginRightPx, $defaults->paddingRightPx);
        } else {
            [$first, $before] = $this->pageEdge($font, $page, 'top', $basis, $defaults->marginTopPx, $defaults->paddingTopPx);
            [$last, $after] = $this->pageEdge($font, $page, 'bottom', $basis, $defaults->marginBottomPx, $defaults->paddingBottomPx);
        }

        $start = $first?->rounded();
        $end = $last?->rounded();
        $paddingStart = $before->rounded();
        $paddingEnd = $after->rounded();
        $borderBox = ($page['box-sizing'] ?? 'content-box') === 'border-box';
        $outside = ($start ?? 0) + ($end ?? 0) + ($borderBox ? 0 : $borders + $paddingStart + $paddingEnd);
        $available = $borderBox || $borders === 0 ? $basis : $basis->plus(new LengthScale($borders), -1);
        foreach ($borderBox ? [$first, $last] : [$first, $last, $before, $after] as $edge) {
            if ($edge !== null && $edge->numerator !== 0) {
                $available = $available?->plus($edge, -1);
            }
        }
        $available ??= new LengthScale(max(0, $size - $outside));
        $length = $this->pageLength($font, $page[$axis] ?? null, $basis) ?? $available;
        $maximum = $this->pageLength($font, $page['max-'.$axis] ?? null, $basis);
        $minimum = $this->pageLength($font, $page['min-'.$axis] ?? null, $basis) ?? new LengthScale(0);
        if ($maximum !== null) {
            $length = LengthScale::choose('min', [$length, $maximum]);
        }
        $length = LengthScale::choose('max', [$length, $minimum, new LengthScale(0)]);

        // On portrait A4, an 80% box and two 10% margins fit exactly, but their rounded widths total 793 pixels
        // on a 794-pixel sheet.
        $required = $length->compare($available) === 0 ? $size : $outside + $length->rounded();
        if ($start !== null && $end !== null) {
            return [$required, $start, $end, $paddingStart, $paddingEnd];
        }

        $free = max(0, $size - $required);
        if ($start === null && $end === null) {
            // When centering on whole pixels, Galley assigns the extra pixel to the left or top margin.
            $start = intdiv($free + 1, 2);
            $end = $free - $start;
        }

        return [max($required, $size), $start ?? $free, $end ?? $free, $paddingStart, $paddingEnd];
    }

    public function visibleTarget(Element $target): bool
    {
        // The block can be a destination. Skipped descendants cannot be destinations.
        for ($ancestor = $target; $ancestor !== null; $ancestor = $this->styleParent($ancestor)) {
            if ($this->hidesSubtree($ancestor) || Markup::isMetadata($ancestor->localName)
                || ($ancestor !== $target && $this->skipsContent($ancestor))) {
                return false;
            }
        }

        return true;
    }

    private function hasGeneratedSource(Element $element, array $sides, string $side): bool
    {
        // Hidden boxes can supply running titles, so source visibility matters only for generated text.
        if ($this->skipsContent($element) || !$this->visibleTarget($element)) {
            return false;
        }
        if ($side === 'marker') {
            return $this->isListItem($element);
        }

        $owner = explode('::', $side, 2)[0];
        $rules = $sides[$owner] ?? [];
        $display = $rules['display'][1] ?? null;
        if ($display === 'none' || ($rules['content-visibility'][1] ?? null) === 'hidden') {
            return false;
        }
        if ($side === $owner) {
            return true;
        }
        if (!in_array($display, self::LIST_DISPLAYS, true)) {
            return false;
        }
        if (!isset($rules['content'])) {
            // Quotations have both a prefix and a suffix by default.
            return $element->localName === 'q';
        }
        $content = $rules['content'][1];

        return $content instanceof GeneratedText && $content->generatesBox($element);
    }

    private function registerMarginTargets(array $rules): void
    {
        foreach ($rules as $entry) {
            foreach ($entry[2] ?? [$entry] as [, $value]) {
                if ($value instanceof MarginContent) {
                    $this->registerTargets(null, $value->measurements());
                } elseif ($value instanceof VariableValue && !$this->hasVariableTargets && $value->mayReferenceTarget()) {
                    $this->hasVariableTargets = true;
                }
            }
        }
    }

    private function registerTargets(?Element $source, array $references, bool $inContent = false): void
    {
        foreach ($references as $reference) {
            $target = $reference->element($source, $this);
            if ($target === null || !$this->visibleTarget($target)) {
                continue;
            }
            if ($reference->source === TextSource::FirstLetter || $reference->counter?->isPageCounter()) {
                $request = $this->requireTarget($target);
                if ($reference->source === TextSource::FirstLetter) {
                    $request->requestInitial($inContent);
                } else {
                    $request->requestPage($inContent, total: $reference->counter->name === 'pages');
                }
                continue;
            }
            $this->counterTargets ??= new SplObjectStorage();
            $names = $this->counterTargets[$target] ??= new ArrayObject();
            $names[$reference->counter->name] = $reference->counter->name;
        }
    }

    private function generate(SplObjectStorage $pseudo): void
    {
        $this->generated = new SplObjectStorage();
        foreach ($pseudo as $element) {
            $sides = $pseudo[$element];
            foreach ($sides as $side => $rules) {
                $content = $rules['content'][1] ?? null;
                if ($content instanceof GeneratedText) {
                    $content->validateLeader($side);
                    $references = $content->targets($element);
                    if ($references !== [] && $this->hasGeneratedSource($element, $sides, $side)) {
                        $this->registerTargets($element, $references, inContent: true);
                    }
                }
            }
        }
        foreach ($this->styles as $element) {
            $properties = $this->styles[$element];
            if ($this->needsPageNumbers && ($properties['white-space-collapse'][1] ?? null) === 'discard') {
                $this->discardingSubtrees ??= new SplObjectStorage();
                for ($parent = $element; $parent !== null && !isset($this->discardingSubtrees[$parent]);
                    $parent = $this->styleParent($parent)) {
                    $this->discardingSubtrees[$parent] = true;
                }
            }
            if (isset($properties['bookmark-label'])) {
                $this->registerTargets($element, $properties['bookmark-label'][1]->targets($element));
            }
            foreach ($properties['string-set'][1] ?? [] as [, $text]) {
                $this->registerTargets($element, $text->targets($element));
            }
        }
        $root = $this->document->documentElement;
        if ($root === null || (count($pseudo) === 0 && $this->counterTargets === null && !$this->hasListItems
            && (!$this->hasElementCounters || !$this->needsPageNumbers)
            && $this->document->querySelector('q, ol, ul, menu') === null)) {
            return;
        }

        // Pagination can process the same element more than once.
        // Resolve counters once in document order before measuring lines.
        $counters = new ElementCounters($this->hasAutomaticStart);
        // Both passes must visit the same visible boxes in the same order because later increments determine the automatic starting value.
        if ($counters->counting) {
            $this->generateSubtree($root, $pseudo, $counters, 0, QuoteMark::DEFAULT_PAIRS);
            $counters->finishCounting();
        }
        if ($this->counterTargets !== null) {
            // Both passes must start with the same reversed counters so forward references
            // use the target's counters before link output.
            $this->recordingTargets = true;
            $this->generateSubtree($root, $pseudo, clone $counters, 0, QuoteMark::DEFAULT_PAIRS);
            $this->recordingTargets = false;
        }
        $this->generateSubtree($root, $pseudo, $counters, 0, QuoteMark::DEFAULT_PAIRS);
        $this->resolveLabels();
    }

    private function generateSubtree(
        Element $element, SplObjectStorage $pseudo, ElementCounters $counters, int $depth, array $quotes,
        CounterStyle|CounterSymbols|ListSymbol|string $listType = ListSymbol::Disc, string $position = 'outside',
    ): bool {
        $hidden = $this->hidesSubtree($element);
        $properties = $this->styles[$element] ?? [];
        $item = $this->isListItem($element);
        if (!$hidden) {
            $counters->apply($properties, $depth, $item);
            if ($depth === 0 && !$counters->counting && !$this->recordingTargets) {
                $this->initialCounters = $counters->rootValues();
            }
            if ($this->recordingTargets && isset($this->counterTargets[$element])) {
                // Capture only the requested counters after updating the target and before processing its marker or prefix.
                $names = $this->counterTargets[$element];
                foreach ($names as $name) {
                    $names[$name] = $counters->levels($name);
                }
            }
        }
        // The label must use the counter value before the prefix or a child can change it.
        if (!$counters->counting && !$this->recordingTargets
            && (isset($properties['bookmark-label']) || isset($properties['string-set']))) {
            if (isset($properties['bookmark-label'])) {
                $properties['bookmark-label'][1] = $properties['bookmark-label'][1]->capture($counters, $element);
            }
            foreach ($properties['string-set'][1] ?? [] as $index => [, $source]) {
                $properties['string-set'][1][$index][1] = $source->capture($counters, $element);
            }
            $this->styles[$element] = $properties;
        }
        // The block remains in the layout and retains its own counters when its contents are hidden.
        if ($hidden || $this->skipsContent($element)) {
            return false;
        }
        if (self::usedContainment($properties)?->style) {
            // The element's own counter changes apply in the surrounding scope before
            // descendants and generated content enter the nested scope.
            $counters->containStyle($depth + 1);
            $outerQuotes = $this->quoteDepth;
        }
        $quotes = $properties['quotes'][1] ?? $quotes;
        $listType = $properties['list-style-type'][1] ?? $listType;
        $position = $properties['list-style-position'][1] ?? $position;
        $rules = $pseudo[$element] ?? [];
        // The counter values for ::marker must exclude changes made by ::before.
        if ($item && !$counters->counting) {
            $target = $this->layoutTarget($element);
            $this->attachMarker($properties, $element, $rules['marker'] ?? [], $listType, $position, $counters, $depth + 1, $quotes, $target);
            if ($target !== null) {
                $this->layoutTargets[$element] = $target;
            }
            $this->styles[$element] = $properties;
        }
        if ($element->localName === 'q') {
            // Authors can style a quotation mark without overriding its default content.
            $rules['before']['content'] ??= [[], GeneratedText::quotation(QuoteMark::Open)];
            $rules['after']['content'] ??= [[], GeneratedText::quotation(QuoteMark::Close)];
        }
        $sides = [];
        if (isset($rules['before'])) {
            $sides['before'] = $this->generateSide($element, $rules['before'], $rules['before::marker'] ?? [],
                $counters, $depth + 1, $quotes, $listType, $position);
        }
        $hasGeneratedChild = false;
        if ($element->firstElementChild !== null || isset($this->disclosures[$element])) {
            foreach ($this->childNodes($element, generated: false) as $child) {
                if ($child instanceof Element
                    && $this->generateSubtree($child, $pseudo, $counters, $depth + 1, $quotes, $listType, $position)) {
                    $hasGeneratedChild = true;
                }
            }
        }
        if (isset($rules['after'])) {
            $sides['after'] = $this->generateSide($element, $rules['after'], $rules['after::marker'] ?? [],
                $counters, $depth + 1, $quotes, $listType, $position);
        }
        $counters->leave($depth + 1);
        if (isset($outerQuotes)) {
            $this->quoteDepth = $outerQuotes;
        }

        foreach ($sides as $name => $side) {
            if (is_array($side)) {
                $label = new TargetLabel($element, $name);
                $this->pendingLabels[$label->key] = [$label, ...$side];
                $hasGeneratedChild = true;
                unset($sides[$name]);
            } elseif ($side === null) {
                unset($sides[$name]);
            }
        }
        if ($sides === [] && !$hasGeneratedChild) {
            return false;
        }
        $this->generated[$element] = $sides;

        return true;
    }

    private function expand(
        array $parts, ElementCounters $counters, int $depth, array $quotes, ?LayoutTarget &$target,
    ): string|array {
        foreach ($parts as $index => $part) {
            if (!$part instanceof CounterReference || !$part->isPageCounter()) {
                continue;
            }
            if ($part->name === 'pages') {
                $this->needsPageTotal = true;
                $number = $this->targetValues['total'] ?? 1;
            } else {
                // Each measurement pass recreates generated span nodes, so Galley matches anonymous layout targets
                // across passes by numbering them in generation order.
                $this->layoutTargets ??= new SplObjectStorage();
                $target ??= new LayoutTarget('generated:'.$this->generatedTargetCount++);
                $target->requestPage(inContent: true);
                $number = $this->targetValues['pages'][$target->key] ?? 1;
            }
            $parts[$index] = new CounterValue($part, [$number]);
        }

        return GeneratedText::expand($parts, $counters, $depth, $quotes, $this->quoteDepth, $this->unprintablePage);
    }

    private function attachMarker(
        array &$properties, Element $element, array $rules, CounterStyle|CounterSymbols|ListSymbol|string $style,
        string $position, ElementCounters $counters, int $depth, array $quotes, ?LayoutTarget &$target,
    ): void {
        $marker = $this->markerContent($element, $rules, $style, $counters, $depth, $quotes, $target);
        if ($marker !== null) {
            unset($rules['content']);
            $properties['marker'] = [[], [$marker, $rules, $position === 'inside']];
        }
    }

    private function markerContent(
        Element $element, array $rules, CounterStyle|CounterSymbols|ListSymbol|string $style,
        ElementCounters $counters, int $depth, array $quotes, ?LayoutTarget &$target,
    ): string|array|ListSymbol|null {
        $content = isset($rules['content']) ? $rules['content'][1] : 'normal';
        if ($content === null) {
            return null;
        }
        $parts = $content instanceof GeneratedText ? $content->pseudoParts($element, $this) : null;
        if ($this->recordingTargets) {
            $counters->observeReads($parts ?? [], $depth);

            return null;
        }
        $text = $parts === null ? null
            : $this->expand($parts, $counters, $depth, $rules['quotes'][1] ?? $quotes, $target);
        if ($text === null) {
            if ($style instanceof ListSymbol) {
                return $style === ListSymbol::None ? null : $style;
            }
            $text = match (true) {
                is_string($style) => $style,
                $style instanceof CounterSymbols => $style->marker($counters->listNumber()),
                default => $style->format($counters->listNumber()).'. ',
            };
            GeneratedText::checkLength(strlen($text));
        }
        return is_array($text) ? $text : self::markerText($text);
    }

    private static function markerText(string $text): string
    {
        $text = WinAnsi::compose($text);
        if (preg_match(WinAnsi::NONPRINTING, $text) !== 0) {
            throw new InvalidArgumentException('Keep the list marker on one line and use only supported printable characters.');
        }

        return WinAnsi::encode($text);
    }

    private function generateSide(
        Element $element, array $rules, array $markerRules, ElementCounters $counters, int $depth, array $quotes,
        CounterStyle|CounterSymbols|ListSymbol|string $listType, string $position,
    ): string|array|Element|null {
        $content = $rules['content'][1] ?? null;
        if (!$content instanceof GeneratedText || ($rules['display'][1] ?? null) === 'none') {
            return null;
        }
        // If a typed attr() refers to a missing attribute and has no fallback,
        // Galley omits the box and skips its counter changes.
        $hidden = ($rules['content-visibility'][1] ?? null) === 'hidden';
        $parts = $content->pseudoParts($element, $this, $hidden);
        if ($parts === null) {
            return null;
        }
        $item = in_array($rules['display'][1] ?? null, self::LIST_DISPLAYS, true);
        $counters->apply($rules, $depth, $item);
        if ($counters->counting) {
            return null;
        }
        if (self::inheritsBoxProperties($rules)) {
            $this->inheritElementBoxProperties($rules, $element);
        }
        $this->mayHideElements = $this->mayHideElements || $hidden;
        $quotes = $rules['quotes'][1] ?? $quotes;
        // A generated list item and its marker share a layout target because they start on the same sheet.
        $target = null;
        // A generated item's marker can change the quote depth before the item's text is rendered.
        if ($item && !$hidden) {
            $beforeMarker = $this->quoteDepth;
            $this->attachMarker($rules, $element, $markerRules, $rules['list-style-type'][1] ?? $listType,
                $rules['list-style-position'][1] ?? $position, $counters, $depth + 1, $quotes, $target);
            $counters->leave($depth + 1);
            if (self::usedContainment($rules)?->style) {
                $this->quoteDepth = $beforeMarker;
            }
        }
        if ($this->recordingTargets) {
            $counters->observeReads($parts, $depth);

            return null;
        }
        if ($content->leader !== null) {
            if ($item || in_array($rules['display'][1] ?? null, self::BLOCK_DISPLAYS, true)) {
                throw new InvalidArgumentException('Use leader() in an inline ::after pseudo-element. Put a label after leader().');
            }
            $rules['leader'] = [[], $content->leader];
        }
        $text = $this->expand($parts, $counters, $depth, $quotes, $target);
        unset($rules['content'], $rules['quotes'], $rules['counter-reset'], $rules['counter-increment'], $rules['counter-set']);
        if (!$item && !in_array($rules['display'][1] ?? null, self::BLOCK_DISPLAYS, true)) {
            unset($rules['display']);
        }

        return is_array($text) ? [$text, $rules, $target] : $this->makeSide($text, $rules, $target);
    }

    private function makeSide(
        string $text, array $rules, ?LayoutTarget $target, int $leaderAt = 0,
    ): string|Element|null {
        // Even an unstyled inline suffix can start on a later sheet than its originating element.
        if ($rules === [] && $target === null) {
            return $text === '' ? null : $text;
        }
        // CSS selectors for document elements must never match the generated span.
        $span = $this->document->createElement('span');
        if ($leaderAt > 0) {
            // Separate text nodes let references include the label without the repeated pattern.
            $span->appendChild($this->document->createTextNode(substr($text, 0, $leaderAt)));
            $span->appendChild($this->document->createTextNode(substr($text, $leaderAt)));
        } else {
            $span->textContent = $text;
        }
        $this->styles[$span] = $rules;
        if ($target !== null) {
            $this->layoutTargets[$span] = $target;
        }

        return $span;
    }

    public function targetLabel(TargetLabel $label): string
    {
        if (isset($this->targetLabels[$label->key])) {
            return $this->targetLabels[$label->key];
        }
        $side = $this->generated[$label->element][$label->side] ?? '';

        return $this->targetLabels[$label->key] = MarginContent::normalize(is_string($side) ? $side : $side->textContent);
    }

    private function labelText(array $parts, ?int &$leaderAt = null): string
    {
        $text = '';
        foreach ($parts as $part) {
            if ($part instanceof LeaderPattern) {
                $leaderAt = strlen($text);
                continue;
            }
            $fragment = is_string($part) ? $part : $this->targetLabel($part);
            GeneratedText::checkLength(strlen($text) + strlen($fragment));
            $text .= $fragment;
        }

        return $text;
    }

    private function resolveLabels(): void
    {
        // Resolve each prefix and suffix once, and track each reference chain to detect cycles.
        $stack = [];
        while ($this->pendingLabels !== []) {
            $key = array_key_last($stack) ?? array_key_last($this->pendingLabels);
            $stack[$key] ??= 0;
            [$label, $parts, $rules, $target] = $this->pendingLabels[$key];
            while ($stack[$key] < count($parts)) {
                $part = $parts[$stack[$key]++];
                if (!$part instanceof TargetLabel || !isset($this->pendingLabels[$part->key])) {
                    continue;
                }
                if (isset($stack[$part->key])) {
                    throw new InvalidArgumentException('A generated prefix or suffix refers to itself through target-text().');
                }
                $stack[$part->key] = 0;
                continue 2;
            }
            $leaderAt = 0;
            $text = $this->labelText($parts, $leaderAt);
            $side = $this->makeSide($text, $rules, $target, $leaderAt);
            if ($side !== null) {
                $sides = $this->generated[$label->element];
                $sides[$label->side] = $side;
                $this->generated[$label->element] = $sides;
            }
            unset($this->pendingLabels[$key], $stack[$key]);
        }
    }

    public function childNodes(HTMLDocument|Element $parent, bool $generated = true): iterable
    {
        // Hidden content leaves the content box's borders and padding visible.
        if ($parent instanceof Element && $this->skipsContent($parent)) {
            return [];
        }
        $sides = $generated ? ($this->generated[$parent] ?? []) : [];
        $disclosure = $this->disclosures[$parent] ?? null;
        if ($disclosure === null) {
            $children = $parent->childNodes;
        } elseif ($parent === $disclosure->details) {
            $children = [$disclosure->summary, $disclosure->content];
        } else {
            $children = $disclosure->contents();
        }

        return $sides === [] ? $children : $this->withGeneratedText($children, $sides);
    }

    private function withGeneratedText(iterable $children, array $sides): iterable
    {
        if (isset($sides['before'])) {
            yield $this->generatedNode($sides['before']);
        }
        foreach ($children as $child) {
            yield $child;
        }
        if (isset($sides['after'])) {
            yield $this->generatedNode($sides['after']);
        }
    }

    private function generatedNode(string|Element $side): Text|Element
    {
        return is_string($side) ? $this->document->createTextNode($side) : $side;
    }

    private function generatedLabels(Element $element): array
    {
        return array_map(static fn (string|Element $side) => MarginContent::normalize(
            is_string($side) ? $side : $side->textContent,
        ), $this->generated[$element] ?? []);
    }

    private static function usedContainment(array $style): ?Containment
    {
        $contain = $style['contain'][1] ?? null;

        return ($style['content-visibility'][1] ?? null) === 'auto'
            ? Containment::content($contain->inlineSize ?? false) : $contain;
    }

    public function canvasSource(Element $root, ?Element $body): ?Element
    {
        if (isset($this->rootBox['background-color'][1])) {
            return $root;
        }
        if ($body === null || !isset($this->styles[$body]['background-color'][1])
            || self::usedContainment($this->rootBox) !== null || self::usedContainment($this->styles[$body]) !== null) {
            return null;
        }

        return $body;
    }

    public function containsLayout(Element $element): bool
    {
        return self::usedContainment($this->styles[$element] ?? [])?->layout && $this->isBlock($element);
    }

    public function pageBreak(Element $element, string $property): PageBreak
    {
        return $this->styles[$element][$property][1] ?? PageBreak::Auto;
    }

    public function pageName(Element $element): ?string
    {
        return $this->styles[$element]['page'][1] ?? null;
    }

    public function whiteSpaceCollapse(Element $element, string $inherited): string
    {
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

    private function styleElements(): iterable
    {
        foreach ($this->document->querySelectorAll('*') as $element) {
            yield $element;
            if ($element->localName === 'details') {
                yield $this->disclosures[$element]->content;
            }
        }
    }

    private function styleParent(Element $element): ?Element
    {
        $parent = $element->parentElement;
        if ($this->disclosures === null) {
            return $parent;
        }
        if ($parent === null) {
            return $this->disclosures[$element]->details ?? null;
        }
        // The summary inherits from the disclosure. Its siblings inherit through the content box.
        if ($parent->localName === 'details' && $this->disclosures[$parent]->summary !== $element) {
            return $this->disclosures[$parent]->content;
        }

        return $parent;
    }

    private function inheritedDisplay(?Element $parent): ?string
    {
        if ($parent === null) {
            // CSS blockification turns the root element's initial inline display into block.
            return 'block';
        }
        if ($this->hidesSubtree($parent)) {
            return 'none';
        }

        return $this->styles[$parent]['display'][1] ?? match (true) {
            $parent->localName === 'li',
            $parent->localName === 'summary' && ($this->disclosures[$parent->parentElement]->summary ?? null) === $parent
                => 'list-item',
            default => Markup::defaultDisplay($parent->localName),
        };
    }

    private function resolveStyles(SplObjectStorage $pseudo, array $strings): SplObjectStorage
    {
        // Substitution results are inherited by child elements. If a child dependency changes, the inherited
        // value remains the parent's value.
        $parse = fn (string $css) => Declarations::parse($css, strings: $strings,
            styles: $this->counterStyles, bookmarks: $this->bookmarkStyles);
        $parsePseudo = fn (string $css) => Declarations::parse($css, strings: $strings,
            styles: $this->counterStyles, pseudo: true, bookmarks: $this->bookmarkStyles);
        $reverted = new SplObjectStorage();
        $inherited = new SplObjectStorage();
        foreach ($this->styleElements() as $element) {
            $parent = $this->styleParent($element);
            $values = $parent === null ? [] : ($inherited[$parent] ?? []);
            $source = $element->parentElement;
            if ($source !== null && $element->nextElementSibling === null) {
                unset($inherited[$source]);
                if ($source->localName === 'details') {
                    unset($inherited[$this->disclosures[$source]->content]);
                }
            }
            $contentBox = $parent !== null && $source === null;
            if (isset($this->styles[$element])) {
                $style = $this->styles[$element];
                $display = $style['display'][1] ?? null;
                $deferredDisplay = $display === 'inherit' || $display instanceof VariableValue
                    || $display instanceof Rollback || isset($style['all']);
                $ignored = [];
                $values = $this->computeSubstitutions($style, $values, $contentBox ? $parsePseudo : $parse,
                    $ignored, $element->localName);
                if ($ignored !== [] && in_array($element->localName, ['ol', 'ul', 'menu', 'li'], true)) {
                    $reverted[$element] = $ignored;
                }
                if ($deferredDisplay && isset($style['display'])) {
                    if ($style['display'][1] === 'inherit') {
                        $style['display'][1] = $this->inheritedDisplay($parent);
                    }
                    $this->validate([['display', $style['display'][1]]], $element, true);
                }
                $this->styles[$element] = $style;
                $this->checkElementStyle($style);
            }
            if ($parent === null && $this->hasPageVariables) {
                $this->rootVariables = $values;
            }
            if ($contentBox && $parent->firstElementChild === null) {
                unset($inherited[$parent]);
            } elseif ($values !== []
                && ($contentBox || $element->firstElementChild !== null || $element->localName === 'details')) {
                $inherited[$element] = $values;
            }
            if (!isset($pseudo[$element])) {
                continue;
            }
            $sides = $pseudo[$element];
            foreach (['before', 'after', 'marker'] as $side) {
                $origin = $values;
                if (isset($sides[$side])) {
                    $origin = $this->computeSubstitutions($sides[$side], $values, $parsePseudo);
                    if (($sides[$side]['display'][1] ?? null) === 'inherit') {
                        $sides[$side]['display'][1] = $this->inheritedDisplay($element);
                    }
                }
                if (isset($sides[$side.'::marker'])) {
                    $this->computeSubstitutions($sides[$side.'::marker'], $origin, $parsePseudo);
                }
            }
            $pseudo[$element] = $sides;
        }

        return $reverted;
    }

    private function computeSubstitutions(
        array &$style, array $inherited, Closure $parse, array &$reverted = [], ?string $tag = null,
    ): array {
        if (isset($style['all'])) {
            Rollback::expandAll($style, $tag);
        }
        $values = CustomProperties::compute($style, $inherited, $parse, $reverted);
        $this->checkCounterReset($style);
        $this->hasFontRelativeColors = $this->hasFontRelativeColors
            || array_any($style, static fn (array $entry) => $entry[1] instanceof FontRelativeColor);

        return $values;
    }

    private function computeColors(array &$style, ComputedFont $font, string $prefix = ''): void
    {
        if (!$this->hasFontRelativeColors) {
            return;
        }
        foreach (['color', 'background-color', 'text-decoration-color', 'outline-color', ...Declarations::BORDER_COLORS] as $name) {
            $value = $style[$prefix.$name][1] ?? null;
            if ($value instanceof FontRelativeColor) {
                $color = $value->atSize($font->sizePx);
                $style[$prefix.$name][1] = $name === 'background-color' && $color === Color::TRANSPARENT ? null : $color;
            }
        }
    }

    private function elementFont(Element $element): ComputedFont
    {
        $path = [];
        for ($node = $element; $node !== null && $node !== $this->document->documentElement; $node = $this->styleParent($node)) {
            $path[] = $node;
        }
        $font = $this->rootFont;
        foreach (array_reverse($path) as $node) {
            $font = $this->childFont($node, $font);
        }

        return $font;
    }

    private function inheritableStyle(Element $element): array
    {
        $style = $this->styles[$element] ?? [];
        if ($this->hasFontRelativeColors && array_any($style, static fn (array $entry) => $entry[1] instanceof FontRelativeColor)) {
            $this->computeColors($style, $this->elementFont($element));
            $this->styles[$element] = $style;
        }

        return $this->elementStyle($element);
    }

    private static function inheritsBoxProperties(array $style): bool
    {
        foreach ($style as $name => $entry) {
            if ($entry[1] === 'inherit' && array_key_exists($name, self::BOX_DEFAULTS)) {
                return true;
            }
        }

        return false;
    }

    private function inheritElementBoxProperties(array &$style, ?Element $source): void
    {
        $parent = $source === null ? null : $this->inheritableStyle($source);
        $this->inheritBoxProperties($style, $parent, $source);
    }

    private function inheritBoxProperties(
        array &$style, ?array $parent, Element|ComputedFont|null $source, string $prefix = '',
    ): void {
        $page = $source instanceof ComputedFont;
        $paperDefaults = [];
        if ($prefix !== '') {
            $paper = $this->defaults;
            $paperDefaults = [
                'margin-top' => $paper->marginTopPx, 'margin-right' => $paper->marginRightPx,
                'margin-bottom' => $paper->marginBottomPx, 'margin-left' => $paper->marginLeftPx,
                'padding-top' => $paper->paddingTopPx, 'padding-right' => $paper->paddingRightPx,
                'padding-bottom' => $paper->paddingBottomPx, 'padding-left' => $paper->paddingLeftPx,
            ];
            if ($paper->hasBorder()) {
                $paperDefaults += array_combine(Declarations::BORDER_WIDTHS, $this->defaultBorderWidths())
                    + array_fill_keys(Declarations::BORDER_STYLES, 'solid');
            }
        }
        foreach (self::BOX_DEFAULTS as $name => $initial) {
            if (($style[$prefix.$name][1] ?? null) !== 'inherit') {
                continue;
            }
            $value = match (true) {
                $parent === null => $initial,
                $name === 'outline-color' => self::outlineColor($parent),
                isset($parent[$name]) => $parent[$name][1],
                default => $paperDefaults[$name] ?? $initial,
            };
            if ($source !== null && ($value instanceof Length || $value instanceof LengthCalculation)) {
                if ($page && $prefix === '' && $value->usesViewport()) {
                    throw new InvalidArgumentException(
                        'Pages cannot inherit dimensions, margins, padding, border widths, outline widths or outline offsets expressed in viewport units. Use an absolute or font-relative length instead.'
                    );
                }
                if ($value->usesPageFont()) {
                    // Viewport units depend on which sheet Galley selects first.
                    if ($source instanceof Element) {
                        $source = $this->elementFont($source);
                    }
                    $value = new InheritedLength($value, $source);
                }
            }
            $style[$prefix.$name][1] = $value;
        }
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
            'a' => $element->hasAttribute('href') ? [
                'color' => [[], Color::LINK_TEXT],
                'text-decoration-line' => [[], ['underline']],
            ] : [],
            'abbr' => $element->hasAttribute('title') ? [
                'text-decoration-line' => [[], ['underline']],
                'text-decoration-style' => [[], 'dotted'],
            ] : [],
            'mark' => ['color' => [[], Color::BLACK], 'background-color' => [[], Color::MARK]],
            'small' => ['font-size' => [[], FontSizeKeyword::Smaller]],
            'sub', 'sup' => [
                'font-size' => [[], FontSizeKeyword::Smaller],
                'baseline-shift' => [[], $element->localName === 'sub' ? 'sub' : 'super'],
            ],
            default => [],
        };
    }

    public function markerLabel(Element $element): string
    {
        $content = $this->styles[$element]['marker'][1][0] ?? null;

        return match (true) {
            is_string($content) => WinAnsi::decode($content),
            is_array($content) => $this->labelText($content),
            default => '',
        };
    }

    public function hasInsideMarker(Element $element): bool
    {
        return $this->styles[$element]['marker'][1][2] ?? false;
    }

    private static function percentageHeight(Length|LengthCalculation $height): bool
    {
        // A zero percentage still makes a calculated height depend on the containing block's height.
        return $height instanceof LengthCalculation ? $height->containsPercentage() : $height->isPercentage();
    }

    private function computedHeight(Length|LengthCalculation $height, ComputedFont $font, ?Paper $viewport): Length|ComputedLength|int
    {
        if (self::percentageHeight($height)) {
            return $height instanceof LengthCalculation ? $height->compute($font, $this->rootFont, $viewport) : $height;
        }

        return max(0, $this->pixels($font, $height, viewport: $viewport) ?? 0);
    }

    private function minimumHeight(array $style, ComputedFont $font, ?Closure $parentHeight, Paper $viewport): int
    {
        $sizes = [];
        $basis = null;
        foreach (['height', 'min-height', 'max-height'] as $property) {
            $length = $style[$property][1] ?? null;
            if ($length === null) {
                continue;
            }
            if (self::percentageHeight($length)) {
                if ($parentHeight === null) {
                    continue;
                }
                $basis ??= $parentHeight($viewport);
            }
            $sizes[$property] = $this->computedHeight($length, $font, $viewport);
        }

        [, $minimum] = Block::heightLimits($sizes, $basis);

        return $minimum;
    }

    public function definiteHeight(Element $element, ComputedFont $font, ?Closure $parentHeight): ?Closure
    {
        $style = $this->elementStyle($element);
        $height = $style['height'][1] ?? null;
        if ($height === null || ($parentHeight === null && self::percentageHeight($height))) {
            return null;
        }

        // Delay resolving the parent's height until an empty child needs it,
        // because that child can select a named sheet with a different viewport.
        return function (Paper $paper) use ($element, $style, $font, $parentHeight): int {
            static $lastPaper = null, $lastHeight = 0;
            if ($paper === $lastPaper) {
                return $lastHeight;
            }
            $height = $this->minimumHeight($style, $font, $parentHeight, $paper);
            if (($style['box-sizing'][1] ?? null) === 'border-box') {
                foreach (['top', 'bottom'] as $side) {
                    $padding = $style['padding-'.$side][1] ?? null;
                    $basis = $padding !== null && !is_int($padding) && self::percentageHeight($padding)
                        ? $this->containingWidth($element, $paper) : null;
                    $height -= max(0, $this->pixels($font, $padding, $basis, $paper) ?? 0);
                    if (self::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                        $height -= $this->lineWidth($font, $style['border-'.$side.'-width'][1] ?? null, $paper);
                    }
                }
            }

            $lastPaper = $paper;

            return $lastHeight = max(0, $height);
        };
    }

    public function childFont(Element $element, ComputedFont $parent): ComputedFont
    {
        return $parent->child($this->elementStyle($element), $this->rootFont);
    }

    public function reservesSpace(
        Element $element, ?Closure $parentHeight = null, ?ComputedFont $font = null, string $pageName = '',
    ): bool {
        $style = $this->elementStyle($element);
        if (isset($style['marker'])) {
            return true;
        }
        $font ??= $this->rootFont;
        if ($this->positiveHeight($style['min-height'][1] ?? null, $font, $parentHeight, $pageName)) {
            return true;
        }
        $positive = $this->positiveHeight($style['height'][1] ?? null, $font, $parentHeight, $pageName);
        if ($positive === null && isset($style['contain-intrinsic-height'])) {
            $positive = $this->intrinsicHeight($element, $font, null, $pageName) > 0;
        }
        if ($positive && $this->positiveHeight($style['max-height'][1] ?? null, $font, $parentHeight, $pageName) !== false) {
            return true;
        }

        foreach (['top', 'bottom'] as $side) {
            $padding = $style['padding-'.$side][1] ?? null;
            if ($padding !== null && $this->reservesInset($padding, $font, $pageName, $element)) {
                return true;
            }
            if (self::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                $width = $style['border-'.$side.'-width'][1] ?? null;
                if ($width === null || $this->reservesInset($width, $font, $pageName)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function intrinsicHeight(Element $element, ComputedFont $font, ?Paper $paper, string $pageName = ''): int
    {
        if (!$this->skipsContent($element)) {
            return 0;
        }
        $length = $this->styles[$element]['contain-intrinsic-height'][1] ?? null;
        if ($length === null) {
            return 0;
        }
        if ($paper === null && $length->usesViewport()) {
            $paper = $this->paperFor($pageName, 0);
            $this->needsViewportCheck = true;
        }

        return max(0, $this->pixels($font, $length, viewport: $paper) ?? 0);
    }

    private function positiveHeight(
        Length|LengthCalculation|null $length, ComputedFont $font, ?Closure $parentHeight, string $pageName,
    ): ?bool {
        if ($length === null) {
            return null;
        }
        $percentage = self::percentageHeight($length);
        if ($percentage && $parentHeight === null) {
            return null;
        }
        if ($length instanceof Length && (!$percentage || $length->isZero())) {
            return !$length->isZero();
        }

        $paper = $percentage || $length->usesViewport() ? $this->paperFor($pageName, 0) : null;
        $this->needsViewportCheck = $this->needsViewportCheck || $paper !== null;
        $value = $this->computedHeight($length, $font, $paper);
        $basis = $percentage ? $parentHeight($paper) : null;

        return Block::resolveHeight($value, $basis) > 0;
    }

    // A child can be assigned to the first sheet before the parent is measured. The parent's content width is
    // required to calculate padding and determine whether an empty block occupies space.
    private function containingWidth(Element $element, Paper $paper): int
    {
        $ancestors = [];
        for ($parent = $this->styleParent($element); $parent !== null; $parent = $this->styleParent($parent)) {
            $ancestors[] = $parent;
        }
        $font = $this->rootFont;
        $basis = $paper->printableWidthPx;
        foreach (array_reverse($ancestors) as $parent) {
            if ($parent !== $this->document->documentElement) {
                $font = $this->childFont($parent, $font);
            }
            if (!$this->isBlock($parent)) {
                continue;
            }
            $style = $this->elementStyle($parent);
            $pixels = function (string $name) use ($style, $font, $basis, $paper): ?int {
                return $this->pixels($font, $style[$name][1] ?? null, $basis, $paper);
            };
            $edges = $margins = 0;
            foreach (['left', 'right'] as $side) {
                $margins += Length::nonnegativeMargin($pixels('margin-'.$side) ?? 0);
                $edges += max(0, $pixels('padding-'.$side) ?? 0);
                if (self::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                    $edges += $this->lineWidth($font, $style['border-'.$side.'-width'][1] ?? null, $paper);
                }
            }
            $included = ($style['box-sizing'][1] ?? null) === 'border-box' ? $edges : 0;
            $basis = BlockWidth::contentSize($basis - $margins - $edges, $included,
                $pixels('width'), $pixels('min-width'), $pixels('max-width'));
        }

        return $basis;
    }

    private function reservesInset(
        Length|LengthCalculation|int $length, ComputedFont $font, string $pageName, ?Element $element = null,
    ): bool {
        if (is_int($length)) {
            return $length > 0;
        }
        if ($length instanceof Length) {
            return !$length->isZero();
        }
        // Check an empty block's vertical padding and borders against the selected sheet's viewport.
        $percentage = $element !== null && $length->hasPercentage;
        $viewport = $percentage || $length->usesViewport() ? $this->paperFor($pageName, 0) : null;
        $basis = $percentage ? $this->containingWidth($element, $viewport) : null;
        $pixels = $element === null ? $this->lineWidth($font, $length, $viewport)
            : $length->pixels($font, $this->rootFont, $basis, $viewport);
        if ($pixels > 0) {
            return true;
        }
        $this->needsViewportCheck = $this->needsViewportCheck || $viewport !== null;

        return false;
    }

    public function properties(
        Element $element,
        Paper $paper,
        string $parentColor = Color::BLACK,
        ?TextAlignment $parent = null,
        string $collapse = 'collapse',
        array $parentStyle = [],
    ): array {
        $properties = [];
        $style = $this->elementStyle($element);
        $generated = null;
        $parent ??= $this->rootAlignment;
        $setsFont = isset($style['font-family']) || isset($style['font-weight']) || isset($style['font-style'])
            || isset($style['font-size']) || isset($style['line-height']);
        $font = $setsFont && $element !== $this->document->documentElement
            ? $parent->font->child($style, $this->rootFont) : $parent->font;
        $this->computeColors($style, $font);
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
            if ($name === 'text-align-last' && $value === 'match-parent') {
                continue;
            }
            if (str_starts_with($name, 'outline-') || (!$hasBorder && str_starts_with($name, 'border-'))) {
                continue;
            }
            if ($name === 'overflow-wrap' && $value === null && $element === $this->document->documentElement) {
                $value = 'normal';
            } elseif ($name === 'font-size') {
                $value = $font->sizePx;
            } elseif ($name === 'font-style') {
                $value = $font->style;
            } elseif ($name === 'line-height') {
                $value = $font->lineHeightPx;
            } elseif ($name === 'contain-intrinsic-width') {
                continue;
            } elseif ($name === 'contain-intrinsic-height') {
                $value = $this->intrinsicHeight($element, $font, $paper);
            } elseif ($name === 'string-set') {
                $generated ??= $this->generatedLabels($element);
                $value = GeneratedText::resolveAssignments($value, $element, $this, $generated);
            } elseif ($value instanceof GeneratedText) {
                $generated ??= $this->generatedLabels($element);
                $value = $value->resolve($element, $this, $generated) ?? [TextSource::Text];
            } elseif ($value === 'inherit' && isset(self::OVERFLOW_DEFAULTS[$name])) {
                // Paint containment and scroll container limits do not change the computed value a child gets with `inherit`.
                $value = $parentStyle[$name] ?? self::OVERFLOW_DEFAULTS[$name];
            } elseif ($name === 'overflow-clip-margin') {
                [$edge, $length] = $value;
                $value = [$edge, $length?->pixels($font, $this->rootFont, null, $paper) ?? 0];
            } elseif ($value instanceof LengthCalculation && (str_starts_with($name, 'padding-')
                || str_starts_with($name, 'margin-') || in_array($name, ['width', 'min-width', 'max-width'], true))) {
                if ($value->hasPercentage) {
                    $value = $value->compute($font, $this->rootFont, $paper);
                } else {
                    $pixels = $value->pixels($font, $this->rootFont, null, $paper);
                    $value = str_starts_with($name, 'margin-') ? Length::nonnegativeMargin($pixels) : max(0, $pixels);
                }
            } elseif ($name === 'baseline-shift' && $value instanceof LengthCalculation) {
                $value = $value->pixels($font, $this->rootFont, $font->lineHeightPx, $paper);
            } elseif (($name === 'text-underline-offset' || $name === 'text-decoration-thickness') && $value instanceof LengthCalculation) {
                $value = $value->compute($font, $this->rootFont, $paper);
            } elseif ($name === 'tab-size' && $value instanceof LengthCalculation) {
                // A negative calculation is clamped to zero by CSS. A negative literal is invalid.
                $value = max(0, $value->pixels($font, $this->rootFont, null, $paper));
            } elseif ($name === 'tab-size' && $value instanceof Length && $value->isNumber()) {
                $properties[$name] = $value;
                continue;
            } elseif (($value instanceof Length || $value instanceof LengthCalculation)
                && in_array($name, ['height', 'min-height', 'max-height'], true)) {
                $value = $this->computedHeight($value, $font, $paper);
            } elseif ($value instanceof Length && $value->isZero()) {
                $value = 0;
            } elseif ($value instanceof Length && !$value->isPercentage()) {
                $value = $font->pixels($value, $this->rootFont, viewport: $paper);
            }
            $properties[$name] = $value;
        }
        if (isset($properties['content-visibility'])) {
            $properties['contain'] = self::usedContainment($style);
        }
        if (Declarations::scrollContainer($properties)) {
            foreach (['overflow-x', 'overflow-y'] as $axis) {
                if (($properties[$axis] ?? 'visible') === 'visible') {
                    $properties[$axis] = 'auto';
                }
            }
        }
        if (isset($properties['string-set']) || (isset($this->generated[$element])
            && (isset($properties['bookmark-level']) || isset(TextRole::HEADING_LEVELS[$element->localName])))) {
            $this->useOriginalText($element, $properties, $this->whiteSpaceCollapse($element, $collapse));
        }
        if ($setsFont) {
            $properties['font'] = $font;
            $properties['font-family'] = $font->face;
            $properties['font-weight'] = $font->weight;
        }
        $properties['color'] = $element === $this->document->documentElement
            ? $this->rootColor : Color::resolve($properties['color'] ?? null, $parentColor);
        if (isset($style['outline-style'])) {
            $outline = $this->outline($style, $font, $properties['color'], viewport: $paper);
            if ($outline !== null) {
                $properties['outline'] = $outline;
            }
        }
        if (isset($properties['marker'])) {
            [$content, $rules, $inside] = $properties['marker'];
            if (is_array($content)) {
                // A marker may refer to a generated label, but a reference may not target a marker.
                $content = self::markerText($this->labelText($content));
            }
            $markerFont = $rules === [] ? $font : $font->child($rules, $this->rootFont);
            $this->computeColors($rules, $markerFont);
            $properties['marker'] = new ListMarker($content, Color::resolve($rules['color'][1] ?? null, $properties['color']),
                $markerFont, $inside);
        }
        if (isset($properties['background-color'])) {
            $properties['background-color'] = Color::resolve($properties['background-color'], $properties['color']);
        }
        if ($hasBorder) {
            foreach (Declarations::BORDER_COLORS as $name) {
                $properties[$name] = Color::resolve($properties[$name] ?? null, $properties['color']);
            }
        }

        return $properties;
    }

    private function useOriginalText(Element $element, array &$properties, string $collapse): void
    {
        // content() and default bookmark labels exclude generated text from pseudo-elements.
        $generated = isset($this->generated[$element]);
        $sourceTitle = $collapse === 'discard' || isset($this->discardingSubtrees[$element]);
        if (!$generated && !$sourceTitle) {
            return;
        }
        $text = $title = null;
        $replace = function (array $parts, bool $named) use ($element, $collapse, $sourceTitle, &$text, &$title): array {
            foreach ($parts as $index => $part) {
                if ($part === TextSource::Text && $named && $sourceTitle) {
                    $parts[$index] = $title ??= ElementStrings::plainText($element, $this);
                } elseif ($part === TextSource::Text) {
                    $text ??= ElementStrings::originalText($element, $this, $collapse);
                    $parts[$index] = $named ? ($title ??= MarginContent::normalize($text)) : $text;
                }
            }

            return $parts;
        };
        if ($generated && (isset($properties['bookmark-level']) || isset(TextRole::HEADING_LEVELS[$element->localName]))) {
            $properties['bookmark-label'] = $replace($properties['bookmark-label'] ?? [TextSource::Text], false);
        }
        foreach ($properties['string-set'] ?? [] as $index => [, $parts]) {
            $properties['string-set'][$index][1] = $replace($parts, true);
        }
    }

    private function read(string $source, MediaMatch $media, Font $initialFont, array $strings, CascadeLayer $layer): void
    {
        $offset = 0;
        $parents = [];
        while ($offset < strlen($source)) {
            $afterName = $offset;
            $keyword = self::atKeyword($source, $afterName, $strings);
            if ($keyword === 'layer') {
                $offset = $afterName + strcspn($source, ';{}', $afterName);
                $end = $source[$offset] ?? '';
                $prelude = trim(substr($source, $afterName, $offset - $afterName));
                $child = $layer->declare($prelude, $end === '{', $strings, $media !== MediaMatch::None);
                if ($end === '{') {
                    $parents[] = $layer;
                    $layer = $child;
                }
                if ($end === ';' || $end === '{') {
                    ++$offset;
                }
                $offset += strspn($source, " \t\r\n\v", $offset);
                continue;
            }
            if ($keyword === 'supports') {
                $offset = $afterName;
                if (Supports::open($source, $offset, $strings)) {
                    $parents[] = null;
                }
                $offset += strspn($source, " \t\r\n\v", $offset);
                continue;
            }
            if (end($parents) === null && preg_match('/;\s*(?=\})/A', $source, $end, 0, $offset)) {
                $offset += strlen($end[0]);
            }
            if (!preg_match('/([^{}]+)\{\s*|\}\s*/A', $source, $rule, 0, $offset)) {
                throw new InvalidArgumentException('Invalid CSS rule.');
            }
            $start = $offset;
            $offset += strlen($rule[0]);
            if (!isset($rule[1])) {
                if ($parents === []) {
                    throw new InvalidArgumentException('Invalid CSS rule.');
                }
                $parent = array_pop($parents);
                if ($parent instanceof CascadeLayer) {
                    $layer = $parent;
                } elseif ($parent instanceof MediaMatch) {
                    $media = $parent;
                }
                continue;
            }
            $tail = substr($rule[1], $afterName - $start);
            if ($keyword === 'media' && preg_match('/\A(?:\s|\(|\z)/', $tail)) {
                $parents[] = $media;
                $query = MediaMatch::evaluate(trim($tail), $this->defaults, $initialFont, $strings);
                $media = $query->within($media);
                continue;
            }

            if ($keyword === 'page' && preg_match('/\A(?:\s|:|\z)/', $tail)) {
                $blocks = self::pageBlocks($source, $offset, $strings);
                $this->pendingRules[] = [trim($tail), $blocks, $media, $layer];
                continue;
            }
            $body = self::declarationBlock($source, $offset);
            if ($keyword === 'counter-style' && preg_match('/\A\s+(\S+)\s*\z/', $tail, $parts)) {
                $name = Declarations::counterStyleName($parts[1], $strings, definition: true);
                $style = Declarations::counterStyle($body, $strings);
                if ($media === MediaMatch::None) {
                    $this->inactiveStyles[$name] = $style;
                } else {
                    $this->pendingCounters[] = [$name, $style, $layer];
                }
                continue;
            }

            $this->pendingRules[] = [$rule[1], $body, $media, $layer];
        }
        if ($parents !== []) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }
    }

    private function applyRules(array $strings): array
    {
        $pseudo = new SplObjectStorage();
        $blockProperties = [];
        // A later style element can add a nested layer. The final order is known only after all stylesheets are read.
        $priorities = [];
        foreach ($this->pendingCounters as [$name, $style, $layer]) {
            if (!isset($priorities[$name]) || $layer->rank >= $priorities[$name]) {
                $this->counterStyles[$name] = $style;
                $priorities[$name] = $layer->rank;
            }
        }
        $this->pendingCounters = [];
        // Resolve bookmark label styles against the digits available in the current output.
        $this->bookmarkStyles = new BookmarkCounterStyles($this->counterStyles);
        $allBookmarks = $this->inactiveStyles === [] ? $this->bookmarkStyles
            : new BookmarkCounterStyles($this->counterStyles + $this->inactiveStyles);
        $this->counterStyles = CounterExtension::resolve($this->counterStyles);
        $allStyles = $this->inactiveStyles === [] ? $this->counterStyles
            : CounterExtension::resolve($this->counterStyles + $this->inactiveStyles);
        foreach ($this->pendingRules as [$list, $blocks, $media, $layer]) {
            $styles = $media === MediaMatch::None ? $allStyles : $this->counterStyles;
            $bookmarks = $media === MediaMatch::None ? $allBookmarks : $this->bookmarkStyles;
            if (is_string($blocks)) {
                $declarations = $generated = $contentRules = null;
                $resetOnly = false;
                $deferred = [];
                foreach (Selector::listFromTokens($list, $strings) as $selector) {
                    $side = $selector->pseudoElement;
                    if ($side === null) {
                        $declarations ??= Declarations::parse($blocks, strings: $strings, styles: $styles,
                            bookmarks: $bookmarks);
                        foreach ($selector->elements($this->document) as $element) {
                            $this->apply($element, $declarations, $selector->specificity, $media, $layer->rank);
                        }
                        continue;
                    }
                    if ($side === 'details-content') {
                        $contentRules ??= Declarations::parse($blocks, strings: $strings, styles: $styles,
                            pseudo: true, bookmarks: $bookmarks);
                        foreach ($selector->elements($this->document) as $element) {
                            if ($element->localName === 'details') {
                                $box = $this->disclosures[$element]->content;
                                $this->apply($box, $contentRules, $selector->specificity, $media, $layer->rank);
                            }
                        }
                        continue;
                    }
                    if ($generated === null) {
                        $generated = Declarations::parse($blocks, strings: $strings, styles: $styles,
                            pseudo: true, bookmarks: $bookmarks);
                        $deferred = $this->validate($generated, null, $media !== MediaMatch::None);
                        $resetOnly = array_all($generated, static fn (array $entry) =>
                            $entry[0] === 'box-sizing' || str_starts_with($entry[0], '--')
                            || self::zeroSpacing($entry[0], $entry[1])
                            || ($entry[1] instanceof VariableValue && self::isSpacing($entry[0])));
                    }
                    foreach ($generated as [, $value]) {
                        if ($value instanceof GeneratedText && $value->leader !== null) {
                            $value->validateLeader($side);
                        }
                    }
                    $marker = $side === 'marker' || str_ends_with($side, '::marker');
                    if ($marker) {
                        foreach ($generated as [$property]) {
                            if (!str_starts_with($property, '--')
                                && !in_array($property, ['all', 'content', 'color', 'quotes', ...Declarations::FONT_LONGHANDS], true)) {
                                throw new InvalidArgumentException("Galley does not support {$property} on ::marker.");
                            }
                        }
                    }
                    foreach ($selector->elements($this->document) as $element) {
                        $tag = $element->localName;
                        if ($tag !== 'body' && !Markup::isContentBlock($tag) && !Markup::isInlineText($tag)) {
                            if ($marker) {
                                continue;
                            }
                            if (!$resetOnly) {
                                throw new InvalidArgumentException("Galley cannot generate text on <{$tag}>.");
                            }
                        }
                        if ($media !== MediaMatch::None) {
                            $sides = $pseudo[$element] ?? [];
                            $sides[$side] ??= [];
                            $this->cascade($sides[$side], $generated, $selector->specificity, $layer->rank);
                            $pseudo[$element] = $sides;
                            foreach ($deferred as $property) {
                                $blockProperties[spl_object_id($element).$side.':'.$property] ??= [$element, $side, $property];
                            }
                        }
                    }
                }
                continue;
            }
            $declarations = [];
            foreach ($blocks as [$box, $css]) {
                $parsed = $box === null ? Declarations::parse($css, page: true, strings: $strings)
                    : Declarations::marginBox($box, $css, $strings, $styles);
                array_push($declarations, ...$parsed);
            }
            $this->readPage($list, $declarations, $media, $strings, $layer->rank);
        }
        $this->pendingRules = $this->inactiveStyles = [];

        return [$pseudo, $blockProperties];
    }

    private static function declarationBlock(string $css, int &$offset): string
    {
        $end = $offset + strcspn($css, '{}', $offset);
        if (($css[$end] ?? '') === '{') {
            $end = Tokenizer::declarationBoundary($css, '}', $offset);
        }
        if ($end === null || !isset($css[$end])) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }
        $body = substr($css, $offset, $end - $offset);
        $offset = $end + 1 + strspn($css, " \t\r\n\v", $end + 1);

        return $body;
    }

    private static function pageBlocks(string $css, int &$offset, array $strings): array
    {
        $blocks = [];
        $start = $offset;
        while ($offset < strlen($css)) {
            if ($css[$offset] === '}') {
                $blocks[] = [null, substr($css, $start, $offset - $start)];
                ++$offset;
                $offset += strspn($css, " \t\r\n\v", $offset);

                return $blocks;
            }
            if ($css[$offset] === '@') {
                $afterName = $offset;
                $name = self::atKeyword($css, $afterName, $strings);
                if ($name === null || !isset(self::MARGIN_BOXES[$name])
                    || !preg_match('/\s*\{\s*/A', $css, $box, 0, $afterName)) {
                    break;
                }
                $blocks[] = [null, substr($css, $start, $offset - $start)];
                $offset = $afterName + strlen($box[0]);
                $blocks[] = [$name, self::declarationBlock($css, $offset)];
                $start = $offset;
                continue;
            }
            $end = Tokenizer::declarationBoundary($css, ';}', $offset);
            if ($end === null || !isset($css[$end])) {
                break;
            }
            $offset = $css[$end] === '}' ? $end : $end + 1;
            $offset += strspn($css, " \t\r\n\v", $offset);
        }

        throw new InvalidArgumentException('The CSS @page rule is invalid.');
    }

    private function readPage(string $list, array $declarations, MediaMatch $media, array $strings, int $layer): void
    {
        if ($media === MediaMatch::BySize) {
            $declarations = array_filter($declarations, static fn (array $entry) => $entry[0] !== 'size');
        }
        $variableContent = array_any($declarations, static fn (array $entry) =>
            $entry[1] instanceof VariableValue && str_ends_with($entry[0], '.content'));
        $needsNumbers = $variableContent || array_any($declarations, static fn (array $entry) =>
            str_starts_with($entry[0], 'counter-') || $entry[1] instanceof MarginContent);
        foreach (explode(',', $list) as $selector) {
            $selector = trim($selector);
            $source = Selector::decodePseudoNames($selector, $strings);
            if (($selector === '' && $list !== '')
                || !preg_match('/\A([^:]*+)(?::(?:first|blank|left|right|nth\([^()]*+\)))*+\z/i', $source, $parts)) {
                throw Selector::unsupported($selector, $strings);
            }

            $name = $parts[1] === '' ? '' : Declarations::customIdentifier($parts[1], $strings);
            if ($name === null) {
                throw Selector::unsupported($selector, $strings);
            }
            $pseudo = strtolower(substr($source, strlen($parts[1])));
            $positions = [];
            if (str_contains($pseudo, ':nth(')) {
                if ($name !== '') {
                    throw Selector::unsupported($selector, $strings);
                }
                preg_match_all('/:nth\(([^()]*+)\)/', $pseudo, $expressions);
                foreach ($expressions[1] as $expression) {
                    $positions[] = AnPlusB::parse($expression, $strings) ?? throw Selector::unsupported($selector, $strings);
                }
            }
            $first = substr_count($pseudo, ':first');
            $blank = substr_count($pseudo, ':blank');
            $left = substr_count($pseudo, ':left');
            $right = substr_count($pseudo, ':right');
            if ($media === MediaMatch::None || $declarations === [] || strtolower($name) === 'auto') {
                continue;
            }

            if (($left > 0 && $right > 0) || ($blank > 0 && ($first > 0 || $name !== ''))) {
                continue;
            }
            $position = $blank > 0 ? 'blank' : ($first > 0 ? 'first' : null);
            $side = $left > 0 ? 'left' : ($right > 0 ? 'right' : null);
            $kind = $position !== null && $side !== null ? $position.':'.$side : ($position ?? $side ?? 'all');
            $this->hasPageVariables = $this->hasPageVariables
                || array_any($declarations, static fn (array $entry) =>
                    $entry[1] instanceof VariableValue || $entry[1] instanceof Rollback);
            $this->hasVariableMarginContent = $this->hasVariableMarginContent || $variableContent;
            $this->needsPageNumbers = $this->needsPageNumbers || $needsNumbers;
            if ($positions !== []) {
                $key = 'nth'.count($this->nthPageSelectors);
                $this->nthPageSelectors[$key] = [$kind, $positions];
                $kind = $key;
            }
            $this->pageRules[$name][$kind] ??= [];
            $this->cascade($this->pageRules[$name][$kind], $declarations,
                [0, $name !== '', $first + $blank + count($positions), $left + $right], $layer);
        }
    }

    private static function isSpacing(string $property): bool
    {
        return str_starts_with($property, 'padding-')
            || ($property !== 'margin-break' && str_starts_with($property, 'margin-'));
    }

    private static function zeroSpacing(string $property, mixed $value): bool
    {
        return $value instanceof Length && $value->isZero() && self::isSpacing($property);
    }

    public static function rootBoxProperty(string $property, mixed $value = null): bool
    {
        return in_array($property, ['width', 'min-width', 'max-width', 'height', 'min-height', 'max-height'], true)
            || $property === 'margin-break' || ($value !== 0 && self::isSpacing($property))
            || str_starts_with($property, 'border-') || $property === 'outline' || str_starts_with($property, 'outline-');
    }

    private function validate(array $declarations, ?Element $element, bool $active): array
    {
        $deferred = [];
        $tag = $element->localName ?? 'span';
        $display = Markup::defaultDisplay($tag);
        $inline = Markup::isInlineText($tag);
        $content = $inline || ($display === 'block' && $tag !== 'html');
        // A later rule may set `display: block` on inline text or a pseudo-element.
        // Inspect block properties after the cascade.
        $block = $active && $inline ? null : $display === 'block';
        foreach ($declarations as [$property, $value]) {
            if ($property === 'all' || str_starts_with($property, '--') || self::zeroSpacing($property, $value)) {
                continue;
            }
            if ($active && $display !== 'block' && $value instanceof VariableValue && self::isSpacing($property)) {
                $deferred[] = $property;
                continue;
            }
            $supported = match ($property) {
                'content' => $element === null,
                'contain', 'quotes', 'counter-reset', 'counter-increment', 'counter-set' => $display === 'block' || $display === 'inline',
                'list-style-type', 'list-style-position', 'list-style-image' => $display === 'block' || $inline,
                'display' => $display !== null && ($value instanceof VariableValue || $value instanceof Rollback
                    || $value === 'inherit' || $value === 'none' || $value === $display
                    || (($content || $tag === 'html') && in_array($value, self::BLOCK_DISPLAYS, true))
                    || ($content && in_array($value, self::LIST_DISPLAYS, true))),
                'box-sizing', 'color-scheme', 'print-color-adjust', 'forced-color-adjust',
                'writing-mode', 'direction', 'white-space-collapse', 'text-wrap-mode', 'text-wrap-style', 'widows', 'orphans',
                'overflow-wrap', 'word-break', 'hyphens', 'hyphenate-character', 'text-transform', 'tab-size', 'color' => $display !== null,
                'text-decoration-line', 'text-decoration-color', 'text-decoration-style',
                'text-decoration-thickness', 'text-underline-offset', 'text-underline-position' => $display !== null,
                'baseline-source', 'alignment-baseline', 'baseline-shift' => $inline,
                'background-color', 'background-clip' => $content || $tag === 'html',
                'content-visibility', 'contain-intrinsic-height', 'contain-intrinsic-width',
                'overflow-x', 'overflow-y', 'overflow-clip-margin', 'text-overflow'
                    => $tag === 'html' || $tag === 'body' ? false : $block,
                'bookmark-level', 'bookmark-label', 'bookmark-state' => TextRole::tryFrom($tag) !== null,
                'string-set' => $element !== null && ($content
                    || ($tag === 'title' && $element->parentElement?->localName === 'head')
                    || ($tag === 'meta' && $element->matches('head meta'))),
                'font-family', 'font-weight', 'font-style', 'font-size', 'line-height' => $display === 'block' || $inline,
                'page', 'break-before', 'break-after', 'text-align-all', 'text-align-last', 'text-justify', 'text-indent',
                'letter-spacing', 'word-spacing', 'line-break' => $block,
                default => $tag === 'html' ? self::rootBoxProperty($property) : $block,
            };
            if ($supported === null) {
                $deferred[] = $property;
                continue;
            }
            if (!$supported) {
                if ($element === null || ($this->disclosures[$element]->content ?? null) === $element) {
                    $where = $element === null ? '::before or ::after' : '::details-content';
                    throw new InvalidArgumentException("Galley does not support {$property} on {$where}.");
                }
                throw new InvalidArgumentException("Unsupported CSS property on <{$tag}>: {$property}.");
            }
        }

        return $deferred;
    }

    private function apply(
        Element $element,
        array $declarations,
        array $specificity,
        MediaMatch $media = MediaMatch::AnySize,
        int $layer = 0,
    ): void {
        $deferred = $this->validate($declarations, $element, $media !== MediaMatch::None);
        if ($media === MediaMatch::None) {
            return;
        }
        foreach ($deferred as $property) {
            $this->blockProperties[spl_object_id($element).':'.$property] ??= [$element, $property];
        }

        $properties = $this->styles[$element] ?? [];
        $this->cascade($properties, $declarations, $specificity, $layer);
        $this->styles[$element] = $properties;
        $this->checkElementStyle($properties);
        $this->hasElementCounters = $this->hasElementCounters || isset($properties['counter-reset'])
            || isset($properties['counter-increment']) || isset($properties['counter-set']);
    }

    private function checkElementStyle(array $properties): void
    {
        $display = $properties['display'][1] ?? null;
        $this->mayHideElements = $this->mayHideElements || $display === 'none'
            || ($properties['content-visibility'][1] ?? null) === 'hidden';
        $this->hasListItems = $this->hasListItems || in_array($display, self::LIST_DISPLAYS, true);
        $this->hasInheritedBoxProperties = $this->hasInheritedBoxProperties || self::inheritsBoxProperties($properties);
        $this->needsPageNumbers = $this->needsPageNumbers || ($properties['bookmark-label'][1]->hasCounters ?? false);
    }

    private function checkCounterReset(array $properties): void
    {
        $resets = $properties['counter-reset'][1] ?? null;
        if (!$this->hasAutomaticStart && is_array($resets)) {
            $this->hasAutomaticStart = array_any($resets, static fn (array $reset) => $reset[1] === null);
        }
    }

    private function cascade(array &$properties, array $declarations, array $specificity, int $layer): void
    {
        [$inline, $ids, $classes, $types] = $specificity;
        foreach ($declarations as [$property, $value, $important]) {
            $rank = [$important, $inline, $important ? -$layer : $layer, $ids, $classes, $types, ++$this->declarationOrder];
            Rollback::add($properties, $property, $rank, $value);
            $this->needsStyleResolution = $this->needsStyleResolution || $value instanceof VariableValue
                || $value instanceof Rollback || str_starts_with($property, '--')
                || ($property === 'display' && $value === 'inherit');
            $this->hasFontRelativeColors = $this->hasFontRelativeColors || $value instanceof FontRelativeColor;
            if ($property === 'counter-reset') {
                $this->checkCounterReset($properties);
            }
        }
    }
}
