<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;
use InvalidArgumentException;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\FirstPageHeight;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Css\PseudoElement;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Paper;
use stdClass;
use WeakMap;

final class FirstPageResolver
{
    private const int HEIGHT_CACHE_LIMIT = 8;

    private bool $needsViewportCheck = false;
    private array $heightKeys = [];
    private readonly WeakMap $percentageRows;
    private readonly LineBreaker $rootBreaker;

    public function __construct(private readonly Stylesheet $styles)
    {
        $this->percentageRows = new WeakMap();
        $this->rootBreaker = new LineBreaker($styles->font, $styles->fontSizePx, $styles->lineHeightPx);
    }

    public function resolve(Element $root, Element $body, string $name): string
    {
        // The first page's dimensions determine the size of viewport units.
        $basis = new HeightResolver(Length::VIEWPORT_HEIGHT, $this->styles->firstPageHeight(...));
        [$height, $font] = $this->firstPageContext($root, $basis);
        $select = fn (?string $firstPage = null) => $this->firstPageName(
            $body, $name, $height, $font, firstPage: $firstPage,
        ) ?? $name;
        try {
            $name = $select();
            // A border with zero width on one page can become visible on its replacement.
            if ($this->needsViewportCheck && $select($name) !== $name) {
                throw new InvalidArgumentException(
                    'The first page depends on a border width that differs between sheets.'
                    .' Use the same fixed border width on both sheets.'
                );
            }

            return $name;
        } finally {
            $this->heightKeys = [];
            $this->needsViewportCheck = false;
        }
    }

    private function firstPageName(
        Element|PseudoElement $parent,
        string $name,
        ?HeightResolver $parentHeight,
        ComputedFont $font,
        string $collapse = 'collapse',
        bool &$hasMargins = false,
        ?string $firstPage = null,
    ): ?string {
        $styles = $this->styles;
        $childMargins = false;
        if ($styles->hasInsideMarker($parent)) {
            return $name;
        }
        [$height, $font] = $this->firstPageContext($parent, $parentHeight, $font);
        $collapse = $styles->whiteSpaceCollapse($parent, $collapse);
        $content = match ($collapse) {
            'collapse' => '/\S/',
            'preserve-breaks' => '/\S|\n/',
            default => '/./s',
        };
        foreach (Markup::nodes($parent, $styles) as $node) {
            if ($node instanceof Text || is_string($node)) {
                $text = is_string($node) ? $node : $node->data;
                if (preg_match($content, str_replace([TextRun::ZERO_WIDTH_SPACE, TextRun::SOFT_HYPHEN], '', $text))) {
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
                $first = $this->firstPageName($node, $styles->pageName($node) ?? $name,
                    $height, $font, $collapse, $childMargins, $firstPage);
                if ($first !== null) {
                    return $first;
                }
            }
        }

        if ($this->reservesSpace($parent, $childMargins, $parentHeight, $name, $font, $firstPage, $height?->width)) {
            return $name;
        }
        $hasMargins = $hasMargins || $childMargins || $styles->hasVerticalMargin($parent);

        return null;
    }

    private function heightKey(string $name, int $axes): stdClass
    {
        $key = 'error:'.$name;
        $entry = $this->heightKeys[$key] ?? null;
        if ($entry === null) {
            try {
                $paper = $this->styles->paperFor($name, 0);
                $width = $axes & Length::VIEWPORT_WIDTH ? $paper->printableWidthPx : 0;
                $height = $axes & Length::VIEWPORT_HEIGHT ? $paper->printableHeightPx : 0;
                $key = $width.'x'.$height;
                $entry = $this->heightKeys[$key] ?? new stdClass();
            } catch (InvalidArgumentException $error) {
                $entry = $error;
            }
        }

        // Each cached page size can retain the heights of every ancestor block.
        if (array_key_last($this->heightKeys) !== $key) {
            unset($this->heightKeys[$key]);
            if (count($this->heightKeys) >= self::HEIGHT_CACHE_LIMIT) {
                unset($this->heightKeys[array_key_first($this->heightKeys)]);
            }
            $this->heightKeys[$key] = $entry;
        }
        if ($entry instanceof InvalidArgumentException) {
            throw $entry;
        }

        return $entry;
    }

    public function firstPageContext(
        Element|PseudoElement $element, ?HeightResolver $parent, ?ComputedFont $inherited = null,
    ): array {
        $style = $this->styles->elementStyle($element);
        $root = $this->styles->rootFont;
        $font = $inherited?->child($style, $root) ?? $root;
        $validators = $this->viewportValidators($style, $font, $parent);
        if (!$this->styles->isBlock($element)) {
            // Viewport lengths on inline ancestors can affect validation without changing the basis for either percentage.
            $context = $parent?->withValidators($validators);
            if ($context === null && $validators !== []) {
                $context = new HeightResolver(0, null, $validators);
            }

            return [$context, $font];
        }
        $hasBox = !($element instanceof Element && $element->localName === 'html')
            || array_any(array_keys($style), Stylesheet::rootBoxProperty(...));
        $blockWidth = FirstPageWidth::forBlock($parent?->width, $style, $font, $hasBox);
        if (!$parent?->isDefinite()) {
            $parent = null;
        }
        $height = $style['height'][1] ?? null;
        if ($height === null || ($height->isPercentage() && $parent === null)) {
            $context = $validators === [] && $blockWidth === null ? null : new HeightResolver(0, null, $validators, $blockWidth);

            return [$context, $font];
        }
        $minimum = $style['min-height'][1] ?? null;
        $maximum = $style['max-height'][1] ?? null;
        if ($parent === null) {
            $minimum = $minimum?->isPercentage() ? null : $minimum;
            $maximum = $maximum?->isPercentage() ? null : $maximum;
        }
        $heights = $this->heightConstraints($height, $minimum, $maximum, $font);
        if ($heights === []) {
            return [new HeightResolver(0, static fn (string $name) => new FirstPageHeight(0), $validators, $blockWidth), $font];
        }
        $borderBox = ($style['box-sizing'][1] ?? null) === 'border-box';
        $initial = array_filter($heights, static fn (Length $length) => $length->isPercentage());
        if ($initial === []) {
            $parent = null;
        }
        $lengths = array_diff_key($heights, $initial);
        if ($borderBox) {
            $initial['box-sizing'] = 'border-box';
        }
        $borders = [];
        $borderAxes = 0;
        foreach ($borderBox ? ['top', 'bottom'] : [] as $side) {
            $padding = 'padding-'.$side;
            if (isset($style[$padding][1])) {
                $lengths[$padding] = $style[$padding][1];
            }
            if (!Stylesheet::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                continue;
            }
            $property = 'border-'.$side.'-width';
            $width = $style[$property][1] ?? null;
            if ($width instanceof LengthSum && $width->usesViewport()) {
                $width = $width->forBorderSelection($font, $root);
            }
            $borders[$property] = $width;
            $borderAxes |= $width?->viewportAxes() ?? 0;
        }
        $axes = $borderAxes | ($parent->axes ?? 0);
        $viewportLengths = [];
        foreach ($lengths as $property => $length) {
            $dependencies = $length->viewportAxes();
            if ($dependencies !== 0) {
                $viewportLengths[$property] = $length;
                $axes |= $dependencies;
            }
        }

        $resolve = function (string $name) use (
            $initial, $lengths, $borders, $font, $root, $parent, $viewportLengths, $borderAxes, $axes,
        ): FirstPageHeight {
            static $content = new WeakMap();
            $key = $axes === 0 ? $this : $this->heightKey($name, $axes);
            if (!isset($content[$key])) {
                try {
                    $paper = $borderAxes !== 0 || $viewportLengths !== [] ? $this->styles->paperFor($name, 0) : null;
                    $values = $initial;
                    $deferredError = null;
                    foreach ($borders as $property => $width) {
                        try {
                            $values[$property] = $this->styles->lineWidth($font, $width, $paper);
                        } catch (InvalidArgumentException $error) {
                            $deferredError ??= $error;
                            // A fractional border width can fill the block on either sheet after a swap.
                            if ($paper !== null && $width?->usesViewport()) {
                                $fraction = $width->viewportFraction($paper);
                                if ($fraction !== null && $fraction->sign > 0) {
                                    $values[$property] = $fraction;
                                }
                            }
                        }
                    }
                    foreach ($lengths as $property => $length) {
                        try {
                            $values[$property] = $length->isZero() ? 0 : $font->pixels($length, $root, viewport: $paper);
                        } catch (InvalidArgumentException $error) {
                            if ($paper === null || !isset($viewportLengths[$property])) {
                                throw $error;
                            }
                            // Fractional padding can fill the space left after a border swap.
                            $values[$property] = $length->viewportFraction($paper) ?? throw $error;
                            $deferredError ??= $error;
                        }
                    }
                    $basis = $parent?->upperBound($name);
                    $content[$key] = FirstPageHeight::forBlock($values, $basis,
                        $this->styles->mayHavePageBorder ? $viewportLengths : [], $borderAxes !== 0, $deferredError);
                } catch (InvalidArgumentException $error) {
                    $content[$key] = $error;
                }
            }
            if ($content[$key] instanceof InvalidArgumentException) {
                throw $content[$key];
            }

            return $content[$key];
        };

        return [new HeightResolver($axes, $resolve, $validators, $blockWidth), $font];
    }

    private static function viewportLengths(array $style): iterable
    {
        foreach ($style as $property => [, $length]) {
            if ($length instanceof TextIndent) {
                $length = $length->length;
            } elseif ($property === 'overflow-clip-margin') {
                $length = $length[1];
            }
            if ((!$length instanceof Length && !$length instanceof LengthSum) || !$length->usesViewport()) {
                continue;
            }
            $index = array_search($property, Declarations::BORDER_WIDTHS, true);
            if ($index !== false && !Stylesheet::reservesBorderWidth($style[Declarations::BORDER_STYLES[$index]][1] ?? null)) {
                continue;
            }
            yield $property => $length;
        }
    }

    private function validateLength(string $property, Length|LengthSum $length, ComputedFont $font, Paper $paper): void
    {
        if ($length instanceof Length) {
            $font->pixels($length, $this->styles->rootFont, viewport: $paper);
            return;
        }
        $value = $length->computed($font, $this->styles->rootFont, $paper);
        if ($property === 'vertical-align' && $value instanceof LengthSum) {
            $value->resolvePercentage($font->lineHeightPx);
        }
    }

    private static function percentageHeights(array $style): array
    {
        $percentages = [];
        foreach (['height', 'min-height', 'max-height'] as $property) {
            $length = $style[$property][1] ?? null;
            if ($length?->isPercentage() && !$length->isZero()) {
                $percentages[$property] = $length;
            }
        }

        return $percentages;
    }

    private function viewportValidators(array $style, ComputedFont $font, ?HeightResolver $parent): array
    {
        $validators = $parent->viewportValidators ?? [];
        foreach (self::viewportLengths($style) as $property => $length) {
            $axes = $length->viewportAxes();
            $validators[$axes] = ViewportValidator::extend(
                $validators[$axes] ?? null,
                $this->constraintKey($property, $length, $font, validationOnly: true),
                fn (string $sheet) => $this->heightKey($sheet, $axes),
                fn (string $sheet) => $this->validateLength($property, $length, $font, $this->styles->paperFor($sheet, 0)),
            );
        }
        $percentages = $parent?->isDefinite()
            ? array_filter(self::percentageHeights($style), static fn (Length $length) => !$length->isFullPercentage())
            : [];
        if ($percentages !== []) {
            $axes = $parent->axes;
            $validators[$axes] = ViewportValidator::extend(
                $validators[$axes] ?? null,
                'basis:'.spl_object_id($parent),
                fn (string $sheet) => $axes === 0 ? $this : $this->heightKey($sheet, $axes),
                static fn (string $sheet) => BlockHeight::resolvedHeights($percentages, $parent->resolved($sheet)->height),
            );
        }

        return $validators;
    }

    private function constraintKey(
        string $property, Length|LengthSum $length, ComputedFont $font, bool $validationOnly = false,
    ): string {
        if ($length instanceof Length) {
            return $length->key();
        }
        $fixed = $length->fixedPx;
        $key = '';
        foreach ($length->terms as [$sign, $term]) {
            if ($term->usesViewport()) {
                $key .= ':'.$sign.':'.$term->key();
            } elseif ($term->isPercentage() && !$term->isZero()) {
                $key .= ':percent:'.$sign.':'.$term->key();
                if ($property === 'vertical-align') {
                    $key .= ':line:'.$font->lineHeightPx;
                    $validationOnly = false;
                }
            } elseif (!$term->isZero()) {
                try {
                    $fixed += $sign * $font->pixels($term, $this->styles->rootFont);
                } catch (InvalidArgumentException) {
                    $key .= ':invalid:'.$term->key();
                }
            }
        }

        // Individual viewport terms can resolve to fractional pixels even when their sum is zero.
        return $validationOnly && $length->withinPixelLimit($fixed) ? $key : $fixed.$key;
    }

    private function heightConstraints(
        Length $height, ?Length $minimum, ?Length $maximum, ComputedFont $font,
    ): array {
        $root = $this->styles->rootFont;
        if ($minimum?->isZero()) {
            $minimum = null;
        }
        if ($height->isZero() || $maximum?->isZero()) {
            return $minimum === null ? [] : ['height' => $minimum];
        }
        // If either height or max-height never exceeds min-height, the other cannot affect the used height.
        if ($minimum !== null && ($height->alwaysAtMost($minimum, $font, $root)
            || $maximum?->alwaysAtMost($minimum, $font, $root))) {
            return ['height' => $minimum];
        }

        if ($maximum !== null) {
            if ($height->alwaysAtMost($maximum, $font, $root)) {
                $maximum = null;
            } elseif ($maximum->alwaysAtMost($height, $font, $root)) {
                $height = $maximum;
                $maximum = null;
            }
        }
        if ($minimum !== null && $minimum->alwaysAtMost($height, $font, $root)
            && ($maximum === null || $minimum->alwaysAtMost($maximum, $font, $root))) {
            $minimum = null;
        }

        return array_filter(['height' => $height, 'min-height' => $minimum, 'max-height' => $maximum]);
    }

    public function reservesSpace(
        Element|PseudoElement $element,
        bool $childMargins = false,
        ?HeightResolver $parentHeight = null,
        string $pageName = '',
        ?ComputedFont $font = null,
        ?string $firstPage = null,
        ?FirstPageWidth $blockWidth = null,
    ): bool {
        $style = $this->styles->elementStyle($element);
        if ($childMargins && Stylesheet::isFlowRoot($style['display'][1] ?? null)) {
            return true;
        }
        if (isset($style['marker']) && ($style['list-style-position'][1] === 'outside' || $this->styles->hasInsideMarker($element))) {
            return true;
        }
        $percentageRow = false;
        $definite = $parentHeight?->isDefinite() ?? false;
        $maximum = $style['max-height'][1] ?? null;
        if ($maximum?->isPercentage() && !$definite) {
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
            $percentageRow = $definite;
        }

        $font ??= $this->styles->rootFont;
        $hasViewportBorder = false;
        foreach (['top', 'bottom'] as $side) {
            if (!Stylesheet::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                continue;
            }
            $width = $style['border-'.$side.'-width'][1] ?? null;
            if ($width instanceof LengthSum && $width->usesViewport()) {
                $hasViewportBorder = true;
            } elseif ($width instanceof LengthSum) {
                if ($this->styles->lineWidth($font, $width) > 0) {
                    return true;
                }
            } elseif (!$width?->isZero()) {
                return true;
            }
        }

        if (!$hasViewportBorder && !$percentageRow) {
            return false;
        }
        $constraints = iterator_to_array(self::viewportLengths($style));
        // A border alone can give an empty block a row when its percentage height resolves to zero.
        $percentages = $definite ? self::percentageHeights($style) : [];
        $blockWidth ??= FirstPageWidth::forBlock($parentHeight?->width, $style, $font);
        // Siblings on the same sheet can have different percentage heights and height limits.
        $basis = $parentHeight ?? $this;
        $this->percentageRows[$basis] ??= [];
        $rows = &$this->percentageRows[$basis][$percentageRow ? 'height' : 'border'];
        foreach ($constraints + $percentages as $property => $length) {
            $key = $this->constraintKey($property, $length, $font);
            $rows = &$rows[$property][$key];
        }
        if ($blockWidth !== null && $blockWidth !== $parentHeight?->width) {
            foreach ($blockWidth->siblingKeys() as $key) {
                $rows = &$rows['width'][$key];
            }
        }
        $cached = $rows['sheets'][$pageName] ?? null;
        if ($cached !== null && $cached[0] === $firstPage) {
            return $cached[1];
        }
        $reserves = $this->viewportReservesSpace(
            $parentHeight, $pageName, $firstPage, $constraints, $font, $percentages, $percentageRow, $blockWidth,
        );
        $rows['sheets'][$pageName] = [$firstPage, $reserves];

        return $reserves;
    }

    private function hasVerticalBorder(array $borders, ComputedFont $font, Paper $paper): bool
    {
        $visible = false;
        // A fractional term in either border width can allow skipping the sheet even when the opposite border has a positive width.
        foreach ($borders as $width) {
            if ($this->styles->lineWidth($font, $width, $paper) > 0) {
                $visible = true;
            }
        }

        return $visible;
    }

    private function viewportReservesSpace(
        ?HeightResolver $parentHeight, string $pageName, ?string $firstPage, array $constraints, ComputedFont $font,
        array $percentages, bool $percentageRow, ?FirstPageWidth $blockWidth,
    ): bool {
        $border = false;
        $paper = null;
        $borders = array_intersect_key($constraints, ['border-top-width' => true, 'border-bottom-width' => true]);
        if ($borders !== []) {
            $this->needsViewportCheck = true;
            $replacing = $firstPage !== null && $firstPage !== $pageName;
            $required = $replacing && $this->hasVerticalBorder($borders, $font, $this->styles->paperFor($firstPage, 0));
            if (!$replacing || $required) {
                try {
                    $paper = $this->styles->paperFor($pageName, 0);
                    $border = $this->hasVerticalBorder($borders, $font, $paper);
                } catch (InvalidArgumentException $error) {
                    if ($firstPage === $pageName) {
                        throw $error;
                    }

                    return $required;
                }
                if ($required && !$border) {
                    return true;
                }
                unset($constraints['border-top-width'], $constraints['border-bottom-width']);
            }
        }
        if (!$border && !$percentageRow) {
            return false;
        }
        try {
            // The parent's height is resolved even when the border alone creates a row.
            $candidate = $parentHeight?->__invoke($pageName, $border);
            if ($border || $candidate?->height > 0) {
                // Sheets of the same width can have different printable heights.
                $paper ??= $this->styles->paperFor($pageName, 0);
                $this->rootBreaker->checkPaper($paper);
                if ($percentages !== []) {
                    BlockHeight::resolvedHeights($percentages, $candidate->height);
                }
                foreach ($constraints as $property => $length) {
                    $this->validateLength($property, $length, $font, $paper);
                }
                $blockWidth?->resolve($pageName, $this->styles, $this->heightKey(...), $this->rootBreaker);

                return true;
            }
        } catch (InvalidArgumentException $error) {
            if ($firstPage === null) {
                $this->needsViewportCheck = true;
                return false;
            }
            if ($border || $firstPage === $pageName || $parentHeight($firstPage)->height > 0) {
                throw $error;
            }

            return false;
        }
        if (!$candidate?->checkBorders) {
            return false;
        }
        $this->needsViewportCheck = true;
        if ($firstPage === null || $firstPage === $pageName) {
            return false;
        }
        return $candidate->rowDependsOnBorders(
            $parentHeight($firstPage), $this->styles->pageGeometry($pageName, 0), $this->styles->pageGeometry($firstPage, 0),
        );
    }
}
