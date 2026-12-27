<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Pdf;

final class LineAlignmentTest extends PaginationTestCase
{
    private const string PAGE = '@page {margin:0}';
    private const string TOP = 'body {font:32px/40px Courier} span {font:16px/20px Courier;vertical-align:top}';

    public function testWrappedSpansMatchExplicitShifts(): void
    {
        $base = __DIR__.'/../proof/fixtures/line-alignment-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['top', 14, 28])]
    #[TestWith(['center', 4, 8])]
    #[TestWith(['bottom', -6, -12])]
    public function testEachLineUsesItsOwnHeight(string $value, int $first, int $second): void
    {
        $css = self::TOP.'span {baseline-shift:'.$value.'} i {font:48px/60px Courier}';
        $pages = $this->pages('<span>ABCD EFGH</span><i>I</i>', $css, '@page {size:78px 100px;margin:0}');
        self::assertSame([[['ABCD', 0, 28], ['EFGHI', 0, 82]]], $this->lines($pages));
        self::assertSame([$first], $pages[0][0]->riseChanges);
        self::assertSame([0 => $second, 4 => 0], $pages[0][1]->riseChanges);
    }

    #[TestWith(['top', 28, -7])]
    #[TestWith(['center', 33, -2])]
    #[TestWith(['bottom', 38, 3])]
    public function testTheTallestSpanSetsTheLineHeight(string $value, int $baseline, int $rise): void
    {
        $css = 'body {font:32px/40px Courier} span {font:40px/50px Courier;vertical-align:'.$value.'}';
        $pages = $this->pages('A<span>B</span>C<br>D', $css, '@page {size:112px 89px;margin:0}');
        self::assertSame([[['ABC', 0, $baseline]], [['D', 0, 28]]], $this->lines($pages));
        self::assertSame([1 => $rise, 2 => 0], $pages[0][0]->riseChanges);
        self::assertSame(50 - $baseline, $pages[0][0]->belowBaselinePx);
    }

    public function testEqualHeightsGiveTheSameBaselineInEitherOrder(): void
    {
        $css = 'body {font:16px/20px Courier} span,i {font:40px/50px Courier}'
            .'span {vertical-align:top} i {vertical-align:bottom}';
        foreach (['A<span>B</span><i>C</i>D', 'A<i>B</i><span>C</span>D'] as $body) {
            [[$line]] = $this->pages($body, $css, self::PAGE);
            self::assertSame(29, $line->baselinePx);
            self::assertSame(21, $line->belowBaselinePx);
            self::assertSame([1 => -6, 3 => 0], $line->riseChanges);
        }
    }

    public function testAChildCanAlignIndependentlyOfItsParent(): void
    {
        $css = self::TOP.'i {vertical-align:10px} b {vertical-align:bottom}';
        [[$line]] = $this->pages('A<span>B<i><b>C</b></i>D</span>E', $css, self::PAGE);
        self::assertSame([1 => 4, 2 => -6, 3 => 4, 4 => 0], $line->riseChanges);
    }

    public function testMatchingStylesDoNotCombineAdjacentSpans(): void
    {
        $css = self::TOP.'i {vertical-align:10px}';
        [[$line]] = $this->pages('A<span>B</span><span>C<i>D</i>E</span>F', $css, self::PAGE);
        self::assertSame([1 => 14, 2 => 4, 3 => 14, 4 => 4, 5 => 0], $line->riseChanges);
    }

    #[TestWith([''])]
    #[TestWith(['  '])]
    public function testEmptyAndCollapsedSpansStillAffectAlignment(string $content): void
    {
        $css = self::TOP.'i {vertical-align:10px}';
        [[$line]] = $this->pages('<span><i>'.$content.'</i>B</span>C', $css, self::PAGE);
        self::assertSame('BC', $line->text);
        self::assertSame([4, 0], $line->riseChanges);
    }

    public function testAnUnderlineStaysWithTheElementThatStartedIt(): void
    {
        $css = self::TOP.'p {text-decoration:underline navy}'
            .'span {text-decoration:underline green;background:yellow} i {vertical-align:bottom;background:red}';
        [[$line]] = $this->pages('<p>A<span>B<i>C</i>D</span>E</p>', $css, self::PAGE);
        $paint = $line->decorations();
        self::assertEquals([
            new Rectangle('000080', 0, 31.2, 67.2, 1.6),
            new Rectangle('008000', 19.2, 15.6, 28.8, 0.8),
        ], $paint['underline']);
        self::assertSame([2.0, 22.0], array_column($paint['background'], 'topPx'));
    }

    #[TestWith(['outside'])]
    #[TestWith(['inside'])]
    public function testTheMarkerContributesToTheFirstLineOnly(string $position): void
    {
        $css = 'body {font:16px/20px Courier} span {vertical-align:top} li::marker {font:40px/50px Courier}'
            .'ol {padding-left:100px;list-style:decimal '.$position.'}';
        [[$a, $b]] = $this->pages('<ol><li><span>A<br>B</span></li></ol>', $css, self::PAGE);
        self::assertSame([35, 64], [$a->baselinePx, $b->baselinePx]);
        self::assertSame([21], $a->riseChanges);
        self::assertSame([], $b->riseChanges);
    }

    public function testAVisibleHyphenChangesTheLineHeight(): void
    {
        $css = 'body {font:16px/20px Courier} span {vertical-align:top} i {font:32px/40px Courier;vertical-align:bottom}';
        $body = '<span>AB</span><i>&shy;</i>CCCC';
        $pages = $this->pages($body, $css, '@page {size:42px 120px;margin:0}');
        self::assertSame([[['AB-', 0, 34], ['CCCC', 0, 54]]], $this->lines($pages));
        self::assertSame([0 => 20, 2 => 6], $pages[0][0]->riseChanges);
        self::assertSame([[['ABCCCC', 0, 14]]], $this->lines($this->pages($body, $css, self::PAGE)));
    }

    public function testRewrappingOnAWiderSheetChangesTheAlignment(): void
    {
        $page = '@page {size:96px 120px;margin:0} @page:first {size:40px 40px}';
        $pages = $this->pages('<p><span>ABCD EFGH</span><i>I</i></p>', self::TOP.'i {font:48px/60px Courier}', $page);
        self::assertSame([[['ABCD', 0, 28]], [['EFGHI', 0, 42]]], $this->lines($pages));
        self::assertSame([14], $pages[0][0]->riseChanges);
        self::assertSame([0 => 28, 4 => 0], $pages[1][0]->riseChanges);
    }

    public function testGeneratedTextAlignsWithTheWholeLine(): void
    {
        $css = self::TOP.'p::before {content:"A";font:16px/20px Courier;vertical-align:center}';
        [[$line]] = $this->pages('<p>B</p>', $css, self::PAGE);
        self::assertSame('AB', $line->text);
        self::assertSame([4, 0], $line->riseChanges);
    }

    public function testCenteringPreservesHalfPixels(): void
    {
        $css = 'body {font:32px/41px Courier} span {font:16px/20px Courier;vertical-align:center;background:yellow}';
        $body = 'A<span>B</span>C';
        [[$line]] = $this->pages($body, $css, self::PAGE);
        self::assertSame([1 => 4.5, 2 => 0], $line->riseChanges);
        self::assertSame(12.5, $line->decorations()['background'][0]->topPx);
        self::assertStringContainsString('3.38 Ts ', Pdf::html('<style>'.$css.'</style>'.$body)->output());
    }

    #[TestWith(['vertical-align:middle first top', 14])]
    #[TestWith(['vertical-align:bottom text-top last', -6])]
    #[TestWith(['alignment-baseline:hanging;baseline-shift:center', 4])]
    public function testLineAlignmentOverridesANamedBaseline(string $rule, int $rise): void
    {
        [[$line]] = $this->pages('A<span>B</span>C', self::TOP.'span {'.$rule.'}', self::PAGE);
        self::assertSame([1 => $rise, 2 => 0], $line->riseChanges);
    }

    #[TestWith(['vertical-align:bottom center'])]
    #[TestWith(['vertical-align:super top'])]
    #[TestWith(['vertical-align:top 1px'])]
    #[TestWith(['alignment-baseline:center'])]
    #[TestWith(['baseline-shift:top bottom'])]
    public function testEachShiftAcceptsOnlyOneValue(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<span style="'.$rule.'">X</span>');
    }

    public function testInheritedLineAlignmentStartsANewGroup(): void
    {
        $css = self::TOP.'i {vertical-align:10px} b {baseline-shift:inherit}';
        [[$line]] = $this->pages('A<span>B<i>C</i>D<b>E</b>F</span>G', $css, self::PAGE);
        self::assertSame([1 => 4, 2 => 14, 3 => 4, 4 => 14, 5 => 4, 6 => 0], $line->riseChanges);
    }

    public function testLeadersKeepTheirAlignmentAfterExpansion(): void
    {
        $css = self::TOP.'p::after {content:leader(dotted) "12";font:16px/20px Courier;vertical-align:bottom}';
        [[$line]] = $this->pages('<p><span>A</span></p>', $css, '@page {size:96px 120px;margin:0}');
        self::assertSame('A.......12', $line->text);
        self::assertSame([14, -6], $line->riseChanges);
    }
}
