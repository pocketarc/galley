<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\DeferredLabel;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\MarginWeight;
use PocketArc\Galley\Paper;

final class OpeningTitlePlacementTest extends OpeningMarginTestCase
{
    #[TestWith([128, '', 10, 1, true])]
    #[TestWith([16, '" "', 10, 1, true])]
    #[TestWith([16, '" "', 10, 4, false])]
    #[TestWith([29, '"i"', 1, 1, true])]
    #[TestWith([30, '"i"', 1, 1, false])]
    public function testLongSequencesOfTitlesShareTheAvailableWidth(
        int $count, string $separator, int $size, int $copies, bool $fits,
    ): void {
        $titles = '';
        for ($i = 0; $i < $count; ++$i) {
            $titles .= 'string(t'.$i.') '.$separator.' ';
        }
        $right = '-right {content:'.$titles.'string(b) "X"';
        $end = ';font:'.$size.'px Courier;text-indent:5%}';
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}@top'.$right.$end
            .'@bottom-left {content:"XXXXX";font:15px Courier;text-indent:2%}@bottom'.$right.str_repeat(' string(b)', $copies).$end;
        [$layout, $boxes, $labels] = self::pendingTitles($rules);
        $joined = DeferredLabel::adjacentSources($labels);
        if ($separator === '') {
            self::assertCount($count - 1, $joined);
            self::assertSame(['t0 first' => 1, 'b first' => 2], $labels['bottom-right']->withoutSources($joined)->sources);
        } else {
            self::assertSame([], $joined);
        }
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
        if (!$fits) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage(MarginLayout::WIDTH_ERROR);
        }
        $layout->checkOpening(new Paper(110, 180, 0, 40, 0, 40), $boxes, 0, $labels, [], false);
    }

    private static function pendingTitles(string $rules): array
    {
        $boxes = Flow::read('<style>@page {'.$rules.'}</style>A', new Paper())->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $labels = [];
        foreach ($boxes as $name => $box) {
            $label = $layout->openingLabel($box);
            $labels[$name] = $label->references === [] ? $label
                : $label->withTitles(array_fill_keys(array_keys($label->references), $layout->openingLabel($box, [null])));
        }

        return [$layout, $boxes, $labels];
    }

    #[TestWith([10, false])]
    #[TestWith([30, true])]
    public function testReversedTitlesShareTheSameCharactersButCanHaveDifferentSpaces(int $size, bool $fits): void
    {
        $titles = array_map(static fn (int $i) => 'string(t'.$i.')', range(1, 64));
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.implode(' ', $titles).' "X";font:30px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:15px Courier;text-indent:2%}'
            .'@bottom-right {content:'.implode(' ', array_reverse($titles)).' "X";font:'.$size.'px Courier;text-indent:5%}';
        [$layout, $boxes, $labels] = self::pendingTitles($rules);
        self::assertSame([], DeferredLabel::adjacentSources($labels));
        foreach (['top-right', 'bottom-right'] as $name) {
            $label = $labels[$name];
            $pattern = $label->titlePattern($label->measure(1)[4]);
            $kinds = $states = [];
            for ($i = 1; $i <= 32; ++$i) {
                $kinds['t'.$i.' first'] = 'empty';
            }
            for ($i = 1; $i <= 32; ++$i) {
                foreach (['space', 'empty'] as $kind) {
                    $kinds['t'.$i.' first'] = $kind;
                    $pending = [];
                    $spaces = DeferredLabel::additionalSpaces($pattern, $kinds, $pending);
                    $states[serialize([$spaces, $pending])] = true;
                }
            }
            self::assertCount(2, $states);
        }
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
        if (!$fits) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage(MarginLayout::WIDTH_ERROR);
        }
        $layout->checkOpening(new Paper(110, 180, 0, 40, 0, 40), $boxes, 0, $labels, [], false);
    }

    private static function interleavedTitles(
        int $spacing, int $extra, int $bottomSpacing, string $suffix, int $bottomSize = 10, string $bottomSuffix = '"X"',
    ): string {
        $titles = array_map(static fn (int $i) => 'string(t'.$i.')', range(1, 64));
        $interleaved = [];
        for ($i = 0; $i < 64; ++$i) {
            $index = $extra === 0 ? intdiv($i, 2) + ($i % 2) * 32 : bindec(strrev(sprintf('%06b', $i)));
            $interleaved[] = $titles[$index];
        }
        array_push($titles, ...array_fill(0, $extra, $titles[0]));
        $end = static fn (int $space, int $size) =>
            ';font:'.$size.'px Courier;text-indent:5%;word-spacing:'.$space.'px}';

        return '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.implode(' ', $titles).' "'.$suffix.'"'.$end($spacing, 10)
            .'@bottom-left {content:"XXXXX";font:15px Courier;text-indent:2%}'
            .'@bottom-right {content:'.implode(' ', $interleaved).' '.$bottomSuffix.$end($bottomSpacing, $bottomSize);
    }

    #[TestWith([54, null])]
    #[TestWith([18, null])]
    #[TestWith([12, [1, 2]])]
    #[TestWith([0, [1, 4]])]
    #[TestWith([18, [0, 1], 1, false])]
    #[TestWith([18, null, 3])]
    #[TestWith([18, null, 4])]
    #[TestWith([12, [1, 2], 4])]
    #[TestWith([18, null, 8])]
    #[TestWith([24, [0, 0], 0, true, 42])]
    #[TestWith([18, null, 1, false, 12, ' X'])]
    #[TestWith([24, null, 4, false, 6])]
    #[TestWith([-6, null, 6, false, 0, 'X', 15, '" X" string(t1)'])]
    #[TestWith([-6, [PHP_INT_MAX, 0], 6, true, 0, 'X', 15, '"X" string(t1)'])]
    public function testInterleavedTitlesMustAllowTheSameCharacterCount(
        int $spacing, ?array $limits, int $extra = 0, bool $fits = true, ?int $bottomSpacing = null, string $suffix = 'X',
        int $bottomSize = 10, string $bottomSuffix = '"X"',
    ): void {
        $rules = self::interleavedTitles($spacing, $extra, $bottomSpacing ?? $spacing, $suffix, $bottomSize, $bottomSuffix);
        [$layout, $boxes, $labels] = self::pendingTitles($rules);
        $weights = $ranges = [];
        foreach (['top-right' => 36000, 'bottom-right' => 54000] as $name => $required) {
            $box = $boxes[$name];
            [$advance, $length, , , $case] = $labels[$name]->measure(1);
            $box['title-pattern'] = $labels[$name]->titlePattern($case);
            $weights[$name] = MarginWeight::label($box, $advance, $length, 110);
            $ranges[spl_object_id($weights[$name])] = [$required, $required];
        }
        $actual = MarginWeight::unfinishedTitles($weights)->spaceLimits($ranges);
        self::assertSame($limits, $actual === null ? null : array_values($actual));
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
        if ($limits === null || !$fits) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage(MarginLayout::WIDTH_ERROR);
        }
        $layout->checkOpening(new Paper(110, 180, 0, 40, 0, 40), $boxes, 0, $labels, [], false);
    }

    public function testInterchangeableTitlesMustSupplyTheExtraGlyphBeforeZeroWidthSpaces(): void
    {
        $titles = array_map(static fn (int $index) => 'string(t'.$index.')', range(1, 64));
        $interleaved = [];
        foreach (range(0, 63) as $index) {
            $interleaved[] = $titles[bindec(strrev(sprintf('%06b', $index)))];
        }
        $top = implode(' ', $titles);
        $bottom = implode(' ', $interleaved);
        $rules = <<<CSS
            @top-left {content:"XXXXX";font:10px Courier;text-indent:2%}
            @top-right {content:string(a) string(b) $top string(b) string(a) "X";font:10px Courier;text-indent:5%;word-spacing:-6px;text-align-last:justify}
            @bottom-left {content:"XXXXX";font:15px Courier;text-indent:2%}
            @bottom-right {content:string(a) string(b) $bottom "XXXXX";font:10px Courier;text-indent:5%;word-spacing:-6px;text-align-last:justify}
            CSS;
        [$layout, $boxes, $labels] = self::pendingTitles($rules);
        $this->expectNotToPerformAssertions();
        $layout->checkOpening(new Paper(110, 180, 0, 40, 0, 40), $boxes, 0, $labels, [], false);
    }

    #[TestWith(['string(a) " " string(b) "X"', ['a']])]
    #[TestWith(['"X" string(a) " " string(b)', ['b']])]
    #[TestWith(['"X" string(a) " " string(b) " " string(c) "Y"', ['b']])]
    #[TestWith(['"X " string(a) string(b) " Y"', ['a', 'b']])]
    #[TestWith(['string(a) " " string(b)', []])]
    public function testOnlySomePassagesRequireAnExtraSpace(string $content, array $names): void
    {
        [, , $labels] = self::pendingTitles('@top-right {content:'.$content.';font:10px Courier}');
        $label = $labels['top-right'];
        $pattern = $label->titlePattern($label->measure(1)[4]);
        $required = DeferredLabel::sourcesRequiringSpace($pattern);
        self::assertEqualsCanonicalizing(array_map(static fn (string $name) => $name.' first', $names), array_keys($required));
        $empty = array_fill_keys(array_keys($pattern['sources']), 'empty');
        foreach ($empty as $key => $_) {
            $kinds = [$key => 'text'] + $empty;
            self::assertSame(isset($required[$key]) ? 1 : 0, DeferredLabel::additionalSpaces($pattern, $kinds));
        }
    }

    #[TestWith([' ', 0, 0])]
    #[TestWith(["\u{00a0}", 0, 1])]
    #[TestWith(["\u{00a0}X", 1, 1])]
    #[TestWith(["X\u{00a0}", 1, 1])]
    #[TestWith(['X X', 2, 1])]
    #[TestWith(['X X X', 3, 2])]
    #[TestWith(["XXX\u{00a0}\u{00a0}\u{00a0}", 3, 3])]
    #[TestWith([' ', 0, 1, '"A" string(title) "B"'])]
    #[TestWith([' X ', 1, 2, '"A" string(title) "B"'])]
    #[TestWith([" X\u{00a0} ", 1, 3, '"A" string(title) "B"'])]
    public function testPendingTitlesAllowTheSpacesInTheCompletedLabel(
        string $text, int $letters, int $spaces, string $content = 'string(title)',
    ): void {
        $start = '-right {content:'.$content.';font:10px Courier;word-spacing:';
        [$layout, $boxes, $labels] = self::pendingTitles('@top'.$start.'24px}@bottom'.$start.'42px}');
        $weights = $ranges = [];
        foreach ($labels as $name => $label) {
            $box = $boxes[$name];
            [$advance, $length, , , $case] = $label->measure(1);
            $box['title-pattern'] = $label->titlePattern($case);
            $weights[$name] = MarginWeight::label($box, $advance, $length, 240);
            $required = $advance + 6000 * $letters + (6000 + 1000 * $box['word-spacing']) * $spaces;
            $complete = $label->withTitles(['title first' => $layout->openingLabel($box, [$text])]);
            self::assertSame($required, $complete->measure(1)[0]);
            $ranges[spl_object_id($weights[$name])] = [$required, $required];
        }
        $titles = MarginWeight::unfinishedTitles($weights);
        $fits = static function (array $ranges) use ($titles): bool {
            do {
                if ($titles->fits($ranges, [], static fn () => true)) {
                    return true;
                }
            } while ($titles->retryDeferredSplits());

            return false;
        };
        self::assertTrue($fits($ranges));
        $id = spl_object_id($weights['bottom-right']);
        $width = $ranges[$id][0] + 6000;
        $ranges[$id] = [$width, $width];
        self::assertFalse($fits($ranges));
    }

    #[TestWith(["\u{00a0}", 'Cover'])]
    #[TestWith([' ', ''])]
    #[TestWith(["\u{00a0}\u{00a0}", ''])]
    public function testTheCoverNeedsOnePreservedSpaceBeforeTheFinalLetter(string $space, string $page): void
    {
        $rules = self::interleavedTitles(24, 0, 42, 'X');
        $section = '<section style="string-set:t1 &quot;'.$space.'&quot;"><div></div><p>Z</p></section>';
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['right', 14, 1, ''])]
    #[TestWith(['right', 14, 7, ''])]
    #[TestWith(['right', 12, 3, 'Cover'])]
    #[TestWith(['center', 8, 6, ''])]
    #[TestWith(['center', 6, 2, 'Cover'])]
    #[TestWith(['right', 14, 1, '', 'bottom'])]
    #[TestWith(['right', 8, 6, 'Cover', 'bottom'])]
    #[TestWith(['right', 14, 1, '', 'top', '@bottom-left {content:string(other);font:5px Helvetica}'])]
    #[TestWith(['right', 8, 6, 'Cover', 'top', '@bottom-left {content:string(other);font:5px Helvetica}'])]
    public function testAnUnsharedTitleMustStartInsideItsSheet(
        string $align, int $indent, int $length, string $page, string $edge = 'top', string $other = '',
    ): void {
        $rules = '@'.$edge.'-left {content:string(title);font:10px Courier;text-align:'.$align.';text-indent:-'.$indent.'px}'
            .'@'.$edge.'-right {content:"XXXXXXXX";font:10px Courier;text-indent:5%}'.$other;
        $section = str_replace('>A<', '>'.str_repeat('A', $length).'<', self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith([13, 'right', ''])]
    #[TestWith([11, 'right', ''])]
    #[TestWith([10, 'right', 'Cover'])]
    #[TestWith([9, 'center', ''])]
    #[TestWith([8, 'center', 'Cover'])]
    #[TestWith([13, 'right', '', 'bottom', 'top'])]
    #[TestWith([10, 'right', 'Cover', 'bottom', 'top'])]
    public function testTheWholeTitleMustStartOnTheSheet(
        int $length, string $align, string $page, string $first = 'top', string $second = 'bottom',
    ): void {
        $rules = '@'.$first.'-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@'.$first.'-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@'.$second.'-left {content:string(title);font:10px Courier;text-align:'.$align.';text-indent:-6px}'
            .'@'.$second.'-right {content:"'.str_repeat('X', $length).'";font:10px Courier}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['inter-character', false, 0, ''])]
    #[TestWith(['inter-character', false, 5, ''])]
    #[TestWith(['inter-character', false, 6, 'Cover'])]
    #[TestWith(['inter-word', true, 0, ''])]
    #[TestWith(['inter-word', true, 6, 'Cover'])]
    #[TestWith(['auto', true, 0, ''])]
    #[TestWith(['none', true, 0, 'Cover'])]
    #[TestWith(['none', false, 0, 'Cover'])]
    #[TestWith(['inter-word', false, 0, 'Cover', ''])]
    public function testTheCompletedTitleDeterminesJustification(
        string $method, bool $space, int $padding, string $page, ?string $complete = null,
    ): void {
        $font = $space ? '11px Courier;word-spacing:3px' : '10px Courier';
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:'.$font.';text-indent:5%}'
            .'@bottom-left {content:string(title);font:10px Courier;width:42px;text-indent:-6px;'
            .'text-align-last:justify;text-justify:'.$method.';padding-left:'.$padding.'px}';
        $section = str_replace('>A<', $space ? '>AAA<' : '>AAAA<', self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $page, section: self::SHORT_TITLE);
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $complete ?? $page, complete: true, section: $section);
    }

    #[TestWith(['X', 'XX', 'i ', ''])]
    #[TestWith(['XX', 'XX', 'i ', 'Cover'])]
    #[TestWith(['XX', 'XX', 'iX', ''])]
    #[TestWith(['X', 'XX', 'iX', 'Cover'])]
    #[TestWith(['X', 'XX', 'iXX', ''])]
    #[TestWith(['X', 'XX', 'iX ', 'Cover', 5])]
    #[TestWith(['XX', 'XX', 'iX ', '', 5])]
    #[TestWith(['X', 'XX', 'i ', '', 5, '" "'])]
    #[TestWith(['X', 'X', 'i ', 'Cover', 5, '" "'])]
    #[TestWith(['XX', 'XX', 'i', '', 10, '', 'counter(page, symbols(cyclic "X"))'])]
    #[TestWith(['X', 'XX', 'i', 'Cover', 10, '', 'counter(page, symbols(cyclic "X"))'])]
    #[TestWith(['X', 'XX', 'i', '', 10, '', 'string(absent)'])]
    #[TestWith(['X', 'X', 'i', 'Cover', 10, '', 'string(absent)'])]
    #[TestWith(['XX', 'XX', 'i', '', 10, '', 'counter(pages, symbols(cyclic "X" "XX"))'])]
    #[TestWith(['X', 'XX', 'i', 'Cover', 10, '', 'counter(pages, symbols(cyclic "XX" "X"))'])]
    #[TestWith(['X', 'XX', 'i', '', 10, '', '', 5])]
    #[TestWith(['X', 'X', 'i', 'Cover', 10, '', '', 5])]
    public function testOnlyTheVariablePartOfACapitalizedSuffixMustMatch(
        string $top, string $bottom, string $suffix, string $page, int $size = 10, string $prefix = '', string $counter = '',
        int $spacing = 0,
    ): void {
        $titles = 'string(title, first) "i " string(title, last)';
        $rules = '@top-left {content:"I Ii I Ii'.$top.'";font:10px Helvetica;text-indent:2%;word-spacing:'.$spacing.'px}'
            .'@top-right {content:'.$titles.' "i";font:12px Helvetica;text-transform:capitalize;text-indent:5%;'
            .'word-spacing:'.intdiv(6 * $spacing, 5).'px}'
            .'@bottom-left {content:"I Ii I Ii'.$bottom.'";font:'.$size.'px Helvetica;text-indent:2%}'
            .'@bottom-right {content:'.$prefix.' '.$titles.' "'.$suffix.'" '.$counter.';font:'.intdiv(6 * $size, 5)
            .'px Helvetica;text-transform:capitalize;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', 'XX', ''])]
    #[TestWith(['XX', 'X', ''])]
    #[TestWith(['X', 'X', 'Cover'])]
    #[TestWith(['XX', 'XX', 'Cover'])]
    #[TestWith(['X', 'XX', '', 'counter(page, symbols(cyclic ""))'])]
    #[TestWith(['X', 'X', 'Cover', 'counter(page, symbols(cyclic ""))'])]
    #[TestWith(['X', 'XX', '', 'counter(page, symbols(cyclic ""))', ''])]
    #[TestWith(['X', 'XX', '', 'counter(page, symbols(cyclic "" "Q"))', 'counter(page, symbols(cyclic "" "X"))'])]
    #[TestWith(['X', 'XX', 'Cover', 'counter(page, symbols(cyclic ""))', 'counter(page, symbols(cyclic "X"))'])]
    #[TestWith(['X', 'XX', '', 'counter(pages, symbols(cyclic "" "X"))'])]
    #[TestWith(['X', 'X', 'Cover', 'counter(pages, symbols(cyclic "" "X"))'])]
    public function testBothCapitalizedSuffixesScaleWithTheTitle(
        string $top, string $bottom, string $page, string $above = '', ?string $below = null,
    ): void {
        $right = static fn (string $counter) => '-right {content:string(title, first) "i " string(title, last) "i" '
            .$counter.';text-transform:capitalize;text-indent:5%;font:';
        $rules = '@top-left {content:"I Ii I Ii'.$top.'";font:10px Helvetica;text-indent:2%}@top'.$right($above).'12px Helvetica}'
            .'@bottom-left {content:"I Ii I Ii'.$bottom.'";font:5px Helvetica;text-indent:2%}@bottom'.$right($below ?? $above).'6px Helvetica}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }
}
