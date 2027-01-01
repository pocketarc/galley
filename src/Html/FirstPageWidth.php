<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Closure;
use InvalidArgumentException;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextAlignment;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Layout\BlockWidth;
use PocketArc\Galley\Layout\LineBreaker;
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
        private bool $borderBox, private array $text, private bool $hasBox,
    ) {
        $axes = $parent->axes ?? Length::VIEWPORT_WIDTH;
        foreach ($lengths + $borders + $text as $value) {
            if ($value instanceof TextIndent) {
                $value = $value->length;
            }
            if ($value instanceof Length || $value instanceof LengthSum) {
                $axes |= $value->viewportAxes();
            }
        }
        $this->axes = $axes;
        $this->results = new WeakMap();
    }

    public static function forBlock(
        ?self $parent, array $style, ComputedFont $font, ComputedFont $root, bool $hasBox = true,
    ): ?self {
        $lengths = [];
        foreach (self::LENGTHS as $property) {
            if (isset($style[$property][1])) {
                $lengths[$property] = $style[$property][1];
            }
        }
        $borders = [];
        foreach (['left', 'right'] as $side) {
            if (Stylesheet::reservesBorderWidth($style['border-'.$side.'-style'][1] ?? null)) {
                $width = $style['border-'.$side.'-width'][1] ?? null;
                $borders[$side] = $width instanceof LengthSum && $width->usesViewport()
                    ? $width->forBorderSelection($font, $root) : $width;
            }
        }
        $text = [];
        foreach (['text-indent', 'letter-spacing', 'word-spacing'] as $property) {
            if (isset($style[$property][1])) {
                $text[$property] = $style[$property][1];
            }
        }
        $sameMetrics = $parent?->hasBox && $font->face === $parent->font->face && $font->sizePx === $parent->font->sizePx;
        if ($lengths === [] && $borders === [] && $text === [] && (!$hasBox || $sameMetrics)) {
            return $parent;
        }

        return new self($parent, $font, $lengths, $borders, ($style['box-sizing'][1] ?? null) === 'border-box', $text, $hasBox);
    }

    public function siblingKeys(): iterable
    {
        yield $this->font->face->name.':'.$this->font->sizePx.':'.$this->font->lineHeightPx.':'.($this->borderBox ? 'b' : 'c');
        foreach ($this->lengths + $this->borders + $this->text as $name => $value) {
            yield $name;
            if ($value instanceof TextIndent) {
                $value = $value->length;
            }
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

    public function resolve(string $name, Stylesheet $styles, Closure $sheetKey, LineBreaker $rootBreaker): array
    {
        $key = $sheetKey($name, $this->axes);
        if (!isset($this->results[$key])) {
            try {
                $paper = $styles->paperFor($name, 0);
                // The containing block's content width can differ from the sheet's printable width.
                [$basis, $alignment] = $this->parent?->resolve($name, $styles, $sheetKey, $rootBreaker)
                    ?? [$paper->printableWidthPx, new TextAlignment($styles->rootFont)];
                $this->results[$key] = $this->measure($basis, $alignment, $styles, $paper, $rootBreaker);
            } catch (InvalidArgumentException $error) {
                $this->results[$key] = $error;
            }
        }
        if ($this->results[$key] instanceof InvalidArgumentException) {
            throw $this->results[$key];
        }

        return $this->results[$key];
    }

    private function measure(
        int $basis, TextAlignment $parent, Stylesheet $styles, Paper $paper, LineBreaker $rootBreaker,
    ): array {
        $values = $this->lengths;
        foreach ($values as $property => $length) {
            if ($length instanceof Length && !$length->isPercentage()) {
                $values[$property] = $length->isZero() ? 0 : $this->font->pixels($length, $styles->rootFont, viewport: $paper);
            }
        }
        $text = ['font' => $this->font];
        foreach ($this->text as $property => $value) {
            $text[$property] = $value->computed($this->font, $styles->rootFont, $paper);
        }
        $alignment = $parent->forChild($text);
        $breaker = $rootBreaker->withAlignment($alignment);
        if (!$this->hasBox) {
            return [$basis, $alignment];
        }
        $borders = [];
        foreach ($this->borders as $side => $border) {
            $borders[$side] = $styles->lineWidth($this->font, $border, $paper);
        }
        $indent = $alignment->indent?->length;
        $box = new BlockWidth(
            null, $breaker->minimumWidthPx, $values['width'] ?? null, $values['min-width'] ?? null, $values['max-width'] ?? null,
            $values['margin-left'] ?? 0, $values['margin-right'] ?? 0, $values['padding-left'] ?? 0,
            $values['padding-right'] ?? 0, $indent instanceof LengthSum ? $indent : null,
            $borders['left'] ?? 0, $borders['right'] ?? 0, $this->borderBox,
        );
        $error = $box->measure($basis);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return [$box->content, $alignment];
    }
}
