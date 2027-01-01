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
use PocketArc\Galley\Css\PageBreak;
use PocketArc\Galley\Css\PseudoElement;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Css\TextDecoration;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\InlineBox;
use PocketArc\Galley\Layout\StructureGroup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;
use SplObjectStorage;

final readonly class Flow implements IteratorAggregate
{
    private const string ZERO_WIDTH_SPACE = "\u{200b}";

    private SplObjectStorage $inlineStrings;
    public Font $font;
    public int $fontSizePx;
    public int $lineHeightPx;
    public TextAlignment $rootAlignment;
    public ?string $language;

    private function __construct(
        private HTMLDocument $document,
        private Stylesheet $styles,
        public Paper $paper,
        public string $firstPageName,
        private SplObjectStorage $languages,
        public string $title,
        public ?string $background,
        private bool $ignoreAvoidance = false,
    ) {
        $this->inlineStrings = new SplObjectStorage();
        $this->font = $styles->font;
        $this->fontSizePx = $styles->fontSizePx;
        $this->lineHeightPx = $styles->lineHeightPx;
        $root = $document->documentElement;
        $this->rootAlignment = $styles->rootAlignment($root, $paper);
        $this->language = $root === null ? null : ($languages[$root]->tag ?? null);
    }

    public static function read(string $html, Paper $paper, Font $font = Font::Courier): self
    {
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
        $styles = new Stylesheet($document, $paper, $font);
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
            [$height, $font] = $styles->firstPageContext($root, $styles->firstPageHeight(...));
            $select = static fn (?string $firstPage = null) => self::firstPageName(
                $body, $styles, $name, $height, $font, firstPage: $firstPage,
            ) ?? $name;
            $name = $select();
            // A zero-width border can reappear on the replacement page and change which page comes first.
            if ($styles->needsViewportCheck && $select($name) !== $name) {
                throw new InvalidArgumentException(
                    'The first page depends on a border width that differs between sheets.'
                    .' Use the same fixed border width on both sheets.'
                );
            }
        }
        $first = $styles->paperFor($name, 0);
        $background = $body === null ? null : ($styles->properties($body, $first, $styles->rootColor)['background-color'] ?? null);

        return new self($document, $styles, $first, $name, $languages, $document->title, $background);
    }

    private static function nodes(HTMLDocument|Element|PseudoElement $parent, Stylesheet $styles): iterable
    {
        if ($parent instanceof PseudoElement) {
            return [$parent->text];
        }

        $sides = $parent instanceof Element ? $styles->pseudoElements($parent) : [];

        return $sides === [] ? $parent->childNodes : self::withGeneratedText($parent, $sides);
    }

    private static function withGeneratedText(Element $element, array $sides): Generator
    {
        if (isset($sides['before'])) {
            yield PseudoElement::expand($element, $sides['before'], $sides['before::marker'] ?? []);
        }
        yield from $element->childNodes;
        if (isset($sides['after'])) {
            yield PseudoElement::expand($element, $sides['after'], $sides['after::marker'] ?? []);
        }
    }

    private static function firstPageName(
        Element|PseudoElement $parent,
        Stylesheet $styles,
        string $name,
        ?Closure $parentHeight,
        ComputedFont $font,
        string $collapse = 'collapse',
        bool &$hasMargins = false,
        ?string $firstPage = null,
    ): ?string {
        $childMargins = false;
        if ($styles->hasInsideMarker($parent)) {
            return $name;
        }
        [$height, $font] = $styles->firstPageContext($parent, $parentHeight, $font);
        $collapse = $styles->whiteSpaceCollapse($parent, $collapse);
        $content = match ($collapse) {
            'collapse' => '/\S/',
            'preserve-breaks' => '/\S|\n/',
            default => '/./s',
        };
        foreach (self::nodes($parent, $styles) as $node) {
            if ($node instanceof Text || is_string($node)) {
                $text = is_string($node) ? $node : $node->data;
                if (preg_match($content, str_replace([self::ZERO_WIDTH_SPACE, TextRun::SOFT_HYPHEN], '', $text))) {
                    return $name;
                }
                continue;
            }
            if ($node instanceof Element) {
                if ($styles->hidesSubtree($node)) {
                    continue;
                }
                if ($node->localName === 'br') {
                    return $name;
                }
                if (!Markup::isInlineText($node->localName) && !Markup::isContentBlock($node->localName)) {
                    continue;
                }
            }
            if ($node instanceof Element || $node instanceof PseudoElement) {
                $candidate = $styles->pageName($node);
                $first = self::firstPageName($node, $styles, $candidate ?? $name,
                    $height, $font, $collapse, $childMargins, $firstPage);
                if ($first !== null) {
                    return $first;
                }
                if ($candidate !== null) {
                    $styles->finishPageCandidate($candidate, $firstPage);
                }
            }
        }

        if ($styles->reservesSpace($parent, $childMargins, $parentHeight, $name, $font, $firstPage)) {
            return $name;
        }
        $hasMargins = $hasMargins || $childMargins || $styles->hasVerticalMargin($parent);

        return null;
    }

    public function metadataStrings(): iterable
    {
        if ($this->styles->stringNames === []) {
            return;
        }
        $first = $this->document->head?->firstElementChild;
        for ($element = $first; $element !== null; $element = $element->nextElementSibling) {
            if ($this->styles->stringSet($element) !== []) {
                yield new HiddenStrings($element, $this->styles);
            }
        }
    }

    public function metadata(): array
    {
        $authors = $generators = $keywords = [];
        $authorCharacters = $generatorCharacters = $keywordCharacters = 0;
        $description = null;
        $first = $this->document->head?->firstElementChild;
        for ($element = $first; $element !== null; $element = $element->nextElementSibling) {
            if ($element->localName !== 'meta') {
                continue;
            }
            $name = strtolower($element->getAttribute('name') ?? '');
            if (!in_array($name, ['author', 'description', 'keywords', 'generator'], true)) {
                continue;
            }
            if ($name === 'description' && $description !== null) {
                continue;
            }
            $value = trim(preg_replace('/[ \t\n\r\f]+/', ' ', $element->getAttribute('content') ?? ''), ' ');
            if ($value === '') {
                continue;
            }
            if ($name === 'author') {
                $authorCharacters = self::metadataCharacters('Author', $authorCharacters, $value);
                $authors[] = $value;
            } elseif ($name === 'generator') {
                $generatorCharacters = self::metadataCharacters('Creator', $generatorCharacters, $value);
                $generators[] = $value;
            } elseif ($name === 'description') {
                $description = $value;
            } else {
                $offset = 0;
                while ($offset < strlen($value)) {
                    $length = strcspn($value, ',', $offset);
                    $word = trim(substr($value, $offset, $length), ' ');
                    if ($word !== '' && !isset($keywords[$word])) {
                        $keywordCharacters = self::metadataCharacters('Keywords', $keywordCharacters, $word);
                        $keywords[$word] = $word;
                    }
                    $offset += $length + 1;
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

    private static function metadataCharacters(string $field, int $characters, string $value): int
    {
        $characters += ($characters === 0 ? 0 : 2) + preg_match_all('/./us', $value);
        if ($characters > PdfWriter::MAX_STRING_BYTES) {
            throw new InvalidArgumentException("The PDF {$field} field exceeds 65,535 bytes after encoding.");
        }

        return $characters;
    }

    public function paperFor(string $name, int $index): Paper
    {
        return $this->styles->paperFor($name, $index);
    }

    public function pageBackgroundFor(string $name, int $index): ?string
    {
        return $this->styles->pageBackgroundFor($name, $index);
    }

    public function pageBorderColorsFor(string $name, int $index): array
    {
        return $this->styles->pageBorderColorsFor($name, $index);
    }

    public function pageBorderStylesFor(string $name, int $index): array
    {
        return $this->styles->pageBorderStylesFor($name, $index);
    }

    public function pageOutlineFor(string $name, int $index): ?array
    {
        return $this->styles->pageOutlineFor($name, $index);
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
            $this->languages, $this->title, $this->background, ignoreAvoidance: true);
    }

    public function marginsFor(string $name, int $index): array
    {
        return $this->styles->marginsFor($name, $index, $this->rootAlignment, $this->paper);
    }

    public function stringAssignments(Element $element): array
    {
        return $this->styles->stringAssignments($element, $this->styles->pseudoElements($element)) ?? [];
    }

    public function needsPageNumbers(): bool
    {
        return $this->styles->needsPageNumbers;
    }

    public function getIterator(): Generator
    {
        // Group IDs must survive layout restarts at a different sheet width.
        $nextGroup = 0;
        yield from $this->children($this->document, '', $this->styles->rootColor, $this->rootAlignment, $nextGroup);
    }

    private function children(
        HTMLDocument|Element|PseudoElement $parent,
        string $name,
        string $color,
        TextAlignment $alignment,
        int &$nextGroup,
        string $collapse = 'collapse',
        TextTransform $transform = TextTransform::None,
        ?Language $inlineLanguage = null,
        ?TextDecoration $decoration = null,
        ?InlineBox $inline = null,
        ?WrapContext $wrapping = null,
        Length|int|null $tabSize = null,
        ?StructureGroup $group = null,
        ?DescriptionList $list = null,
        ?Bookmark $parentBookmark = null,
        bool $inParagraph = false,
        ?int $containingHeight = null,
    ): Generator {
        $empty = true;
        $listGroup = null;
        foreach (self::nodes($parent, $this->styles) as $node) {
            $generated = is_string($node);
            if ($generated || $node instanceof Text) {
                $text = $generated ? $node : $node->data;
                if (preg_match('/[^\t\n\f\r\x20-\x7e\x{00a0}\x{00ad}\x{200b}]/u', $text) !== 0) {
                    throw new InvalidArgumentException('Body text may contain only printable ASCII characters, nonbreaking spaces, zero-width spaces and soft hyphens.');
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
                        $part = substr($text, $start, $end - $start);
                        if (($list !== null || $listGroup !== null)
                            && ($spaces !== SpaceMode::Collapse || preg_match('/\S/', $part))) {
                            // Text between items must remain outside the list in reading order.
                            $listGroup = null;
                            $list?->interrupt();
                        }
                        yield !$generated && $inline === null && $inlineLanguage === null && $transform === TextTransform::None
                            && $decoration?->active === null && $decoration?->background === null && $wrapping === null
                            && $spaces === SpaceMode::Collapse
                            ? $part : new TextRun($part, $transform, $color, $inlineLanguage,
                                $inline, $decoration, $wrapping, $spaces, $tabSize, $generated);
                    }
                    if ($end === strlen($text)) {
                        break;
                    }
                    $marker = $match[0][0];
                    if ($marker === TextRun::SOFT_HYPHEN) {
                        $empty = false;
                        if (!$alignment->anywhere && ($wrapping?->allowsHyphenation() ?? true)) {
                            yield new TextRun($marker, $transform, $color, $inlineLanguage, $inline,
                                $decoration, $wrapping, $spaces, $tabSize, $generated);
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
                        yield $generated ? BreakType::GeneratedLine : BreakType::Line;
                    }
                    $start = $end + strlen($marker);
                }
                continue;
            }

            if (!$node instanceof Element && !$node instanceof PseudoElement) {
                continue;
            }

            $tag = $node instanceof PseudoElement ? 'span' : $node->localName;
            $childGroup = $group;
            $childList = $node instanceof PseudoElement ? $list : null;
            $hidden = $node instanceof Element && $this->styles->hidesSubtree($node);
            if ($list !== null && $node instanceof Element) {
                // A hidden term still separates its descriptions from the previous term's.
                if ($tag === 'dt' || $tag === 'dd') {
                    $childGroup = $list->entry($node, $nextGroup);
                } elseif ($tag === 'div' && $parent instanceof Element && $parent->localName === 'dl') {
                    $childList = $list;
                } elseif (!$hidden && !Markup::isMetadata($tag)) {
                    $list->interrupt();
                }
            }
            if ($hidden) {
                if ($this->styles->stringNames !== [] && $this->styles->stringSet($node) !== []
                    && $this->styles->display($node) === 'none' && !Markup::isMetadata($tag)) {
                    yield new HiddenStrings($node, $this->styles, $this->styles->whiteSpaceCollapse($node, $collapse));
                }
                continue;
            }
            $item = null;
            if ($tag === 'li' || $this->styles->isListItem($node)) {
                if ($listGroup === null || $listGroup->parent !== $childGroup) {
                    $listGroup = new StructureGroup(++$nextGroup, 'L', $childGroup);
                }
                $item = new StructureGroup(++$nextGroup, 'LI', $listGroup);
                $childGroup = new StructureGroup(++$nextGroup, 'LBody', $item);
            } elseif ($listGroup !== null && !Markup::isMetadata($tag)) {
                $listGroup = null;
            }
            $textElement = Markup::isInlineText($tag);
            if ($item !== null || $textElement || $tag === 'html' || $tag === 'body' || Markup::isContentBlock($tag)) {
                $inlineChild = $textElement && !$this->styles->isBlock($node);
                $style = $this->styles->properties($node, $this->paper, $color, $alignment);
                $childWrapping = WrapContext::child($wrapping, $style);
                $childTabSize = $style['tab-size'] ?? $tabSize;
                if ($tag === 'html') {
                    $pageName = $style['page'] ?? $name;
                    $size = new BlockHeight($style, $this->paper->printableHeightPx);
                    $children = $this->children($node, $pageName, $color, $alignment, $nextGroup,
                        transform: $style['text-transform'] ?? $transform,
                        decoration: TextDecoration::forElement($tag, $style, $alignment, null),
                        wrapping: $childWrapping, tabSize: $childTabSize, containingHeight: $size->height);
                    if (array_any(array_keys($style), Stylesheet::rootBoxProperty(...))) {
                        yield new Block($style, $size, $children, $pageName, $alignment, TextRole::P, null, root: true);
                    } else {
                        yield from $children;
                    }
                    continue;
                }
                $childAlignment = $alignment->forChild($style);
                $font = $childAlignment->font;
                $box = $inlineChild ? InlineBox::forChild($font, $alignment->font->sizePx, $inline,
                    $style['vertical-align'] ?? 'baseline') : null;
                $childDecoration = TextDecoration::forElement($tag, $style, $childAlignment, $decoration, $box);
                $empty = false;
                $language = $this->languages[$node] ?? $inlineLanguage;
                if ($inlineChild) {
                    $source = null;
                    if (!empty($style['string-set'])) {
                        // Rewrapping text at a different page width can delay the end of an inline title until a later layout pass.
                        $source = $this->inlineStrings[$node] ??= new ElementStrings($this->stringAssignments($node));
                        yield $source;
                    }
                    yield from $this->children($node, $name, $style['color'], $childAlignment, $nextGroup,
                        $this->styles->whiteSpaceCollapse($node, $collapse), $style['text-transform'] ?? $transform,
                        $language, $childDecoration, $box, $childWrapping, $childTabSize, $childGroup,
                        $childList, $parentBookmark, $inParagraph, $containingHeight);
                    if ($source !== null) {
                        yield ElementStrings::end();
                        unset($this->inlineStrings[$node]);
                    }
                    continue;
                }
                if ($this->ignoreAvoidance) {
                    $style = array_filter($style, static fn ($value) => $value !== PageBreak::Avoid);
                }
                $pageName = $style['page'] ?? $name;
                if ($tag === 'body') {
                    unset($style['background-color']);
                }
                $groupRole = match ($tag) {
                    'figure' => 'Div',
                    'blockquote' => 'BlockQuote',
                    'figcaption' => 'Caption',
                    default => null,
                };
                if ($groupRole !== null) {
                    $childGroup = new StructureGroup(++$nextGroup, $groupRole, $childGroup);
                }
                if ($tag === 'dl' || ($item !== null && $childList !== null)) {
                    $childList?->interrupt();
                    $childList = new DescriptionList($childGroup, $this->styles);
                }
                $continues = $textElement && $item === null && $inParagraph;
                $textRole = TextRole::tryFrom($tag);
                $role = $textRole ?? TextRole::P;
                $bookmarkGroup = null;
                if (($role !== TextRole::P || isset($style['bookmark-level']))
                    && $this->styles->hasBlockDescendant($node, includeBlockSpans: false)) {
                    $bookmarkGroup = ++$nextGroup;
                    $childGroup = new StructureGroup($bookmarkGroup, $role->name, $childGroup);
                }
                $bookmark = $parentBookmark;
                if ($bookmark === null && $textRole !== null) {
                    $bookmark = Bookmark::forBlock($role, $style, $node, $this->styles->pseudoElements($node), $bookmarkGroup);
                }
                $size = new BlockHeight($style, $containingHeight);
                $children = $this->children($node, $pageName, $style['color'], $childAlignment, $nextGroup,
                    $this->styles->whiteSpaceCollapse($node, $collapse), $style['text-transform'] ?? $transform,
                    $continues ? $language : null, $childDecoration, wrapping: $childWrapping, tabSize: $childTabSize,
                    group: $childGroup, list: $childList, parentBookmark: $bookmark?->groupId === null ? null : $bookmark,
                    inParagraph: $continues || $textRole !== null, containingHeight: $size->height);
                // The marker belongs to the list item even when it contains a nested structure group such as a block quote.
                $marker = $item !== null && isset($style['marker'])
                    ? $this->styles->listMarker($node, $style, $font, $style['text-transform'] ?? $transform, $item) : null;
                yield new Block($style, $size, $children, $pageName, $childAlignment, $bookmarkGroup === null ? $role : TextRole::P,
                    $bookmark, $continues ? null : $language, $childGroup,
                    isRule: $tag === 'hr', stringSource: empty($style['string-set']) ? null : $node,
                    marker: $marker, wrapping: $childWrapping->mode ?? WrapMode::AllowSplits, continuesParagraph: $continues);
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
