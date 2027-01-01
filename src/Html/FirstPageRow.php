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
    private const int MARGIN_CACHE_LIMIT = 8;

    private WeakMap $results;
    public bool $hasBottom;

    private function __construct(
        private ?self $parent,
        private ?HeightResolver $basis,
        private ComputedFont $font,
        private array $lengths,
        public array $borders,
        private bool $borderBox,
        private bool $flowRoot,
        private bool $continues,
        private int $axes,
    ) {
        $this->results = new WeakMap();
        $this->hasBottom = isset($lengths['padding-bottom']) || array_key_exists('border-bottom-width', $borders)
            || (!$continues && $parent?->hasBottom);
    }

    public static function forBlock(
        ?HeightResolver $parent, array $style, ComputedFont $font, ComputedFont $root, bool $continues, bool $rootBox,
    ): ?self {
        $outer = $parent?->row;
        $axes = $outer->axes ?? 0;
        $basis = null;
        $lengths = [];
        foreach (['height', 'min-height', 'max-height', 'padding-top', 'padding-bottom', 'margin-top', 'margin-bottom'] as $property) {
            $length = $style[$property][1] ?? null;
            if ($length === null) {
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
        if (!$continues && !$flowRoot && $lengths === [] && $borders === []) {
            return $outer;
        }

        return new self($outer, $basis, $font, $lengths, $borders,
            ($style['box-sizing'][1] ?? null) === 'border-box', $flowRoot, $continues, $axes);
    }

    public function siblingKeys(ComputedFont $root): iterable
    {
        yield $this->borderBox ? 'border-box' : 'content-box';
        yield $this->continues ? 'more' : 'last';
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

    public function check(string $name, Stylesheet $styles, Paper $paper, Closure $sheetKey): void
    {
        $space = $this->resolve($name, $styles, $paper, $sheetKey, 0, 0, false);
        if ($space['required'] > $paper->printableHeightPx) {
            throw new InvalidArgumentException(Paginator::NO_FIT);
        }
    }

    private function resolve(
        string $name, Stylesheet $styles, Paper $paper, Closure $sheetKey, int $before, int $after, bool $more,
    ): array {
        $key = $this->axes === 0 ? $styles : $sheetKey($name, $this->axes);
        $this->results[$key] ??= [];
        $cache = &$this->results[$key];
        $margins = $before.':'.$after.':'.($more ? 'more' : 'last');
        if (!isset($cache[$margins])) {
            if (count($cache) >= self::MARGIN_CACHE_LIMIT) {
                unset($cache[array_key_first($cache)]);
            }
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
                $top = $values['margin-top'] ?? 0;
                $bottom = $values['margin-bottom'] ?? 0;
                if (!$this->flowRoot && $box->topInset === 0) {
                    $top = max($top, $before);
                    $before = 0;
                }
                if (!$this->flowRoot && $box->bottomInset === 0 && $box->height === null) {
                    $bottom = max($bottom, $after);
                    $after = 0;
                }
                $outer = $this->parent?->resolve($name, $styles, $paper, $sheetKey, $top, $bottom, $more || $this->continues)
                    ?? ['used' => $top, 'required' => 0];
                $cache[$margins] = self::inside($box, $outer, $before, $after, $more);
            } catch (InvalidArgumentException $error) {
                $cache[$margins] = $error;
            }
        }
        if ($cache[$margins] instanceof InvalidArgumentException) {
            throw $cache[$margins];
        }

        return $cache[$margins];
    }

    private static function inside(BlockHeight $box, array $outer, int $before, int $after, bool $more): array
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
        $start = $outer['used'];
        $insets = $box->topInset + ($more ? 0 : $box->bottomInset);
        $required = max($outer['required'], $start + $box->reservedHeight);
        if (!$more) {
            $required = max($required, $start + $insets + $box->minimumHeight);
        }

        return [
            'used' => $start + $insets + $before + ($more ? 0 : $after),
            'required' => $required,
            'remaining' => $remaining === null ? null : $remaining - $before - $after,
            'error' => $error,
        ];
    }
}
