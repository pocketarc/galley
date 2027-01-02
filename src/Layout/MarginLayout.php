<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\Color;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Html\TextRun;
use PocketArc\Galley\Paper;

final class MarginLayout
{
    public const string WIDTH_ERROR = 'The text in the page margin must fit on one line. The page margin box must fit within the available width.';
    public const string LABEL_LENGTH_ERROR = 'The text in the page margin must fit on one line. The complete label exceeds the %d-character limit.';
    private const string HEIGHT_ERROR = 'The page margin box, including its padding, borders and margins, must fit within the height available.'
        .' Any label must fit within the height of the box\'s content area.';

    private const int MEASUREMENT_LIMIT = 128;

    private array $breakers = [];

    public function __construct(
        private readonly ?string $language,
        private readonly ?RunningStrings $strings = null,
    ) {}

    public function lines(Paper $paper, array $boxes, array $counters): Generator
    {
        foreach ($this->items($paper, $boxes, $counters) as $item) {
            if ($item instanceof TextLine) {
                yield $item;
            }
        }
    }

    public function items(Paper $paper, array $boxes, array $counters): Generator
    {
        foreach ($this->layers($paper, $boxes, $counters) as [, $items]) {
            foreach ($items as $item) {
                yield $item;
            }
        }
    }

    private function breaker(array $box): LineBreaker
    {
        $key = implode(':', [$box['font']->value, $box['font-size'], $box['line-height'], $box['word-spacing'], $box['letter-spacing']]);

        return $this->breakers[$key] ??= new LineBreaker($box['font'], $box['font-size'], $box['line-height'],
            $box['word-spacing'], $box['letter-spacing']);
    }

    private static function characterLimit(array $box, LineBreaker $breaker, int $width): int
    {
        return $box['content']->stringNames === [] ? PHP_INT_MAX : $breaker->maxMarginCharacters($width);
    }

    public function openingLabel(array $box, ?iterable $title = null): DeferredLabel
    {
        $breaker = $this->breaker($box);

        return new DeferredLabel($breaker, $box['text-transform'], $this->language, Paper::MAX_DIMENSION_PX,
            $title ?? $box['content']->fragments([], null, true), self::characterLimit($box, $breaker, Paper::MAX_DIMENSION_PX),
            standalone: $title === null);
    }

    public function checkOpening(
        Paper $paper, array $boxes, int $completedPages, array $labels, array $counters, bool $complete,
    ): void {
        $error = null;
        foreach (self::emptySources($paper, $boxes, $labels, $counters) as $empty) {
            try {
                $this->checkLabels($paper, $boxes, $completedPages, $labels, $counters, $complete, $empty);

                return;
            } catch (InvalidArgumentException $exception) {
                $error ??= $exception;
            }
        }

        throw $error ?? new InvalidArgumentException(self::HEIGHT_ERROR);
    }

    private function checkLabels(
        Paper $paper, array $boxes, int $completedPages, array $labels, array $counters, bool $complete, array $empty,
    ): void {
        $limits = $variable = $measurements = $measure = $previous = [];
        foreach ($labels as $name => $label) {
            $labels[$name] = $label = $label->withoutSources($empty);
            if ($label->minimumAdvance > $paper->widthPx * 1000) {
                throw new InvalidArgumentException(self::WIDTH_ERROR);
            }
            $limits[$name] = self::characterLimit($boxes[$name], $this->breaker($boxes[$name]), $paper->widthPx);
            if ($label->dependsOnPageCount()) {
                $measure[$name] = $label->bindCounters($counters);
                $variable[$name] = $label;
            } else {
                $measurements[$name] = self::checkedMeasurement($label->measure(1, $counters), $limits[$name], $paper->widthPx);
            }
        }
        $groups = self::titleGroups($labels);
        // All margin boxes on a sheet must fit at the same page count.
        $checked = [];
        $error = null;
        $counts = $complete ? [$completedPages] : DeferredLabel::counts($variable, $completedPages);
        foreach ($counts as $count) {
            try {
                foreach ($measure as $name => $measureCount) {
                    $measurements[$name] = self::checkedMeasurement($measureCount($count), $limits[$name], $paper->widthPx);
                }
                // Page counts with identical label measurements produce identical box positions.
                $key = hash('sha256', serialize(array_intersect_key($measurements, $variable)), true);
                if (isset($checked[$key])) {
                    continue;
                }
                if (count($checked) === self::MEASUREMENT_LIMIT) {
                    unset($checked[array_key_first($checked)]);
                }
                $checked[$key] = true;
                $occupied = [];
                foreach ($measurements as $name => $measurement) {
                    if (!$measurement[3]) {
                        continue;
                    }
                    // An empty title has no indent. Another box can require the same title to contain text.
                    if ($measurement[1] === 0 && self::conditional($name, $boxes[$name])) {
                        $occupied[] = $labels[$name]->sources;
                    }
                    // Changes to a neighboring box leave the title pattern unchanged across page counts.
                    if (($previous[$name] ?? null) === $measurement) {
                        continue;
                    }
                    $case = $measurement[4];
                    $copies = $case['copies'];
                    $joins = $case['joins'] ?? [0];
                    $offsets = array_unique(array_map(static fn (int $n) => $n % $copies, $joins));
                    $pattern = $labels[$name]->titlePattern($case);
                    if ($pattern !== null) {
                        $pattern['spaces'] = $measurement[2];
                    }
                    $boxes[$name]['title-pattern'] = $pattern;
                    $boxes[$name]['advances'] = new MarginAdvances(
                        $boxes[$name], $case['repetitions'] ?? [$copies], $case, $offsets,
                    );
                    $previous[$name] = $measurement;
                }
                foreach ($labels as $name => $label) {
                    unset($boxes[$name]['minimum-advance']);
                    if ($measurements[$name][1] === 0 && array_any($occupied,
                        static fn (array $sources) => $sources !== [] && array_diff_key($sources, $label->sources) === [])) {
                        $box = $boxes[$name];
                        $space = $this->breaker($box)->advanceIfFits(' ', PHP_INT_MAX >> 2);
                        $glyph = $box['advances']->narrowest - $box['letter-spacing'] * 1000;
                        $boxes[$name]['minimum-advance'] = max(0, min($space, $glyph));
                    }
                }
                foreach ($groups as $i => $group) {
                    $this->checkPlacement($paper, array_intersect_key($boxes, $group), $measurements);
                    if (array_intersect_key($group, $variable) === []) {
                        unset($groups[$i]);
                    }
                }

                return;
            } catch (InvalidArgumentException $exception) {
                $error ??= $exception;
            }
        }

        throw $error ?? new InvalidArgumentException(self::WIDTH_ERROR);
    }

    private static function titleGroups(array $labels): array
    {
        if (!array_any($labels, static fn (DeferredLabel $label) => $label->sources !== [])) {
            return [$labels];
        }
        $groups = [];
        foreach ($labels as $name => $label) {
            $edge = str_ends_with($name, '-corner') ? $name : explode('-', $name)[0];
            $edges = [$edge => true];
            $names = [$name => true];
            $sources = $label->sources;
            foreach ($groups as $i => [$others, $sides, $titles]) {
                if (isset($sides[$edge]) || array_intersect_key($sources, $titles) !== []) {
                    $names += $others;
                    $edges += $sides;
                    $sources += $titles;
                    unset($groups[$i]);
                }
            }
            $groups[] = [$names, $edges, $sources];
        }

        return array_column($groups, 0);
    }

    private function checkPlacement(Paper $paper, array $boxes, array $measurements): void
    {
        $place = function (array $titles) use ($paper, $boxes, $measurements): bool {
            foreach ($titles as $name => $_) {
                unset($boxes[$name]['minimum-advance']);
            }
            try {
                iterator_count($this->layout($paper, $boxes, [], $titles + $measurements));
            } catch (InvalidArgumentException) {
                return false;
            }

            return true;
        };
        iterator_count($this->layout($paper, $boxes, [], $measurements, $place));
    }

    private static function conditional(string $name, array $box): bool
    {
        return $box['text-align']->indent !== null || str_starts_with($name, 'left-') || str_starts_with($name, 'right-');
    }

    private static function emptySources(Paper $paper, array $boxes, array $labels, array $counters): Generator
    {
        $empty = DeferredLabel::adjacentSources($labels);
        $optional = [];
        foreach ($labels as $name => $label) {
            if ($label->sources === []) {
                continue;
            }
            [$edge] = explode('-', $name);
            $height = match ($edge) {
                'top' => $paper->marginTopPx,
                'bottom' => $paper->marginBottomPx,
                default => null,
            };
            $box = $boxes[$name];
            if (self::conditional($name, $box) && ($label->dependsOnPageCount() || $label->measure(1, $counters)[1] === 0)) {
                $optional[] = $label->sources;
            }
            if ($height === null) {
                continue;
            }
            $insets = self::verticalInsets($box, $height);
            $y = self::dimension($box, 'height', $height, $insets, null, 0);
            [, $size] = $y->across(0, $height, $edge === 'top', self::HEIGHT_ERROR);
            if ($size < $insets[0] + $insets[2] + $box['line-height']) {
                $empty += $label->sources;
            }
        }
        // Several titles can share a box.
        yield from self::combinations($optional, $empty);
    }

    private static function combinations(array $optional, array $empty, array $occupied = []): Generator
    {
        if ($optional === []) {
            yield $empty;
            return;
        }
        $sources = array_pop($optional);
        if (array_diff_key($sources, $empty) === []) {
            yield from self::combinations($optional, $empty, $occupied);
            return;
        }
        if (!array_any($occupied, static fn (array $other) => array_diff_key($other, $empty, $sources) === [])) {
            yield from self::combinations($optional, $empty + $sources, $occupied);
        }
        yield from self::combinations($optional, $empty, [...$occupied, $sources]);
    }

    private static function verticalInsets(array $box, int $height): array
    {
        $insets = $box['border-width'];
        foreach ([0, 2] as $i) {
            $insets[$i] += self::pixels($box['padding'][$i], $height);
        }

        return $insets;
    }

    private static function checkedMeasurement(array $measurement, int $limit, int $width): array
    {
        if ($measurement[1] > $limit) {
            throw new InvalidArgumentException(sprintf(self::LABEL_LENGTH_ERROR, $limit));
        }
        if ($measurement[0] > $width * 1000) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }

        return $measurement;
    }

    public function layers(Paper $paper, array $boxes, array $counters): Generator
    {
        yield from $this->layout($paper, $boxes, $counters, null);
    }

    private function layout(
        Paper $paper, array $boxes, array $counters, ?array $measurements, ?Closure $place = null,
    ): Generator {
        $rows = [
            'top' => [0, $paper->marginTopPx],
            'bottom' => [$paper->heightPx - $paper->marginBottomPx, $paper->marginBottomPx],
        ];
        $columns = [
            'left' => [0, $paper->marginLeftPx],
            'right' => [$paper->widthPx - $paper->marginRightPx, $paper->marginRightPx],
        ];
        $rowWidth = $paper->widthInsideMarginsPx;
        $columnHeight = $paper->heightInsideMarginsPx;
        $lines = $advances = $insets = $lineHeights = [];
        $widths = $heights = $horizontal = $vertical = $indents = [];
        foreach ($boxes as $name => $box) {
            $deferred = false;
            if ($measurements !== null) {
                [$advance, $length, , $deferred] = $measurements[$name];
            } else {
                $breaker = $this->breaker($box);
                // A word can span several strings and counter values.
                $content = $box['content'];
                $limit = self::characterLimit($box, $breaker, $paper->widthPx);
                $original = $content->text($counters, $this->strings, $limit)
                    ?? throw new InvalidArgumentException(sprintf(self::LABEL_LENGTH_ERROR, $limit));
                $run = new TextRun($original, $box['text-transform'], $box['color'] ?? Color::BLACK);
                $text = $run->display('', $this->language);
                $length = strlen($text);
                // With negative margins, a label's advance can reach the full sheet width.
                $advance = $breaker->advanceIfFits($text, $paper->widthPx * 1000)
                    ?? throw new InvalidArgumentException(self::WIDTH_ERROR);
                if ($length > 0) {
                    $lines[$name] = new TextLine($text, 0, $breaker->baseline, $box['font-size'],
                        color: $run->color, wordSpacingPx: str_contains($text, ' ') ? $box['word-spacing'] : 0,
                        letterSpacingPx: $length > 1 ? $box['letter-spacing'] : 0, original: $text === $original ? null : $original,
                        font: $box['font'], baselineOffsetPx: $breaker->baseline,
                        decorationChanges: $box['decorations'] === null ? [] : [0 => $box['decorations']]);
                }
            }
            [$edge, $position] = explode('-', $name);
            $column = str_ends_with($name, '-corner') ? $position : $edge;
            $width = $columns[$column][1] ?? $rowWidth;
            $height = $rows[$edge][1] ?? $columnHeight;
            $insets[$name] = self::verticalInsets($box, $height);
            foreach ([1, 3] as $i) {
                $insets[$name][$i] += self::pixels($box['padding'][$i], $width);
            }
            $lineHeight = $length > 0 || isset($box['minimum-advance']) ? $box['line-height'] : ($deferred ? null : 0);
            $y = self::dimension($box, 'height', $height, $insets[$name], $lineHeight === null ? null : $lineHeight * 1000,
                ($lineHeight ?? 0) * 1000, $lineHeight === null ? new MarginWeight(0, $box['line-height'] * 1000) : null);
            if (isset($rows[$edge])) {
                $vertical[$name] = $y->across($rows[$edge][0], $height, $edge === 'top', self::HEIGHT_ERROR);
            } else {
                $heights[$name] = $y;
            }
            $advances[$name] = max($box['minimum-advance'] ?? 0, $advance);
            // Percentage indents count as zero during intrinsic sizing because the final box width is still unknown.
            $indent = $box['text-align']->indent;
            $measured = !$lineHeight ? 0 : max(0, $advances[$name] + ($indent?->labelOffset() ?? 0) * 1000);
            $lineHeights[$name] = $lineHeight;
            $minimum = $measurements !== null && $indent !== null
                ? $indent->minimumLabelWidth($measured) ?? throw new InvalidArgumentException(self::WIDTH_ERROR)
                : $measured;
            // The known text sets a minimum label width before adding fixed indents and margins, which can be negative.
            $x = self::dimension($box, 'width', $width, $insets[$name], $deferred ? null : $measured, $minimum,
                $deferred ? MarginWeight::label($box, $advance, $length, $paper->widthPx) : null);
            $widths[$name] = $x;
            // The space across the margin is fixed even when the final label determines how boxes share the page edge.
            if (isset($columns[$column])) {
                $horizontal[$name] = $x->across($columns[$column][0], $width, $column === 'left', self::WIDTH_ERROR);
            }
            if ($measurements !== null && $lineHeight && $indent !== null) {
                $shift = $box['text-align']->labelShift($length, $measurements[$name][2], 1);
                $indents[$name] = [$indent, $insets[$name][3], $advances[$name], $shift];
            }
        }

        $horizontal = MarginDimension::rows($widths, $horizontal, $paper->marginLeftPx, $rowWidth, $paper->widthPx, $indents, $place);
        foreach (['left', 'right'] as $edge) {
            $vertical += MarginDimension::along($heights, [$edge.'-top', $edge.'-middle', $edge.'-bottom'],
                $paper->marginTopPx, $columnHeight, self::HEIGHT_ERROR, $paper->heightPx);
        }

        if ($measurements === null) {
            uasort($boxes, static fn (array $a, array $b) => $a['z-index'] <=> $b['z-index']);
        }
        foreach ($boxes as $name => $box) {
            $items = [];
            $label = self::placeLabel($paper, $box, $insets[$name], $horizontal[$name] ?? null, $vertical[$name] ?? null,
                $lines[$name] ?? null, $advances[$name], $lineHeights[$name], $measurements[$name] ?? null);
            if ($measurements !== null) {
                continue;
            }
            [$left, $width] = $horizontal[$name];
            [$top, $height] = $vertical[$name];
            if (isset($box['background-color'])) {
                [$clipTop, $clipRight, $clipBottom, $clipLeft] = match ($box['background-clip']) {
                    'content-box' => $insets[$name],
                    'padding-box' => $box['border-width'],
                    default => [0, 0, 0, 0],
                };
                if ($width > $clipLeft + $clipRight && $height > $clipTop + $clipBottom) {
                    $items[] = new Rectangle($box['background-color'], $left + $clipLeft, $top + $clipTop,
                        $width - $clipLeft - $clipRight, $height - $clipTop - $clipBottom);
                }
            }
            if ($width > 0 && $height > 0 && array_sum($box['border-width']) > 0) {
                foreach (BorderSide::shapes($box['border-color'], $box['border-width'], $left, $top,
                    $width, $height, $box['border-style']) as $shape) {
                    $items[] = $shape;
                }
            }
            if ($label !== null) {
                $items[] = $label;
            }
            if (isset($box['outline'])) {
                $items[] = new Outline($left, $top, $width, $height, ...$box['outline']);
            }
            yield [$box['z-index'], $items];
        }
    }

    private static function placeLabel(
        Paper $paper, array $box, array $insets, ?array $horizontal, ?array $vertical,
        ?TextLine $line, int $advance, ?int $lineHeight, ?array $measurement,
    ): ?TextLine {
        MarginDimension::checkSheet($horizontal, $paper->widthPx);
        MarginDimension::checkSheet($vertical, $paper->heightPx);
        [$insetTop, $insetRight, $insetBottom, $insetLeft] = $insets;
        $spare = !isset($vertical[1]) ? null : $vertical[1] - $insetTop - $insetBottom - ($lineHeight ?? 0);
        if ($spare !== null && $spare < 0) {
            throw new InvalidArgumentException(self::HEIGHT_ERROR);
        }
        if ($horizontal === null || !$lineHeight) {
            return null;
        }
        [$left, , $numerator, $scale] = $horizontal;
        $content = $numerator - ($insetLeft + $insetRight) * $scale;
        $indent = $box['text-align']->indent?->labelOffset($content, $scale) ?? 0;
        $remaining = $content * 1000 - ($advance + $indent * 1000) * $scale;
        if ($remaining < 0) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }
        $space = $remaining / ($scale * 1000);
        // Margin labels occupy one line, so text-align-last always applies.
        if ($line === null) {
            $shift = $box['text-align']->labelShift($measurement[1], $measurement[2], $space);
        } else {
            [$shift, $word, $letter] = $box['text-align']->offsets($line->text, $space, wraps: false);
        }
        $x = $left + $insetLeft + $indent + $shift;
        if (round($x, 9) < 0) {
            throw new InvalidArgumentException(self::WIDTH_ERROR);
        }
        if ($vertical === null || $line === null) {
            return null;
        }
        $y = $vertical[0] + $insetTop + $line->baselinePx + match ($box['vertical-align']) {
            'top' => 0,
            'middle' => $spare / 2,
            'bottom' => $spare,
            default => throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.'),
        };

        return $line->at($x, $y, $word, $letter);
    }

    private static function dimension(
        array $box, string $axis, int $basis, array $insets, ?int $measured, int $minimum,
        ?MarginWeight $weight = null,
    ): MarginDimension {
        [$start, $end] = $axis === 'width' ? [3, 1] : [0, 2];
        $edges = $insets[$start] + $insets[$end];
        $subtract = $box['box-sizing'] === 'border-box' ? $edges : 0;
        $sizes = [];
        foreach ([$axis, 'min-'.$axis, 'max-'.$axis] as $property) {
            $length = self::pixels($box[$property], $basis);
            // Padding and borders can force the border box past its specified size because the content box can't shrink below zero.
            $sizes[] = $length === null ? null : max(0, $length - $subtract);
        }

        $intrinsic = $measured === null && $axis === 'width' && isset($box['measurement-key'])
            ? [$box['measurement-key'], $box['text-align']->indent?->labelOffset() ?? 0] : null;

        return new MarginDimension($sizes[0], $measured, $edges,
            self::pixels($box['margin'][$start], $basis), self::pixels($box['margin'][$end], $basis),
            $sizes[1], $sizes[2], $minimum, $intrinsic, $weight);
    }

    private static function pixels(Length|int|null $length, int $basis): ?int
    {
        if (!$length instanceof Length) {
            return $length;
        }

        // Percentages along a page edge use the full distance between the corners, even when several labels share that edge.
        return $basis === 0 ? 0 : $length->resolve(percentOf: $basis);
    }
}
