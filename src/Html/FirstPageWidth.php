<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use InvalidArgumentException;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Layout\BlockWidth;
use PocketArc\Galley\Paper;
use WeakMap;

final readonly class FirstPageWidth
{
    private const array LENGTHS = [
        'width', 'min-width', 'max-width', 'margin-left', 'margin-right', 'padding-left', 'padding-right',
    ];

    private WeakMap $results;
    private int $axes;

    private function __construct(
        private ?self $parent, private ComputedFont $font, private array $lengths, private array $borders,
        private bool $borderBox, private ?TextIndent $indent, private int $characterWidth,
    ) {
        $axes = $parent->axes ?? Length::VIEWPORT_WIDTH;
        foreach ([...$lengths, ...$borders, $indent?->length] as $value) {
            if ($value instanceof Length || $value instanceof LengthSum) {
                $axes |= $value->viewportAxes();
            }
        }
        $this->axes = $axes;
        $this->results = new WeakMap();
    }

    public static function forBlock(?self $parent, array $style, ComputedFont $font, bool $hasBox = true): ?self
    {
        $lengths = [];
        foreach (self::LENGTHS as $property) {
            if (isset($style[$property][1])) {
                $lengths[$property] = $style[$property][1];
            }
        }
        $borders = [];
        foreach (['left', 'right'] as $side) {
            if (Stylesheet::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                $borders[$side] = $style['border-'.$side.'-width'][1] ?? null;
            }
        }
        $indent = $style['text-indent'][1] ?? null;
        $characterWidth = $hasBox ? intdiv($font->sizePx * GlyphWidths::minimum($font->face) + 999, 1000) : 0;
        if ($lengths === [] && $borders === [] && $indent === null && $characterWidth === ($parent->characterWidth ?? 0)) {
            return $parent;
        }

        return new self($parent, $font, $lengths, $borders, ($style['box-sizing'][1] ?? null) === 'border-box',
            $indent, $characterWidth);
    }

    public function siblingKeys(): iterable
    {
        yield $this->font->face->name.':'.$this->font->sizePx.':'.$this->font->lineHeightPx.':'.($this->borderBox ? 'b' : 'c');
        foreach ($this->lengths + $this->borders + ['indent' => $this->indent?->length] as $name => $value) {
            yield $name;
            if ($value instanceof LengthSum) {
                yield 'sum:'.$value->fixedPx;
                foreach ($value->terms as [$sign, $term]) {
                    yield $sign;
                    yield $term->key();
                }
            } else {
                yield $value instanceof Length ? $value->key() : ($value ?? 'default');
            }
        }
    }

    public function resolve(string $name, Stylesheet $styles, Closure $sheetKey): array
    {
        $key = $sheetKey($name, $this->axes);
        if (!isset($this->results[$key])) {
            try {
                $paper = $styles->paperFor($name, 0);
                // The containing block's content width can differ from the sheet's printable width.
                [$basis, $indent] = $this->parent?->resolve($name, $styles, $sheetKey) ?? [$paper->printableWidthPx, null];
                $this->results[$key] = $this->measure($basis, $indent, $styles, $paper);
            } catch (InvalidArgumentException $error) {
                $this->results[$key] = $error;
            }
        }
        if ($this->results[$key] instanceof InvalidArgumentException) {
            throw $this->results[$key];
        }

        return $this->results[$key];
    }

    private function measure(int $basis, ?TextIndent $indent, Stylesheet $styles, Paper $paper): array
    {
        $values = $this->lengths;
        foreach ($values as $property => $length) {
            if ($length instanceof Length && !$length->isPercentage()) {
                $values[$property] = $length->isZero() ? 0 : $this->font->pixels($length, $styles->rootFont, viewport: $paper);
            }
        }
        $indent = $this->indent?->computed($this->font, $styles->rootFont, $paper) ?? $indent;
        if ($this->characterWidth === 0) {
            return [$basis, $indent];
        }
        $borders = [];
        foreach ($this->borders as $side => $border) {
            $borders[$side] = $styles->lineWidth($this->font, $border, $paper);
        }
        $box = new BlockWidth(
            null, $this->characterWidth, $values['width'] ?? null, $values['min-width'] ?? null, $values['max-width'] ?? null,
            $values['margin-left'] ?? 0, $values['margin-right'] ?? 0, $values['padding-left'] ?? 0,
            $values['padding-right'] ?? 0, $indent?->length instanceof LengthSum ? $indent->length : null,
            $borders['left'] ?? 0, $borders['right'] ?? 0, $this->borderBox,
        );
        $error = $box->measure($basis);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return [$box->content, $indent];
    }
}
