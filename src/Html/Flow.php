<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Css\TextDecoration;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\LayoutTarget;
use PocketArc\Galley\Layout\PageCounters;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Paper;
use PocketArc\Galley\WinAnsi;
use SplObjectStorage;

final readonly class Flow implements IteratorAggregate
{
    private const string ZERO_WIDTH_SPACE = "\u{200b}";

    public Font $font;
    public int $fontSizePx;
    public int $lineHeightPx;
    public TextAlignment $rootAlignment;
    public ?string $language;
    public bool $startsLeft;
    private SplObjectStorage $separateOpenings;

    private function __construct(
        private HTMLDocument $document,
        private Stylesheet $styles,
        public Paper $paper,
        public string $firstPageName,
        private SplObjectStorage $languages,
        public string $title,
        public ?string $background,
        public string $backgroundClip,
        private ?Element $backgroundSource,
        private bool $visibleRoot,
        private bool $ignoreAvoidance = false,
    ) {
        $this->startsLeft = $styles->startsLeft;
        $this->separateOpenings = new SplObjectStorage();
        $this->font = $styles->font;
        $this->fontSizePx = $styles->fontSizePx;
        $this->lineHeightPx = $styles->lineHeightPx;
        $this->rootAlignment = $styles->rootAlignment;
        $root = $document->documentElement;
        $this->language = $root === null ? null : ($languages[$root]->tag ?? null);
    }

    public static function read(
        string $html, Paper $paper, Font $font = Font::Courier, bool $internalLinks = false,
        array $namedDestinations = [],
        bool $externalLinks = false,
    ): self {
        $document = Markup::parse($html);
        foreach ($document->querySelectorAll('link') as $link) {
            if (!in_array($link->getAttribute('rel'), ['match', 'mismatch', 'author', 'help'], true)) {
                throw new InvalidArgumentException('Unsupported HTML element: <link>.');
            }
        }

        $languages = new SplObjectStorage();
        foreach ($document->querySelectorAll('[lang]') as $element) {
            $languages[$element] = new Language($element->getAttribute('lang') ?? '');
        }
        // Resolve page numbers and initials together because either can change line wrapping.
        $previous = $values = null;
        $marginTargets = [];
        $pass = 0;
        while ($pass < 16) {
            $styles = new Stylesheet($document, $paper, $font, $values, $marginTargets);
            $flow = self::compose($document, $styles, $languages);
            $collectMargins = $marginTargets === [] && $styles->mayHaveVariableTargets();
            $hasTargets = $styles->hasLayoutTargets();
            if (!$hasTargets && !$collectMargins) {
                $styles->finishLayoutTargets($internalLinks, $namedDestinations, $externalLinks);

                return $flow;
            }
            $totalOnly = !$hasTargets || $styles->needsOnlyPageTotal();
            try {
                $actual = PageCounters::targets($flow, $totalOnly);
            } catch (PageLimitExceeded $limit) {
                $flow = $flow->withoutAvoidance() ?? throw $limit;
                try {
                    $actual = PageCounters::targets($flow, $totalOnly);
                } catch (InvalidArgumentException) {
                    throw $limit;
                }
            }
            if ($styles->acceptMeasurements($actual)) {
                // The page rules for each sheet can give the same variable a different target.
                if ($collectMargins && $styles->variableMarginTargets() !== []) {
                    $marginTargets = $styles->variableMarginTargets();
                    $values = $actual;
                    continue;
                }
                $styles->finishLayoutTargets($internalLinks, $namedDestinations, $externalLinks);

                return $flow;
            }
            if ($actual === $previous) {
                break;
            }
            $previous = $values;
            $values = $actual;
            ++$pass;
        }

        // At the pass limit, the stylesheet still holds the input values for the last layout pass.
        if ($styles->hasChangedInitial($actual['initials'])) {
            throw new InvalidArgumentException('Cross-references did not settle. Check whether the initial changes its source line.');
        }

        throw new InvalidArgumentException('Some page references kept changing between layout passes. Leave more space for page numbers or move the text to a new page.');
    }

    private static function compose(HTMLDocument $document, Stylesheet $styles, SplObjectStorage $languages): self
    {
        $root = $document->documentElement;
        $visibleRoot = $root !== null && !$styles->hidesSubtree($root);
        $rootName = $visibleRoot ? ($styles->pageName($root) ?? '') : '';
        $body = $visibleRoot ? $document->body : null;
        if ($body !== null && $styles->hidesSubtree($body)) {
            $body = null;
        }
        $name = $body === null ? $rootName : ($styles->pageName($body) ?? $rootName);
        // A nested block can supply the page name that determines the first sheet's dimensions for viewport units.
        if ($body !== null) {
            $parentHeight = static fn (Paper $paper) => $paper->printableHeightPx;
            $opening = $styles->pageBreak($root, 'break-before');
            $container = $styles->containsLayout($root) ? $root : $body;
            $containerName = $container === $root ? $rootName : $name;
            if ($container === $body) {
                $parentHeight = $styles->definiteHeight($root, $styles->rootAlignment->font, $parentHeight);
                $opening = $opening->combine($styles->pageBreak($body, 'break-before'));
            }
            $select = static function (?string $viewport = null) use (
                $container, $styles, $containerName, $name, $parentHeight, $opening,
            ): array {
                $before = $opening;
                $first = self::firstPageName($container, $styles, $containerName, $styles->rootAlignment->font,
                    parentHeight: $parentHeight, viewportName: $viewport, before: $before, opening: true);

                return [$first ?? $name, $before];
            };
            [$name, $before] = $select();
            $styles->startOn($before);
            // An empty block can disappear from its named sheet, take up space on a replacement sheet and encounter a different viewport.
            if ($styles->needsViewportCheck && $select($name) !== [$name, $before]) {
                throw new InvalidArgumentException(
                    "Selecting the first sheet changes the empty block's size. Set a fixed height, fixed border width or padding on the empty block."
                );
            }
        }
        $first = $styles->paperFor($name, 0);
        $source = $visibleRoot ? $styles->canvasSource($root, $body) : null;
        $canvas = $source === null ? [] : $styles->properties($source, $first, $styles->rootColor);

        return new self($document, $styles, $first, $name, $languages, $document->title,
            $canvas['background-color'] ?? null, $canvas['background-clip'] ?? 'border-box', $source, $visibleRoot);
    }

    private static function firstPageName(
        Element $parent,
        Stylesheet $styles,
        string $name,
        ComputedFont $parentFont,
        PageBreak &$before,
        string $collapse = 'collapse',
        ?Closure $parentHeight = null,
        ?string $viewportName = null,
        bool $opening = false,
        ?SplObjectStorage $separateOpenings = null,
    ): ?string {
        $contained = $styles->containsLayout($parent);
        if ($contained && $separateOpenings !== null) {
            $separateOpenings[$parent] = false;
        }
        if ($styles->hasInsideMarker($parent)) {
            return $name;
        }
        $font = $parent->localName === 'html' ? $parentFont : $styles->childFont($parent, $parentFont);
        $definite = $styles->isBlock($parent) ? $styles->definiteHeight($parent, $font, $parentHeight) : $parentHeight;
        $collapse = $styles->whiteSpaceCollapse($parent, $collapse);
        $content = match ($collapse) {
            'collapse', 'discard' => '/\S/',
            'preserve-breaks' => '/\S|\n/',
            default => '/./s',
        };
        foreach ($styles->childNodes($parent) as $node) {
            if ($node instanceof Text
                && preg_match($content, str_replace([self::ZERO_WIDTH_SPACE, TextRun::SOFT_HYPHEN], '', $node->data))) {
                return $name;
            }
            if (!$node instanceof Element || $styles->hidesSubtree($node)) {
                continue;
            }
            if ($node->localName === 'br') {
                return $name;
            }
            if ($node->localName === 'body' || Markup::isInlineText($node->localName) || Markup::isContentBlock($node->localName)) {
                // The child's requested page side applies only to the child's page.
                $childBreak = ($contained ? PageBreak::Auto : $before)->combine($styles->pageBreak($node, 'break-before'));
                $first = self::firstPageName(
                    $node, $styles, $styles->pageName($node) ?? $name, $font, $childBreak, $collapse, $definite, $viewportName,
                    $opening && !$contained, $separateOpenings,
                );
                if ($first === null) {
                    $childBreak = $childBreak->combine($styles->pageBreak($node, 'break-after'));
                }
                if ($contained && $childBreak->forcesPage()) {
                    if ($separateOpenings !== null) {
                        $separateOpenings[$parent] = true;
                    }

                    return $name;
                }
                $before = $before->combine($childBreak);
                if ($first !== null) {
                    return $first;
                }
            }
        }

        if ($opening && $viewportName === null) {
            $styles->startOn($before);
        }
        try {
            return $styles->reservesSpace($parent, $parentHeight, $font, $viewportName ?? $name) ? $name : null;
        } catch (InvalidArgumentException $error) {
            if ($opening) {
                throw $error;
            }

            return $name;
        }
    }

    public function trackTarget(string $name): ?LayoutTarget
    {
        return $this->styles->trackTarget($name);
    }

    public function metadataStrings(): iterable
    {
        return $this->styles->metadataStrings();
    }

    public function metadata(): array
    {
        $authors = $generators = $keywords = [];
        $description = null;
        foreach ($this->document->querySelectorAll('head meta[name][content]') as $element) {
            $name = strtolower($element->getAttribute('name') ?? '');
            if (!in_array($name, ['author', 'description', 'keywords', 'generator'], true)) {
                continue;
            }
            $value = trim(preg_replace('/[ \t\n\r\f]+/', ' ', $element->getAttribute('content') ?? ''), ' ');
            if ($value === '') {
                continue;
            }
            if ($name === 'author') {
                $authors[] = $value;
            } elseif ($name === 'generator') {
                $generators[] = $value;
            } elseif ($name === 'description') {
                $description ??= $value;
            } else {
                foreach (explode(',', $value) as $keyword) {
                    $word = trim($keyword, ' ');
                    if ($word !== '') {
                        $keywords[$word] = $word;
                    }
                }
            }
        }

        return [
            'title' => $this->title,
            'author' => implode(', ', $authors),
            'description' => $description ?? '',
            'keywords' => implode(', ', $keywords),
            'generator' => implode(', ', $generators),
        ];
    }

    public function paperFor(?string $name, int $index, bool $perSheet = false): Paper
    {
        return $this->styles->paperFor($name, $index, $perSheet);
    }

    public function pageVisible(?string $name, int $index): bool
    {
        return $this->visibleRoot && $this->styles->pageVisible($name, $index);
    }

    public function pageBackgroundFor(?string $name, int $index): ?string
    {
        return $this->styles->pageBackgroundFor($name, $index);
    }

    public function pageBorderColorsFor(?string $name, int $index): array
    {
        return $this->styles->pageBorderColorsFor($name, $index);
    }

    public function pageBorderStylesFor(?string $name, int $index): array
    {
        return $this->styles->pageBorderStylesFor($name, $index);
    }

    public function pageOutlineFor(?string $name, int $index): ?array
    {
        return $this->styles->pageOutlineFor($name, $index);
    }

    public function selectsFirstPage(): bool
    {
        return $this->firstPageName !== '' || $this->styles->openingBreak->forcesPage();
    }

    public function sizeMayVaryByPosition(): bool
    {
        return $this->styles->mayVaryByPosition;
    }

    public function mayForceBreakAtAlternatingWidths(): bool
    {
        return $this->styles->mayForceBreakAtAlternatingWidths();
    }

    public function needsSectionPlan(): bool
    {
        return $this->styles->needsSectionPlan($this->firstPageName);
    }

    public function withoutAvoidance(): ?self
    {
        if (!$this->styles->hasAvoidance()) {
            return null;
        }

        return new self($this->document, $this->styles, $this->paper, $this->firstPageName,
            $this->languages, $this->title, $this->background, $this->backgroundClip, $this->backgroundSource, $this->visibleRoot,
            ignoreAvoidance: true);
    }

    public function initialCounters(): array
    {
        return $this->styles->initialCounters();
    }

    public function pageCountersFor(?string $name, int $index): array
    {
        return $this->styles->pageCountersFor($name, $index);
    }

    public function marginsFor(?string $name, int $index): array
    {
        return $this->styles->marginsFor($name, $index, $this->paper);
    }

    public function needsPageNumbers(): bool
    {
        return $this->visibleRoot && $this->styles->needsPageNumbers;
    }

    public function getIterator(): Generator
    {
        yield from $this->children($this->document, '', ['color' => $this->styles->rootColor], $this->rootAlignment);
    }

    private function children(
        HTMLDocument|Element $parent,
        string $name,
        array $parentStyle,
        TextAlignment $alignment,
        string $collapse = 'collapse',
        TextTransform $transform = TextTransform::None,
        ?Language $inlineLanguage = null,
        ?TextDecoration $decoration = null,
        ?InlineBox $inline = null,
        ?WrapContext $wrapping = null,
        Length|int|null $tabSize = null,
        bool $inParagraph = false,
        ?int $containingHeight = null,
        InternalLink|ExternalLink|null $link = null,
    ): Generator {
        $color = $parentStyle['color'];
        $empty = true;
        foreach ($this->styles->childNodes($parent) as $node) {
            if ($node instanceof Text) {
                $text = SpaceMode::convert(WinAnsi::compose($node->data), $collapse);
                if (preg_match(WinAnsi::UNSUPPORTED_TEXT, $text) !== 0) {
                    throw new InvalidArgumentException('Body text contains a character outside Galley\'s supported text range.');
                }

                $noWrap = $wrapping->noWrap ?? false;
                $spaces = SpaceMode::forText($collapse, $noWrap);
                $markers = self::ZERO_WIDTH_SPACE.'|'.TextRun::SOFT_HYPHEN;
                $breaks = $collapse === 'collapse' ? '/'.$markers.'/' : '/'.$markers.'|\n/';
                $start = 0;
                while ($start < strlen($text)) {
                    $end = preg_match($breaks, $text, $match, PREG_OFFSET_CAPTURE, $start)
                        ? $match[0][1] : strlen($text);
                    if ($end > $start) {
                        $empty = false;
                        $part = WinAnsi::encode(substr($text, $start, $end - $start));
                        yield $inline === null && $inlineLanguage === null && $transform === TextTransform::None && $decoration === null
                            && $wrapping === null && $spaces === SpaceMode::Collapse && $link === null
                            ? $part : new TextRun($part, $transform, $color, $inlineLanguage,
                                $inline, $decoration->active ?? [], $wrapping, $spaces, $tabSize, link: $link);
                    }
                    if ($end === strlen($text)) {
                        break;
                    }
                    $marker = $match[0][0];
                    if ($marker === TextRun::SOFT_HYPHEN) {
                        $empty = false;
                        if (!$alignment->anywhere && ($wrapping?->allowsHyphenation() ?? true)) {
                            yield new TextRun($marker, $transform, $color, $inlineLanguage,
                                $inline, $decoration->active ?? [], $wrapping, link: $link);
                        }
                    } elseif ($marker === self::ZERO_WIDTH_SPACE) {
                        if (!$noWrap) {
                            yield BreakType::Opportunity;
                        }
                    } else {
                        $empty = false;
                        if ($inline !== null) {
                            yield $inline;
                        }
                        yield BreakType::Line;
                    }
                    $start = $end + strlen($marker);
                }
                continue;
            }

            if (!$node instanceof Element) {
                continue;
            }
            if ($this->styles->hidesSubtree($node)) {
                $strings = $this->styles->hiddenStrings($node);
                if ($strings !== null) {
                    yield $strings;
                }
                continue;
            }

            $tag = $node->localName;
            $target = $this->styles->layoutTarget($node);
            if ($target !== null && ($tag === 'html' || $tag === 'br' || $tag === 'wbr')) {
                yield new ElementStrings([], $node, $this->styles, inline: true, target: $target);
            }
            $textElement = Markup::isInlineText($tag);
            if ($textElement || $tag === 'html' || $tag === 'body' || Markup::isContentBlock($tag)) {
                $style = $this->styles->properties($node, $this->paper, $color, $alignment, $collapse, $parentStyle);
                if ($node === $this->backgroundSource) {
                    unset($style['background-color']);
                }
                $inlineChild = $textElement && !$this->styles->isBlock($node);
                $childWrapping = WrapContext::child($wrapping, $style);
                $childTabSize = $style['tab-size'] ?? $tabSize;
                $pageName = $style['page'] ?? $name;
                if (!$inlineChild && ($style['contain']->layout ?? false) && !isset($this->separateOpenings[$node])) {
                    $before = PageBreak::Auto;
                    $basis = $tag === 'html' ? $this->paper->printableHeightPx : $containingHeight;
                    self::firstPageName($node, $this->styles, $pageName, $alignment->font, $before, $collapse,
                        $basis === null ? null : static fn () => $basis, $this->firstPageName,
                        separateOpenings: $this->separateOpenings);
                }
                $separateOpening = $this->separateOpenings[$node] ?? false;
                if ($tag === 'html') {
                    $children = fn (?int $height) => $this->children($node, $pageName, $style, $alignment,
                        transform: $style['text-transform'] ?? $transform,
                        decoration: TextDecoration::forElement($tag, $style, $alignment->font->sizePx, null),
                        wrapping: $childWrapping, tabSize: $childTabSize, containingHeight: $height);
                    if (($style['contain']->paint ?? false) || ($style['contain']->layout ?? false)
                        || array_any($style, static fn ($value, string $name) => Stylesheet::rootBoxProperty($name, $value))) {
                        yield new Block($style, $children, $pageName, $alignment, TextRole::P,
                            containingHeight: $this->paper->printableHeightPx, root: true, separateOpening: $separateOpening);
                    } else {
                        yield from $children(null);
                    }
                    continue;
                }
                $childLink = $tag === 'a' ? $this->styles->linkFor($node) : $link;
                if ($this->ignoreAvoidance) {
                    $style['widows'] = $style['orphans'] = 1;
                    $style = array_filter($style, static fn ($value) => $value !== PageBreak::Avoid);
                }
                $childAlignment = $alignment->forChild($style);
                $font = $childAlignment->font;
                $box = $inlineChild ? InlineBox::forChild($font, $alignment->font, $inline,
                    $style['alignment-baseline'] ?? 'baseline', $style['baseline-shift'] ?? 0) : null;
                $childDecoration = TextDecoration::forElement($tag, $style, $font->sizePx, $decoration, $box);
                $empty = false;
                $language = $this->languages[$node] ?? $inlineLanguage;
                if ($inlineChild) {
                    $childCollapse = $this->styles->whiteSpaceCollapse($node, $collapse);
                    // An inline target is assigned to the page containing the first line of its text.
                    if ($target !== null || (($style['string-set'] ?? []) !== [] && $this->styles->needsPageNumbers)) {
                        yield new ElementStrings($style['string-set'] ?? [], $node, $this->styles,
                            inline: true, collapse: $childCollapse, target: $target);
                    }
                    if (isset($style['leader'])) {
                        $label = SpaceMode::convert($node->textContent, $childCollapse);
                        if ($childCollapse !== 'collapse') {
                            $label = explode("\n", $label, 2)[0];
                        }
                        if (MarginContent::normalize($label) !== '') {
                            $pattern = str_replace(' ', "\u{00a0}", $style['leader']);
                            yield new TextRun(WinAnsi::encode($pattern), $style['text-transform'] ?? $transform, $style['color'],
                                $language, $box, $childDecoration->active ?? [], $childWrapping, leader: true, link: $childLink);
                        }
                    }
                    yield from $this->children($node, $name, $style, $childAlignment,
                        $childCollapse, $style['text-transform'] ?? $transform,
                        $language, $childDecoration, $box, $childWrapping, $childTabSize, $inParagraph, $containingHeight, $childLink);
                    continue;
                }
                $role = TextRole::tryFrom($tag);
                $continues = $textElement && $inParagraph;
                $children = fn (?int $height) => $this->children($node, $pageName, $style, $childAlignment,
                    $this->styles->whiteSpaceCollapse($node, $collapse), $style['text-transform'] ?? $transform,
                    $continues ? $language : null, $childDecoration, wrapping: $childWrapping, tabSize: $childTabSize,
                    inParagraph: $continues || $role !== null, containingHeight: $height, link: $childLink);
                $openingPage = null;
                if (!is_int($style['padding-top'] ?? 0) || !is_int($style['padding-bottom'] ?? 0)) {
                    $openingPage = function (PageBreak $before) use ($node, $pageName, $alignment, $collapse, $containingHeight): array {
                        $parent = $containingHeight === null ? null : static fn () => $containingHeight;
                        $first = self::firstPageName($node, $this->styles, $pageName, $alignment->font,
                            $before, $collapse, $parent, $this->firstPageName);

                        return [$first ?? $pageName, $before];
                    };
                }
                yield new Block($style, $children, $pageName, $childAlignment, $role ?? TextRole::P,
                    $continues ? null : $language, $childWrapping->mode ?? WrapMode::AllowSplits, $continues,
                    $containingHeight, target: $target, openingPage: $openingPage, decorations: $childDecoration->active ?? [],
                    separateOpening: $separateOpening);
            } elseif ($tag === 'br') {
                $empty = false;
                if ($inline !== null) {
                    yield $inline;
                }
                yield BreakType::Line;
            } elseif ($tag === 'wbr') {
                if ($this->styles->allowsBreak($node, $wrapping->noWrap ?? false)) {
                    yield BreakType::Opportunity;
                }
            } elseif (!Markup::isMetadata($tag)) {
                throw new InvalidArgumentException("Unsupported HTML element: <{$tag}>.");
            }
        }
        if ($empty && $inline !== null) {
            yield $inline;
        }
    }
}
