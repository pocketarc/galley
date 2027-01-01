<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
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
use PocketArc\Galley\Css\TextDecoration;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Paginator;
use PocketArc\Galley\Paper;
use PocketArc\Galley\PdfWriter;
use stdClass;
use WeakMap;

final class FirstPageResolver
{
    private const int GEOMETRY_CACHE_LIMIT = 8;

    private bool $needsViewportCheck = false;
    private array $heightKeys = [];
    private readonly WeakMap $percentageRows;
    private array $openingErrors = [];
    private array $deferredMargins = [];
    private array $labelMeasurements = [];
    private array $pagination = [];
    private array $pendingChecks = [];
    private array $queuedChecks = [];
    private array $pendingMargins = [];
    private array $checkProgress = [];
    private array $rejectedBlocks = [];
    private readonly LineBreaker $rootBreaker;

    public function __construct(
        private readonly Stylesheet $styles, private readonly ?Closure $checkOpening = null, private readonly ?string $language = null,
        private readonly ?Closure $measurePagination = null,
    ) {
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
            $this->pendingMargins = [];
            // A border with zero width on one page can become visible on its replacement.
            if ($this->needsViewportCheck && $select($name) !== $name) {
                throw new InvalidArgumentException(
                    'The first page depends on a border width that differs between sheets.'
                    .' Use the same fixed border width on both sheets.'
                );
            }

            return $name;
        } finally {
            $this->heightKeys = $this->openingErrors = $this->rejectedBlocks = $this->deferredMargins = [];
            $this->labelMeasurements = [];
            $this->pendingChecks = $this->queuedChecks = $this->checkProgress = $this->pendingMargins = $this->pagination = [];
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
        $before = $this->pendingMargins;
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

        $after = $this->pendingMargins;
        $this->pendingMargins = $before;
        if ($this->reservesSpace($parent, $childMargins, $parentHeight, $name, $font, $firstPage, $height)) {
            return $name;
        }
        $this->pendingMargins = $after;
        if ($firstPage === null && $this->checkOpening !== null) {
            $this->rememberChecks($height, $parentHeight);
        }
        $margin = $styles->hasVerticalMargin($parent);
        if ($margin && $this->checkOpening !== null && $styles->isBlock($parent)) {
            $this->collapseMargins($styles->elementStyle($parent), $font);
        }
        $hasMargins = $hasMargins || $childMargins || $margin;

        return null;
    }

    private function rememberChecks(HeightResolver $context, ?HeightResolver $parent): void
    {
        // A border can have zero width even when its viewport terms can't be resolved individually.
        foreach ($context->viewportValidators as $axes => $validator) {
            foreach ($validator->additions($parent->viewportValidators[$axes] ?? null) as $key => $check) {
                $this->queueCheck($axes, $key, $check);
            }
        }
        $width = $context->width;
        $basis = $parent?->width;
        if ($width !== null && $width !== $basis) {
            $key = 'width:'.($basis === null ? 0 : spl_object_id($basis)).'|'.implode('|', iterator_to_array($width->siblingKeys()));
            $this->queueCheck($width->axes, $key,
                fn (string $name) => $width->resolve($name, $this->styles, $this->heightKey(...), $this->rootBreaker));
        }
    }

    private function queueCheck(int $axes, string $key, Closure $check): void
    {
        if (!isset($this->queuedChecks[$axes][$key])) {
            $this->pendingChecks[$axes][] = $check;
            $this->queuedChecks[$axes][$key] = true;
        }
    }

    private function collapseMargins(array $style, ComputedFont $font): void
    {
        $root = $this->styles->rootFont;
        foreach (['margin-top', 'margin-bottom'] as $property) {
            $length = $style[$property][1] ?? null;
            if ($length === null || $length->isZero()) {
                continue;
            }
            if ($length->usesViewport()) {
                [$unit] = $length->viewportTerm();
                if (!isset($this->pendingMargins[$unit]) || $this->pendingMargins[$unit]->alwaysAtMost($length, $font, $root)) {
                    $this->pendingMargins[$unit] = $length;
                }
            } else {
                try {
                    $this->pendingMargins['px'] = max($this->pendingMargins['px'] ?? 0, $font->pixels($length, $root));
                } catch (InvalidArgumentException $error) {
                    $this->pendingMargins['error'] = $error;
                }
            }
        }
    }

    private static function dimensions(Paper $paper, int $axes): string
    {
        $width = $axes & Length::VIEWPORT_WIDTH ? $paper->printableWidthPx : 0;
        $height = $axes & Length::VIEWPORT_HEIGHT ? $paper->printableHeightPx : 0;

        return $width.'x'.$height;
    }

    private function heightKey(string $name, int $axes): stdClass
    {
        $key = 'error:'.$name;
        $entry = $this->heightKeys[$key] ?? null;
        if ($entry === null) {
            try {
                $key = self::dimensions($this->styles->paperFor($name, 0), $axes);
                $entry = $this->heightKeys[$key] ?? new stdClass();
            } catch (InvalidArgumentException $error) {
                $entry = $error;
            }
        }

        // Each cached page size can retain the heights of every ancestor block.
        self::rememberGeometry($this->heightKeys, $key, $entry);
        if ($entry instanceof InvalidArgumentException) {
            throw $entry;
        }

        return $entry;
    }

    private static function rememberGeometry(array &$cache, string $key, object $entry): void
    {
        if (array_key_last($cache) === $key) {
            return;
        }
        unset($cache[$key]);
        if (count($cache) >= self::GEOMETRY_CACHE_LIMIT) {
            unset($cache[array_key_first($cache)]);
        }
        $cache[$key] = $entry;
    }

    public function firstPageContext(
        Element|PseudoElement $element, ?HeightResolver $parent, ?ComputedFont $inherited = null,
    ): array {
        $style = $this->styles->elementStyle($element);
        $root = $this->styles->rootFont;
        $font = $inherited?->child($style, $root) ?? $root;
        $decoration = $this->decoration($element, $style, $font, $parent->decoration ?? []);
        $validators = $this->viewportValidators($style, $font, $parent, $decoration);
        if (!$this->styles->isBlock($element)) {
            // Viewport lengths on inline ancestors can affect validation without changing the basis for either percentage.
            $context = $parent?->forInline($validators, $decoration)
                ?? new HeightResolver(0, null, $validators, decoration: $decoration);

            return [$context, $font];
        }
        $isRoot = $element instanceof Element && $element->localName === 'html';
        $hasBox = !$isRoot || array_any(array_keys($style), Stylesheet::rootBoxProperty(...));
        $blockWidth = FirstPageWidth::forBlock($parent?->width, $style, $font, $root, $hasBox);
        $row = FirstPageRow::forBlock($parent, $style, $font, $root, $isRoot && $hasBox);
        if (!$parent?->isDefinite()) {
            $parent = null;
        }
        $height = $style['height'][1] ?? null;
        if ($height === null || ($height->isPercentage() && $parent === null)) {
            $context = new HeightResolver(0, null, $validators, $blockWidth, $decoration, $row);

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
            $resolve = static fn (string $name) => new FirstPageHeight(0);

            return [new HeightResolver(0, $resolve, $validators, $blockWidth, $decoration, $row), $font];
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
        foreach ($borderBox ? ['padding-top', 'padding-bottom'] : [] as $padding) {
            if (isset($style[$padding][1])) {
                $lengths[$padding] = $style[$padding][1];
            }
        }
        $borders = $borderBox ? $row->borders : [];
        $borderAxes = 0;
        foreach ($borders as $width) {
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

        return [new HeightResolver($axes, $resolve, $validators, $blockWidth, $decoration, $row), $font];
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

    private function decoration(Element|PseudoElement $element, array $style, ComputedFont $font, array $parent): array
    {
        $tag = $element instanceof PseudoElement ? 'span' : $element->localName;
        $values = [];
        foreach (['text-decoration-line', 'text-decoration-thickness', 'text-underline-offset'] as $property) {
            $value = $style[$property][1] ?? null;
            if ($value instanceof LengthSum) {
                $value = $value->usesViewport() ? [$value, $font, $this->constraintKey($property, $value, $font)] : 'auto';
            }
            $values[$property] = $value;
        }

        return TextDecoration::metrics($tag, $values, $parent);
    }

    private function viewportValidators(array $style, ComputedFont $font, ?HeightResolver $parent, array $decoration): array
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
        foreach (TextDecoration::activeLengths($decoration) as $value) {
            if (!is_array($value)) {
                continue;
            }
            // Font-relative lengths use the font size where the decoration is declared. Percentages use the font size where it applies.
            [$length, $source, $signature] = $value;
            $axes = $length->viewportAxes();
            $validators[$axes] = ViewportValidator::extend(
                $validators[$axes] ?? null,
                'decoration:'.$font->sizePx.':'.$signature,
                fn (string $sheet) => $this->heightKey($sheet, $axes),
                function (string $sheet) use ($length, $source, $font): void {
                    $value = $length->computed($source, $this->styles->rootFont, $this->styles->paperFor($sheet, 0));
                    if ($value instanceof LengthSum) {
                        $value->resolvePercentage($font->sizePx);
                    }
                },
            );
        }
        $percentages = $parent?->isDefinite()
            ? array_filter(self::percentageHeights($style), static fn (Length $length) => !$length->isFullPercentage())
            : [];
        if ($percentages !== []) {
            $axes = $parent->axes;
            $keys = array_map(static fn (Length $value) => $value->key(), $percentages);
            $validators[$axes] = ViewportValidator::extend(
                $validators[$axes] ?? null,
                'basis:'.spl_object_id($parent).':'.implode(':', $keys),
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
        ?HeightResolver $context = null,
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
        if ($context === null) {
            [$context] = $this->firstPageContext($element, $parentHeight);
        }
        $blockWidth = $context->width;
        // Siblings on the same sheet can have different percentage heights and height limits.
        $basis = $parentHeight ?? $this;
        $this->percentageRows[$basis] ??= [];
        $rows = &$this->percentageRows[$basis][$percentageRow ? 'height' : 'border'];
        foreach ($context->row->siblingKeys($this->styles->rootFont) as $key) {
            $rows = &$rows['row'][$key];
        }
        foreach ($constraints as $property => $length) {
            $key = $this->constraintKey($property, $length, $font);
            $rows = &$rows[$property][$key];
        }
        foreach (TextDecoration::activeLengths($context->decoration) as $property => $value) {
            if (is_array($value)) {
                $rows = &$rows['decoration'][$property][$font->sizePx][$value[2]];
            }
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
            $parentHeight, $pageName, $firstPage, $constraints, $font, $percentageRow, $context,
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

    private function checkOnce(string $key, Closure $check): ?string
    {
        if (!array_key_exists($key, $this->openingErrors)) {
            try {
                $check();
                $this->openingErrors[$key] = null;
            } catch (InvalidArgumentException $error) {
                $this->openingErrors[$key] = $error->getMessage();
            }
        }

        return $this->openingErrors[$key];
    }

    private function openingError(string $name, Paper $paper, int $minimum): ?string
    {
        $error = $this->checkOnce('page:'.$name, function () use ($name, $paper): void {
            $this->styles->pageOutlineFor($name, 0);
            if ($this->styles->needsPageNumbers) {
                $rules = $this->styles->marginsFor($name, 0, viewport: $paper);
                $this->checkMargins($name, $paper, $rules);
                if (array_any($rules['boxes'], static fn (array $box) => $box['content']->needsPagination())) {
                    $this->deferredMargins[$name] = $rules;
                }
            }
        });
        // The second pass reports a separate error for any earlier block that needs this sheet.
        if ($error !== null || $this->checkOpening === null || isset($this->rejectedBlocks[$name])) {
            return $error;
        }
        // The largest collapsed margin before the block sets the minimum space before its first row.
        foreach ($this->pendingMargins as $margin) {
            if ($margin instanceof InvalidArgumentException) {
                return $margin->getMessage();
            }
            $pixels = $margin instanceof Length ? $margin->resolve(paper: $paper) : $margin;
            if ($pixels + $minimum > $paper->printableHeightPx) {
                return Paginator::NO_FIT;
            }
        }
        // A preceding empty block can still constrain the first row's position or width.
        foreach ($this->pendingChecks as $axes => $pending) {
            $key = self::dimensions($paper, $axes);
            $checked = $this->checkProgress[$key] ?? 0;
            if (is_string($checked)) {
                return $checked;
            }
            try {
                while (isset($pending[$checked])) {
                    $pending[$checked]($name);
                    ++$checked;
                }
                $this->checkProgress[$key] = $checked;
            } catch (InvalidArgumentException $error) {
                return $this->checkProgress[$key] = $error->getMessage();
            }
        }
        $geometry = $paper->printableWidthPx.'x'.$paper->printableHeightPx;
        $error = $this->checkOnce($geometry, fn () => ($this->checkOpening)($name, $paper));
        if ($error === null && $this->measurePagination !== null && isset($this->deferredMargins[$name])) {
            return $this->checkOnce('labels:'.$name,
                fn () => $this->checkMargins($name, $paper, $this->deferredMargins[$name], $geometry));
        }

        return $error;
    }

    private function checkMargins(string $name, Paper $paper, array $rules, ?string $geometry = null): void
    {
        $counters = PdfWriter::openingCounters($rules);
        // Pages with different names and counter values can share a running title.
        $inputs = [$geometry, $paper->widthPx];
        $dimensions = array_flip([...Declarations::PAGE_DIMENSIONS, 'margin', 'padding', 'border-width',
            'box-sizing', 'line-height', 'text-align']);
        $bounds = [];
        foreach ($rules['boxes'] as $position => $box) {
            $inputs[$position] = [$box['content'], $box['font'], $box['font-size'],
                $box['word-spacing'], $box['letter-spacing'], $box['text-transform']];
            $bounds[$position] = array_intersect_key($box, $dimensions);
        }
        $key = hash('sha256', serialize($inputs));
        $error = $this->checkOnce('measure:'.$key, function () use ($key, $name, $paper, $geometry, $rules): void {
            $pagination = null;
            if ($geometry !== null) {
                $pagination = $this->pagination[$geometry] ?? ($this->measurePagination)($name, $paper);
                if ($pagination->titles === null) {
                    $this->pagination[$geometry] = $pagination;
                } else {
                    // Each cached layout can retain the full running title and trial document.
                    self::rememberGeometry($this->pagination, $geometry, $pagination);
                }
            }
            $this->labelMeasurements[$key] = PdfWriter::measureOpeningMargins($paper, $rules, $this->language, $pagination);
        });
        if ($error === null) {
            [$completed, $labels] = $this->labelMeasurements[$key];
            // Only counters the label uses can affect whether it fits in its box.
            $values = [];
            foreach ($labels as $label) {
                foreach ($label->counterNames as $counter => $_) {
                    $values[$counter] = $counters[$counter] ?? 0;
                }
            }
            $layoutKey = hash('sha256', serialize([$key, $paper, $bounds, $values]));
            $error = $this->checkOnce('margins:'.$layoutKey, function () use ($paper, $rules, $completed, $labels, $values): void {
                new MarginLayout($this->language)->checkOpening($paper, $rules['boxes'], $completed, $labels, $values);
            });
        }
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
    }

    private function openingRowFits(string $name, Paper $paper, ?string $firstPage, int $minimum): bool
    {
        $error = $this->openingError($name, $paper, $minimum);
        if ($error === null) {
            return true;
        }
        if ($firstPage !== null) {
            throw new InvalidArgumentException($error);
        }
        $this->needsViewportCheck = true;

        return false;
    }

    private function viewportReservesSpace(
        ?HeightResolver $parentHeight, string $pageName, ?string $firstPage, array $constraints, ComputedFont $font,
        bool $percentageRow, HeightResolver $context,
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
                    if ($firstPage === null) {
                        $this->rejectedBlocks[$pageName] = true;
                    }

                    return $required;
                }
                if ($required && !$border) {
                    return true;
                }
            }
        }
        if (!$border && !$percentageRow) {
            return false;
        }
        try {
            // The parent's height is resolved even when the border alone creates a row.
            $candidate = $parentHeight?->resolved($pageName);
            if ($border || $candidate?->height > 0) {
                // Sheets of the same width can have different printable heights.
                $paper ??= $this->styles->paperFor($pageName, 0);
                $this->rootBreaker->checkPaper($paper);
                $context->validate($pageName);
                $context->width?->resolve($pageName, $this->styles, $this->heightKey(...), $this->rootBreaker);
                $minimum = $context->row->check($pageName, $this->styles, $paper, $this->heightKey(...));

                return $this->openingRowFits($pageName, $paper, $firstPage, $minimum);
            }
        } catch (InvalidArgumentException $error) {
            if ($firstPage === null) {
                $this->rejectedBlocks[$pageName] = true;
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
