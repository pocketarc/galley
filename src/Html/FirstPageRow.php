<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use InvalidArgumentException;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Layout\HeightLimits;
use PocketArc\Galley\Layout\Paginator;
use PocketArc\Galley\Paper;
use WeakMap;

final readonly class FirstPageRow
{
    private WeakMap $results;

    private function __construct(
        private ?self $parent,
        private ?HeightResolver $basis,
        private ComputedFont $font,
        private array $lengths,
        public array $borders,
        private bool $borderBox,
        private bool $flowRoot,
        private int $axes,
    ) {
        $this->results = new WeakMap();
    }

    public static function forBlock(
        ?HeightResolver $parent, array $style, ComputedFont $font, ComputedFont $root, bool $rootBox,
    ): ?self {
        $outer = $parent?->row;
        $axes = $outer->axes ?? 0;
        $basis = null;
        $lengths = [];
        foreach (['height', 'min-height', 'max-height', 'padding-top', 'padding-bottom', 'margin-top'] as $property) {
            $length = $style[$property][1] ?? null;
            if ($length === null || ($property === 'margin-top' && $length->isZero())) {
                continue;
            }
            if ($length->isPercentage()) {
                if (!$parent?->isDefinite()) {
                    continue;
                }
                $basis = $parent;
                $axes |= $basis->axes;
            }
            $lengths[$property] = $length;
            $axes |= $length->viewportAxes();
        }
        $borders = [];
        foreach (['top', 'bottom'] as $side) {
            if (!Stylesheet::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                continue;
            }
            $property = 'border-'.$side.'-width';
            $width = $style[$property][1] ?? null;
            if ($width instanceof LengthSum && $width->usesViewport()) {
                $width = $width->forBorderSelection($font, $root);
            }
            $borders[$property] = $width;
            $axes |= $width?->viewportAxes() ?? 0;
        }
        $flowRoot = $rootBox || Stylesheet::isFlowRoot($style['display'][1] ?? null);
        if (!$flowRoot && $lengths === [] && $borders === []) {
            return $outer;
        }

        return new self($outer, $basis, $font, $lengths, $borders,
            ($style['box-sizing'][1] ?? null) === 'border-box', $flowRoot, $axes);
    }

    public function siblingKeys(ComputedFont $root): iterable
    {
        yield $this->borderBox ? 'border-box' : 'content-box';
        foreach ($this->lengths as $property => $length) {
            if ($length->usesViewport()) {
                continue;
            }
            yield $property;
            if ($length->isPercentage()) {
                yield $length->key();
            } else {
                try {
                    yield $length->isZero() ? 0 : $this->font->pixels($length, $root);
                } catch (InvalidArgumentException) {
                    yield 'invalid:'.$length->key();
                }
            }
        }
    }

    public function check(string $name, Stylesheet $styles, Paper $paper, Closure $sheetKey): int
    {
        $space = $this->resolve($name, $styles, $paper, $sheetKey);
        if (max($space['required'], $space['bottom']) > $paper->printableHeightPx) {
            throw new InvalidArgumentException(Paginator::NO_FIT);
        }

        return $space['minimum'];
    }

    private function resolve(string $name, Stylesheet $styles, Paper $paper, Closure $sheetKey): array
    {
        $key = $this->axes === 0 ? $styles : $sheetKey($name, $this->axes);
        if (!isset($this->results[$key])) {
            try {
                $values = $this->borderBox ? ['box-sizing' => 'border-box'] : [];
                foreach ($this->lengths as $property => $length) {
                    $values[$property] = $length->isPercentage() ? $length
                        : ($length->isZero() ? 0 : $this->font->pixels($length, $styles->rootFont, viewport: $paper));
                }
                foreach ($this->borders as $property => $width) {
                    $values[$property] = $styles->lineWidth($this->font, $width, $paper);
                }
                $box = new BlockHeight($values, $this->basis?->resolved($name)?->height);
                $outer = $this->parent?->resolve($name, $styles, $paper, $sheetKey) ?? [];
                $this->results[$key] = $this->inside($box, $outer, $values['margin-top'] ?? 0);
            } catch (InvalidArgumentException $error) {
                $this->results[$key] = $error;
            }
        }
        if ($this->results[$key] instanceof InvalidArgumentException) {
            throw $this->results[$key];
        }

        return $this->results[$key];
    }

    private function inside(BlockHeight $box, array $outer, int $margin): array
    {
        $remaining = $outer['remaining'] ?? null;
        $error = $outer['error'] ?? null;
        if ($remaining !== null) {
            $remaining -= $box->topInset + $box->bottomInset;
            if ($box->minimumHeight > $remaining) {
                throw new InvalidArgumentException($error);
            }
        }
        // An auto-height block can still have a maximum height when percentage heights are unresolved.
        $limit = $box->height ?? $box->maximumHeight;
        if ($limit !== null && ($remaining === null || $limit <= $remaining)) {
            $remaining = $limit;
            $error = $box->height === null ? HeightLimits::MAXIMUM : HeightLimits::FIXED;
        }
        $margin = max($margin, $outer['pending'] ?? 0);
        $start = ($outer['top'] ?? 0) + $margin;
        $separate = $this->flowRoot || $box->topInset > 0;
        $minimum = $box->topInset + $box->minimumHeight + $box->bottomInset;

        return [
            'top' => $separate ? $start + $box->topInset : ($outer['top'] ?? 0),
            'pending' => $separate ? 0 : $margin,
            'required' => max($outer['required'] ?? 0, $start + $box->reservedHeight),
            'bottom' => $start + $minimum,
            'minimum' => $minimum,
            'remaining' => $remaining,
            'error' => $error,
        ];
    }
}
