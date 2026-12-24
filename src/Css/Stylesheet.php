<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use PocketArc\Galley\Paper;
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

    public readonly int $fontSizePx;
    public readonly string $rootColor;
    public readonly TextAlign $rootTextAlign;
    public private(set) bool $needsPageNumbers = false;
    private array $pageRules = [];
    private array $papers = [];
    private SplObjectStorage $styles;
    private bool $mayHideElements = false;

    public function __construct(private readonly HTMLDocument $document, private readonly Paper $defaults)
    {
        $this->styles = new SplObjectStorage();
        foreach ($document->querySelectorAll('style') as $style) {
            $media = self::withoutComments($style->getAttribute('media') ?? '');
            $this->read($document, $style->textContent, MediaMatch::evaluate($media, $defaults));
        }
        foreach ($document->querySelectorAll('[style]') as $element) {
            $css = self::withoutComments($element->getAttribute('style') ?? '');
            $this->apply($element, Declarations::parse($css), [1, 0, 0, 0]);
        }
        $root = $document->documentElement;
        $style = $root === null ? [] : ($this->styles[$root] ?? []);
        $this->fontSizePx = $style['font-size'][1] ?? Length::INITIAL_FONT_SIZE;
        $this->rootColor = Color::resolve($style['color'][1] ?? null, Color::BLACK);
        $this->rootTextAlign = $style['text-align'][1] ?? TextAlign::Left;
    }

    public function paperFor(string $name, int $index): Paper
    {
        if (!isset($this->pageRules[$name])) {
            $name = '';
        }
        $position = $index === 0 ? 'first' : self::side($index);
        if (isset($this->papers[$name][$position])) {
            return $this->papers[$name][$position];
        }
        [$key, $variant, $rules] = $this->pageStyle($name, $index);
        $paper = $this->papers[$key][$variant] ??= $this->resolvePaper($rules);

        return $this->papers[$name][$position] = $paper;
    }

    public function hidesSubtree(Element $element): bool
    {
        return $this->mayHideElements && ($this->styles[$element]['display'][1] ?? null) === 'none';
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
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if ($this->hidesSubtree($child)) {
                continue;
            }
            if (isset($this->styles[$child])) {
                yield $this->styles[$child];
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

    public function needsSectionPlan(): bool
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
        // A minimum height can span a forced break even when both sides of a sheet have identical dimensions.
        if ($minimum && $cover) {
            return true;
        }
        if (!$sides) {
            return false;
        }
        foreach ($names as $name => $_) {
            try {
                $left = $this->paperFor($name, 1);
                $right = $this->paperFor($name, 2);
            } catch (InvalidArgumentException) {
                return true;
            }
            if ($left->printableHeightPx !== $right->printableHeightPx
                || $left->printableWidthPx !== $right->printableWidthPx) {
                return true;
            }
        }

        return false;
    }

    private function hasPaperRule(string $kind): bool
    {
        foreach ($this->pageRules as $rules) {
            if (isset($rules[$kind]) && array_any(array_keys($rules[$kind]), self::affectsPaper(...))) {
                return true;
            }
        }

        return false;
    }

    private static function affectsPaper(string $property): bool
    {
        return in_array($property, ['size', 'width', 'height'], true) || str_starts_with($property, 'margin-');
    }

    private static function side(int $index): string
    {
        return $index % 2 === 0 ? 'right' : 'left';
    }

    private function pageStyle(string $name, int $index): array
    {
        $side = self::side($index);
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
        foreach ($style as $property => [[, $byName, $firstCount, $sideCount]]) {
            if (!self::affectsPaper($property)) {
                continue;
            }
            $named = $named || $byName;
            $firstOnly = $firstOnly || $firstCount > 0;
            $bySide = $bySide || $sideCount > 0;
        }

        $variant = $firstOnly ? 'first' : ($bySide ? $side : 'all');

        return [$named ? $name : '', $variant, $style];
    }

    public function marginsFor(string $name, int $index): array
    {
        [, , $rules] = $this->pageStyle($name, $index);
        $pageColor = Color::resolve($rules['color'][1] ?? null, $this->rootColor);
        $boxes = [];
        foreach (self::MARGIN_BOXES as $box => [$horizontal, $vertical]) {
            $prefix = '@'.$box.'.';
            $content = $rules[$prefix.'content'][1] ?? null;
            if ($content === null) {
                continue;
            }
            $boxes[$box] = [
                'content' => $content,
                'text-align' => $rules[$prefix.'text-align'][1] ?? $horizontal,
                'vertical-align' => $rules[$prefix.'vertical-align'][1] ?? $vertical,
                'color' => Color::resolve($rules[$prefix.'color'][1] ?? null, $pageColor),
            ];
        }

        return [
            'reset' => $rules['counter-reset'][1] ?? null,
            'increment' => $rules['counter-increment'][1] ?? 1,
            'set' => $rules['counter-set'][1] ?? null,
            'boxes' => $boxes,
        ];
    }

    private function resolvePaper(array $rules): Paper
    {
        $page = array_map(static fn (array $entry) => $entry[1], $rules);
        $defaults = $this->defaults;
        $width = $defaults->widthPx;
        $height = $defaults->heightPx;
        $size = $page['size'] ?? 'auto';
        if (is_array($size)) {
            $width = $size[0]->resolve($this->fontSizePx);
            $height = $size[1]->resolve($this->fontSizePx);
        } elseif (($size === 'portrait' && $width > $height) || ($size === 'landscape' && $height > $width)) {
            [$width, $height] = [$height, $width];
        }
        $top = ($page['margin-top'] ?? null)?->resolve($this->fontSizePx, $height) ?? $defaults->marginTopPx;
        $right = ($page['margin-right'] ?? null)?->resolve($this->fontSizePx, $width) ?? $defaults->marginRightPx;
        $bottom = ($page['margin-bottom'] ?? null)?->resolve($this->fontSizePx, $height) ?? $defaults->marginBottomPx;
        $left = ($page['margin-left'] ?? null)?->resolve($this->fontSizePx, $width) ?? $defaults->marginLeftPx;
        $width = $this->sheetLength($page['width'] ?? null, $width, $left, $right);
        $height = $this->sheetLength($page['height'] ?? null, $height, $top, $bottom);

        return new Paper($width, $height, 0, $top, $right, $bottom, $left);
    }

    private function sheetLength(?Length $content, int $size, int $start, int $end): int
    {
        if ($content === null) {
            return $size;
        }

        return $start + $content->resolve($this->fontSizePx, $size) + $end;
    }

    public function pageName(Element $element): ?string
    {
        return $this->styles[$element]['page'][1] ?? null;
    }

    public function reservesSpace(Element $element): bool
    {
        $style = $this->styles[$element] ?? [];
        foreach (['height', 'min-height', 'padding-top', 'padding-bottom'] as $name) {
            if (isset($style[$name][1]) && !$style[$name][1]->isZero()) {
                return true;
            }
        }

        return isset($style['border']) && !$style['border'][1][0]->isZero();
    }

    public function properties(Element $element, Paper $paper, string $parentColor = Color::BLACK): array
    {
        $properties = [];
        foreach ($this->styles[$element] ?? [] as $name => [, $value]) {
            if ($value instanceof Length && $value->isZero()) {
                $value = 0;
            } elseif ($value instanceof Length && !$value->isPercentage()) {
                $value = $value->resolve($this->fontSizePx, paper: $paper);
            } elseif ($name === 'border') {
                $value[0] = $value[0]->resolve($this->fontSizePx, paper: $paper);
            }
            $properties[$name] = $value;
        }
        $properties['color'] = Color::resolve($properties['color'] ?? null, $parentColor);
        if (($properties['background-color'] ?? null) === Color::CURRENT) {
            $properties['background-color'] = $properties['color'];
        }
        if (($properties['border'][1] ?? null) === Color::CURRENT) {
            $properties['border'][1] = $properties['color'];
        }

        return $properties;
    }

    private static function withoutComments(string $css, ?array &$strings = null): string
    {
        // The rule and declaration parsers can split on punctuation inside quoted strings.
        $pattern = <<<'REGEX'
            ~(?:/\*.*?\*/)+|"(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+'|["'\x0b\x1f]~s
            REGEX;
        $clean = preg_replace_callback($pattern, static function (array $match) use ($css, &$strings): string {
            [$comment, $start] = $match[0];
            if ($comment[0] !== '/') {
                if ($strings === null || strlen($comment) === 1) {
                    throw new InvalidArgumentException('The CSS string is invalid.');
                }
                $strings[] = self::stringValue(substr($comment, 1, -1));

                return "\x1f".array_key_last($strings)."\x1f";
            }
            $before = $start > 0 ? $css[$start - 1] : '';
            $end = $start + strlen($comment);
            $after = $css[$end] ?? '';

            // CSS Syntax §6.2 allows a comment but forbids whitespace between the
            // + delimiter and the n identifier. A minus sign or number must share
            // a token with n.
            if ($before === '+' && ($after === 'n' || $after === 'N')) {
                return '';
            }
            if (($before === '.' && preg_match('/\d/', $after))
                || ($after === '.' && preg_match('/\d/', $css[$end + 1] ?? ''))) {
                return ' ';
            }

            if ($before === '.' || $before === ':' || $after === '.' || $after === '#' || $after === ':') {
                return '';
            }

            return $strings === null ? ' ' : "\v";
        }, $css, flags: PREG_OFFSET_CAPTURE);
        if ($clean === null) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }

        return trim(str_replace("\f", " ", $clean));
    }

    private static function stringValue(string $raw): string
    {
        $value = preg_replace_callback('~\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n\f])?|\r\n|[\r\n\f]|(.))|[\r\n\f]~is',
            static function (array $escape): string {
                if ($escape[0][0] !== '\\') {
                    throw new InvalidArgumentException('The CSS string is invalid.');
                }
                if (isset($escape[2])) {
                    return $escape[2];
                }
                if (!isset($escape[1])) {
                    return '';
                }
                $code = hexdec($escape[1]);
                if ($code > 127) {
                    throw new InvalidArgumentException('Galley supports only printable ASCII text.');
                }

                return chr($code);
            }, $raw);
        if ($value === null || preg_match('/[^\t\r\n\f\x20-\x7e]/', $value)) {
            throw new InvalidArgumentException('Galley supports only printable ASCII text.');
        }

        return $value;
    }

    private function read(HTMLDocument $document, string $css, MediaMatch $media): void
    {
        $strings = [];
        // Replacing a comment with a space can introduce a descendant combinator.
        $source = self::withoutComments($css, $strings);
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
                $media = MediaMatch::evaluate(trim(substr($prelude, 6)), $this->defaults)->within($media);
                continue;
            }

            if (preg_match('/\A@page(?=\s|:|\z)/i', $prelude)) {
                $declarations = self::pageDeclarations($css, $offset, $strings);
                $this->readPage(trim(substr($prelude, 5)), $declarations, $media);
                continue;
            }
            if (!preg_match('/([^{}]*)\}\s*/A', $css, $block, 0, $offset)) {
                throw new InvalidArgumentException('Invalid CSS rule.');
            }
            $offset += strlen($block[0]);

            $declarations = Declarations::parse($block[1]);
            $selectors = substr($source, $start, strlen($rule[1]));
            foreach (explode(',', $selectors) as $entry) {
                $selector = Selector::parse(trim($entry));
                foreach ($selector->elements($document) as $element) {
                    $this->apply($element, $declarations, $selector->specificity, $media);
                }
            }
        }
        if ($parents !== []) {
            throw new InvalidArgumentException('Invalid CSS rule.');
        }
    }

    private static function pageDeclarations(string $css, int &$offset, array $strings): array
    {
        $declarations = [];
        while (preg_match('/([^{}]*)([{}])\s*/A', $css, $block, 0, $offset)) {
            $offset += strlen($block[0]);
            if ($block[2] === '}') {
                array_push($declarations, ...Declarations::parse($block[1], page: true));

                return $declarations;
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
            array_push($declarations, ...Declarations::parse(substr($block[1], 0, $start), page: true));
            array_push($declarations, ...Declarations::marginBox($name, $inner[1], $strings));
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
                || ($parts[1] !== '' && !Declarations::isPageName($parts[1]))) {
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

    private function apply(
        Element $element,
        array $declarations,
        array $specificity,
        MediaMatch $media = MediaMatch::AnySize,
    ): void {
        $tag = $element->localName;
        foreach ($declarations as [$property, $value]) {
            $supported = match ($property) {
                'display' => match ($tag) {
                    'html', 'body', 'p', 'div' => $value === 'none' || $value === 'block',
                    'span', 'br' => $value === 'none' || $value === 'inline',
                    default => false,
                },
                'page', 'color', 'text-align' => in_array($tag, ['html', 'body', 'p', 'div'], true),
                'print-color-adjust', 'font-size' => $tag === 'html',
                'border' => $tag === 'p' || $tag === 'div',
                default => in_array($tag, ['body', 'p', 'div'], true),
            };
            if (!$supported) {
                throw new InvalidArgumentException("Unsupported CSS property on <{$tag}>: {$property}.");
            }
        }

        if ($media === MediaMatch::None) {
            return;
        }

        $properties = $this->styles[$element] ?? [];
        self::cascade($properties, $declarations, $specificity);
        $this->styles[$element] = $properties;
        $this->mayHideElements = $this->mayHideElements || ($properties['display'][1] ?? null) === 'none';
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
