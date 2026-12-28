<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;

final class MarginBoxCssTest extends TestCase
{
    public function testPagesWithoutMarginRulesHaveNoBoxesAndIncrementByOne(): void
    {
        $styles = $this->styles('@page { margin: 12px }');

        foreach (['', 'Report'] as $name) {
            foreach ([0, 1, 2] as $index) {
                self::assertSame(['reset' => [], 'increment' => [['page', 1]], 'set' => [], 'boxes' => []],
                    $styles->marginsFor($name, $index));
            }
        }
    }

    public function testEachPositionHasItsOwnDefaultAlignment(): void
    {
        $styles = $this->styles('@PAGE {'
            .'@TOP-LEFT { CONTENT: "A" } @top-center { content: "B" } @top-right { content: "C" }'
            .'@bottom-left { content: "D" } @bottom-center { content: "E" } @Bottom-Right { content: "F" }'
            .'@Top-Left-Corner { content: "G" } @top-right-corner { content: "H" }'
            .'@bottom-left-corner { content: "I" } @BOTTOM-RIGHT-CORNER { content: "J" }'
            .'@Left-Top { content: "K" } @left-middle { content: "L" } @left-bottom { content: "M" }'
            .'@right-top { content: "N" } @right-middle { content: "O" } @RIGHT-BOTTOM { content: "P" }'
            .'}');

        $this->assertBoxes([
            'top-left' => ['A', 'left', 'middle'],
            'top-center' => ['B', 'center', 'middle'],
            'top-right' => ['C', 'right', 'middle'],
            'bottom-left' => ['D', 'left', 'middle'],
            'bottom-center' => ['E', 'center', 'middle'],
            'bottom-right' => ['F', 'right', 'middle'],
            'top-left-corner' => ['G', 'right', 'middle'],
            'top-right-corner' => ['H', 'left', 'middle'],
            'bottom-left-corner' => ['I', 'right', 'middle'],
            'bottom-right-corner' => ['J', 'left', 'middle'],
            'left-top' => ['K', 'center', 'top'],
            'left-middle' => ['L', 'center', 'middle'],
            'left-bottom' => ['M', 'center', 'bottom'],
            'right-top' => ['N', 'center', 'top'],
            'right-middle' => ['O', 'center', 'middle'],
            'right-bottom' => ['P', 'center', 'bottom'],
        ], $styles);
        self::assertTrue($styles->needsPageNumbers);
    }

    public function testPageIncrementsRequireCountingEvenWithoutLabels(): void
    {
        $styles = $this->styles('@page { counter-increment: page 3 }');
        self::assertTrue($styles->needsPageNumbers);
        self::assertSame(['reset' => [], 'increment' => [['page', 3]], 'set' => [], 'boxes' => []],
            $styles->marginsFor('', 1));
    }

    public function testInactiveAndSuppressedLabelsDoNotRequireCounting(): void
    {
        $styles = $this->styles('@page { margin: 20px;'
            .'@top-left { content:none } @top-center { text-align:right } }'
            .'@media screen { @page { counter-increment: page 3; @top-right { content:"Screen" } } }');
        self::assertFalse($styles->needsPageNumbers);
    }

    public function testOnlyBoxesWithWinningGeneratedContentAppear(): void
    {
        $styles = $this->styles('@page {'
            .'@top-left { content: "Heading"; text-align: right }'
            .'@top-center { vertical-align: bottom } @top-right {}'
            .'@bottom-left { content: none } @bottom-center { content: normal }'
            .'@bottom-right { content: "Footer"; vertical-align: top }'
            .'}'
            .'@page :first { @top-left { content: NoNe } @bottom-right { content: NORMAL } }'
            .'@page Report { @top-left { content: "Report" } @top-center { content: "Index" } }');

        $this->assertBoxes([
            'top-left' => ['Heading', 'right', 'middle'],
            'bottom-right' => ['Footer', 'right', 'top'],
        ], $styles);
        self::assertSame([], $styles->marginsFor('', 0)['boxes']);
        $this->assertBoxes([
            'top-left' => ['Report', 'right', 'middle'],
            'top-center' => ['Index', 'center', 'bottom'],
        ], $styles, 'Report', 0);
    }

    public function testPageDeclarationsBeforeBetweenAndAfterBoxesKeepTheirSourceOrder(): void
    {
        $styles = $this->styles('@page {'
            .'size: 240px 360px; margin: 8px; margin-left: 11px !important; counter-increment: page 2;'
            .'@top-left { content: "Old"; text-align: right; vertical-align: bottom }'
            .'margin: 12px; counter-increment: page 3;'
            .'@bottom-right { content: "Footer" }'
            .'margin-top: 15px;'
            .'@top-left { content: "New"; vertical-align: top }'
            .'margin-bottom: 17px; counter-increment: page -4'
            .'}');

        self::assertEquals(new Paper(240, 360, 0, 15, 12, 17, 11), $styles->paperFor('', 1));
        self::assertSame([['page', -4]], $styles->marginsFor('', 1)['increment']);
        $this->assertBoxes([
            'top-left' => ['New', 'right', 'top'],
            'bottom-right' => ['Footer', 'right', 'middle'],
        ], $styles);
    }

    public function testPageSizeAndMarginsCanFollowTheLastBox(): void
    {
        $styles = $this->styles('@page Report {'
            .'@top-center { content: "Report" }'
            .'size: 400px 600px; margin: 5%'
            .'}');

        self::assertEquals(new Paper(400, 600, 0, 30, 20, 30, 20), $styles->paperFor('Report', 1));
        $this->assertBoxes(['top-center' => ['Report', 'center', 'middle']], $styles, 'Report');
    }

    public function testPunctuationAndOppositeQuotesInsideStringsStayLiteral(): void
    {
        $styles = $this->styles(<<<'CSS'
            @page {
                @top-left {
                    content: '}; @bottom-right { content: "fake"; } /*keep*/ '
                             "It's: !important; {" ' counter(page) !important';
                    text-align: center
                }
                @top-right { content: "/*" }
                margin-top: 13px
            }
            @page { @bottom-center { content: "none" } }
            CSS);

        self::assertEquals(new Paper(200, 300, 0, 13, 0, 0, 0), $styles->paperFor('', 1));
        $this->assertBoxes([
            'top-left' => [
                '}; @bottom-right { content: "fake"; } /*keep*/ '
                    ."It's: !important; { counter(page) !important",
                'center',
                'middle',
            ],
            'top-right' => ['/*', 'right', 'middle'],
            'bottom-center' => ['none', 'center', 'middle'],
        ], $styles);
    }

    public function testAnImportantMarkerInsideAStringDoesNotAffectTheCascade(): void
    {
        $styles = $this->styles('@page { @top-left { content: "Old !important" } }'
            .'@page { @top-left { content: "New" } }');

        $this->assertBoxes(['top-left' => ['New', 'left', 'middle']], $styles);
    }

    public function testLineBreaksCanTerminateAHexEscapeOrContinueAString(): void
    {
        foreach (["\n", "\r\n", "\r", "\f"] as $break) {
            $styles = $this->styles('@page { @top-left { content: "\50'.$break.'a\\'.$break.'ge " counter(page) } }');
            $this->assertBoxes(['top-left' => ['Page 3', 'left', 'middle']], $styles);
        }
    }

    public function testTheInternalStringDelimiterOnlyHasMeaningOutsideComments(): void
    {
        $styles = $this->styles("/*\x1f*/ @page { margin:10px; @top-left { content:\"P\" } }");
        self::assertEquals(new Paper(200, 300, 10), $styles->paperFor('', 1));
        $this->assertBoxes(['top-left' => ['P', 'left', 'middle']], $styles);

        $this->expectException(InvalidArgumentException::class);
        $this->styles("@page { @top-left { content: \"A\" \x1f0\x1f } }");
    }

    public function testCommentsSeparateTokensWithoutAddingTextOrExposingTheirContents(): void
    {
        $styles = $this->styles(<<<'CSS'
            @PAGE/**/Report/**/:FiRsT {
                COUNTER-INCREMENT/**/: page/**/+2 !/**/IMPORTANT;
                @TOP-CENTER/**/{
                    CONTENT: "  Chap"/* " ; } @bottom-left { */"ter   "
                        CoUnTeR(/**/page/**/) "  /  " counter( pages ) "   " !/**/important;
                    TEXT-ALIGN: RIGHT;
                    VERTICAL-ALIGN: BoTtOm
                }
            }
            @page Report:first {
                counter-increment: page 8;
                @top-center { content: "Later" }
            }
            CSS);

        self::assertSame([['page', 2]], $styles->marginsFor('Report', 0)['increment']);
        $this->assertBoxes([
            'top-center' => ['Chapter 3 / 12', 'right', 'bottom'],
        ], $styles, 'Report', 0);
    }

    public function testContentResolvesCountersOnEveryCallAndCollapsesWhitespaceAfterJoining(): void
    {
        $styles = $this->styles(<<<'CSS'
            @page {
                @bottom-center {
                    content: "   Page" "  " '   ' counter(page) "  of " "   " counter(pages) "   "
                }
                @bottom-right { content: "["counter(page)"]"counter(pages) }
            }
            CSS);

        $boxes = $styles->marginsFor('', 1)['boxes'];
        $content = $boxes['bottom-center']['content'];
        self::assertInstanceOf(MarginContent::class, $content);
        self::assertSame('Page 1 of 9', $content->text(1, 9));
        self::assertSame('Page 0 of 10', $content->text(0, 10));
        self::assertSame('Page -12 of 345', $content->text(-12, 345));
        self::assertSame('Page 1 of 9', $content->text(1, 9));
        self::assertSame('[17]100', $boxes['bottom-right']['content']->text(17, 100));
    }

    public function testLongSequencesOfStringsAndCommentsPreserveTokenBoundaries(): void
    {
        $styles = $this->styles('@page { @top-left { content: '
            .str_repeat('"a;}"/* { " ; */', 1024)
            .'counter(page) } margin: 9px }');

        $this->assertBoxes([
            'top-left' => [str_repeat('a;}', 1024).'3', 'left', 'middle'],
        ], $styles);
        self::assertEquals(new Paper(200, 300, 9), $styles->paperFor('', 1));
    }

    public function testSpecificityAndSourceOrderDecideEachPropertyIndependently(): void
    {
        $styles = $this->styles('@page Report:first:first { counter-increment: page -2;'
            .'@top-left { content: "Older"; text-align: right; vertical-align: bottom } }'
            .'@page Report:first:first { counter-increment: page 0; @top-left { content: "Newer" } }'
            .'@page Report:first { counter-increment: page 3;'
            .'@top-left { content: "Once"; text-align: left; vertical-align: middle } }'
            .'@page Report { counter-increment: page 4;'
            .'@top-left { content: "Named"; text-align: center; vertical-align: top !important } }'
            .'@page :first:first:first { counter-increment: page 5;'
            .'@top-left { content: "First"; text-align: right; vertical-align: bottom !important } }'
            .'@page { counter-increment: page 6;'
            .'@top-left { content: "Default"; text-align: left; vertical-align: middle !important } }');

        $this->assertBoxes(['top-left' => ['Newer', 'right', 'top']], $styles, 'Report', 0);
        $this->assertBoxes(['top-left' => ['Named', 'center', 'top']], $styles, 'Report');
        $this->assertBoxes(['top-left' => ['First', 'right', 'bottom']], $styles, 'report', 0);
        $this->assertBoxes(['top-left' => ['Default', 'left', 'middle']], $styles);
        self::assertSame([['page', 0]], $styles->marginsFor('Report', 0)['increment']);
        self::assertSame([['page', 4]], $styles->marginsFor('Report', 1)['increment']);
        self::assertSame([['page', 5]], $styles->marginsFor('report', 0)['increment']);
        self::assertSame([['page', 6]], $styles->marginsFor('', 1)['increment']);
    }

    public function testImportantDeclarationsBeatLaterDeclarationsAndMoreSpecificRules(): void
    {
        $styles = $this->styles('@page { counter-increment: page 0 !important;'
            .'@bottom-right { content: "Fixed" !IMPORTANT; content: "Later";'
            .'text-align: left !important; text-align: center }'
            .'@top-left { content: none !important }'
            .'counter-increment: page 4 }'
            .'@page Report:first { counter-increment: page 8;'
            .'@bottom-right { content: "Named"; text-align: right; vertical-align: top }'
            .'@top-left { content: "Hidden" } }');

        $this->assertBoxes(['bottom-right' => ['Fixed', 'left', 'middle']], $styles);
        $this->assertBoxes(['bottom-right' => ['Fixed', 'left', 'top']], $styles, 'Report', 0);
        self::assertSame([['page', 0]], $styles->marginsFor('', 1)['increment']);
        self::assertSame([['page', 0]], $styles->marginsFor('Report', 0)['increment']);
    }

    public function testLaterImportantDeclarationsWinAtEqualSpecificity(): void
    {
        $styles = $this->styles('@page { counter-increment: page 7 !important;'
            .'@top-left { content: "Old" !important; text-align: right !important }'
            .'@top-left { content: "New" !important; text-align: center !important }'
            .'counter-increment: none !important }');

        $this->assertBoxes(['top-left' => ['New', 'center', 'middle']], $styles);
        self::assertSame([['page', 1]], $styles->marginsFor('', 1)['increment']);
    }

    public function testSelectorListsUseTheMostSpecificMatchForEachPage(): void
    {
        $styles = $this->styles('@page :first, Report:first, _Notes, -End2 { counter-increment: page 2;'
            .'@bottom-center { content: "List"; vertical-align: top } }'
            .'@page Report { counter-increment: page 3; @bottom-center { content: "Named" } }'
            .'@page :first { counter-increment: page 4; @bottom-center { content: "First" } }'
            .'@page auto, AUTO:first { counter-increment: page 9 !important;'
            .'@bottom-center { content: "Auto" !important } }');

        $this->assertBoxes(['bottom-center' => ['List', 'center', 'top']], $styles, 'Report', 0);
        $this->assertBoxes(['bottom-center' => ['Named', 'center', 'middle']], $styles, 'Report');
        $this->assertBoxes(['bottom-center' => ['First', 'center', 'top']], $styles, '', 0);
        self::assertSame([['page', 2]], $styles->marginsFor('Report', 0)['increment']);
        self::assertSame([['page', 3]], $styles->marginsFor('Report', 1)['increment']);
        self::assertSame([['page', 4]], $styles->marginsFor('', 0)['increment']);

        foreach (['_Notes', '-End2'] as $name) {
            foreach ([0, 1, 2] as $index) {
                $this->assertBoxes(['bottom-center' => ['List', 'center', 'top']], $styles, $name, $index);
                self::assertSame([['page', 2]], $styles->marginsFor($name, $index)['increment']);
            }
        }

        self::assertSame(['reset' => [], 'increment' => [['page', 1]], 'set' => [], 'boxes' => []],
            $styles->marginsFor('auto', 1));
        $this->assertBoxes(['bottom-center' => ['First', 'center', 'top']], $styles, 'AUTO', 0);
        self::assertSame([['page', 4]], $styles->marginsFor('AUTO', 0)['increment']);
    }

    public function testOnlyLeftSheetsUseTheLandscapePaperAndMarginBox(): void
    {
        $styles = $this->styles('@page :left { size: landscape; @top-center { content: "Text" } }');

        $left = $styles->paperFor('', 1);
        $right = $styles->paperFor('', 0);
        self::assertEquals(new Paper(300, 200, 0), $left);
        self::assertEquals(new Paper(200, 300, 0), $right);
        self::assertSame($left, $styles->paperFor('', 3));
        self::assertSame($right, $styles->paperFor('', 2));
        $this->assertBoxes([], $styles, '', 0);
        $this->assertBoxes(['top-center' => ['Text', 'center', 'middle']], $styles, '', 1);
        $this->assertBoxes([], $styles, '', 2);
    }

    public function testSideSelectorsRankAfterPageNamesAndFirstForEachProperty(): void
    {
        $styles = $this->styles(<<<'CSS'
            @page Report:right:first { @top-center { content: "Cover" } counter-set: page 9 }
            @page Report:first { @top-center { content: "First" } counter-set: page 8 }
            @page Report:right:right { @top-center { text-align: right } counter-increment: page 2 }
            @page Report:right { @top-center { text-align: center } counter-increment: page 1 }
            @page Report { @top-center { content: "Report" } }
            @page :first { @top-center { content: "Title" } }
            @page :right:right:right { @top-center { content: "Right"; vertical-align: bottom } }
            @page :left { @top-center { content: "Left" } }
            @page { @top-center { vertical-align: top !important } }
            CSS);

        $this->assertBoxes(['top-center' => ['Cover', 'right', 'top']], $styles, 'Report', 0);
        $this->assertBoxes(['top-center' => ['Report', 'center', 'top']], $styles, 'Report', 1);
        $this->assertBoxes(['top-center' => ['Report', 'right', 'top']], $styles, 'Report', 2);
        $this->assertBoxes(['top-center' => ['Title', 'center', 'top']], $styles, 'report', 0);
        $this->assertBoxes(['top-center' => ['Left', 'center', 'top']], $styles, 'report', 1);
        $this->assertBoxes(['top-center' => ['Right', 'center', 'top']], $styles, 'report', 2);
        self::assertSame([['page', 9]], $styles->marginsFor('Report', 0)['set']);
        self::assertSame([], $styles->marginsFor('Report', 2)['set']);
        self::assertSame([['page', 2]], $styles->marginsFor('Report', 2)['increment']);
        self::assertSame($styles->paperFor('', 1), $styles->paperFor('Report', 0));
    }

    public function testPageListsRespectSideSpecificitySourceOrderAndMedia(): void
    {
        $styles = $this->styles(<<<'CSS'
            @page Report/**/:LeFt, :RIGHT, Report, :first:right { counter-increment: page 2 }
            @page Report { counter-increment: page 3 }
            @page :first { counter-increment: page 4 }
            @media print { @page :right { counter-increment: page 5 } }
            @media (width: 200px) { @page :left { counter-increment: page 6 } }
            @media screen { @page :left, :right { counter-increment: page 7 !important } }
            CSS);

        foreach (['Report' => [3, 2, 3, 2], '' => [2, 6, 5, 6]] as $name => $steps) {
            foreach ($steps as $index => $step) {
                self::assertSame([['page', $step]], $styles->marginsFor($name, $index)['increment']);
            }
        }
    }

    public function testMutuallyExclusivePseudoClassesNeverMatch(): void
    {
        $styles = $this->styles('@page :left:right, :first:left:right, Report:left:first:right, :right:left:right, auto:right {'
            .'counter-set: page 7; @top-left { content: "Hidden" } }');

        self::assertFalse($styles->needsPageNumbers);
        foreach ([0, 1, 2] as $index) {
            self::assertSame(['reset' => [], 'increment' => [['page', 1]], 'set' => [], 'boxes' => []],
                $styles->marginsFor('Report', $index));
        }
    }

    public function testActiveMediaParticipateInSourceOrderAndInactiveMediaHaveNoEffect(): void
    {
        $styles = $this->styles('@page { counter-increment: page 2; @top-left { content: "Base" } }'
            .'@media print { @page { counter-increment: page 3;'
            .'@top-left { content: "Print"; text-align: right } } }'
            .'@media (width: 200px) { @media print { @page { counter-increment: page 4;'
            .'@top-left { content: "Matched"; vertical-align: bottom } } } }'
            .'@page { @top-left { text-align: center } }'
            .'@media (width: 201px) { @page { counter-increment: page 5 !important;'
            .'@top-left { content: "Wrong width" !important } } }'
            .'@media screen { @page Report:first { counter-increment: page 6 !important;'
            .'@top-left { content: none !important } @bottom-right { content: "Screen" } } }');

        $this->assertBoxes(['top-left' => ['Matched', 'center', 'bottom']], $styles);
        $this->assertBoxes(['top-left' => ['Matched', 'center', 'bottom']], $styles, 'Report', 0);
        self::assertSame([['page', 4]], $styles->marginsFor('', 1)['increment']);
        self::assertSame([['page', 4]], $styles->marginsFor('Report', 0)['increment']);
    }

    public function testGeneratedContentAndIncrementsDoNotDistinguishCachedPapers(): void
    {
        $styles = $this->styles('@page { margin: 5px; @top-right { content: "Every" } }'
            .'@page Report:first { @top-right { content: "First" } }'
            .'@page Count:first { counter-increment: page 0 }'
            .'@page Notes { counter-increment: page -1; @bottom-left { content: "Notes" } }'
            .'@page Cover:first { margin-top: 10px; @top-right { content: none } }');

        $paper = $styles->paperFor('', 1);
        foreach (['', 'Report', 'Count', 'Notes', 'Unknown'] as $name) {
            self::assertSame($paper, $styles->paperFor($name, 1));
            self::assertSame($paper, $styles->paperFor($name, 0));
        }

        $this->assertBoxes(['top-right' => ['First', 'right', 'middle']], $styles, 'Report', 0);
        $this->assertBoxes(['top-right' => ['Every', 'right', 'middle']], $styles, 'Report');
        self::assertSame([['page', 0]], $styles->marginsFor('Count', 0)['increment']);
        self::assertSame([['page', 1]], $styles->marginsFor('Count', 1)['increment']);
        self::assertSame([['page', -1]], $styles->marginsFor('Notes', 1)['increment']);
        self::assertSame($paper, $styles->paperFor('Cover', 1));
        self::assertEquals(new Paper(200, 300, 0, 10, 5, 5, 5), $styles->paperFor('Cover', 0));
        self::assertSame([], $styles->marginsFor('Cover', 0)['boxes']);
    }

    public function testGenericFirstContentDoesNotCreateAFirstPagePaper(): void
    {
        $styles = $this->styles('@page { counter-increment: page 3 }'
            .'@page :first { counter-increment: none; @top-center { content: "Title" } }');

        foreach (['', 'Report'] as $name) {
            self::assertSame($styles->paperFor($name, 1), $styles->paperFor($name, 0));
            self::assertSame([['page', 1]], $styles->marginsFor($name, 0)['increment']);
            self::assertSame(['reset' => [], 'increment' => [['page', 3]], 'set' => [], 'boxes' => []],
                $styles->marginsFor($name, 1));
            $this->assertBoxes(['top-center' => ['Title', 'center', 'middle']], $styles, $name, 0);
        }
    }

    public function testNumberingRulesCascadeSeparatelyWithoutChangingThePaper(): void
    {
        $styles = $this->styles('@page { counter-set:page 4; counter-reset:page 2 !important; counter-increment:page -3 }'
            .'@page :first { counter-set:page 9; counter-increment:page 5 }'
            .'@page Report { counter-reset:page 12; counter-set:page }'
            .'@page Report:first { counter-increment:page+7; counter-set:none }'
            .'@media print { @page Report:first { counter-reset:page -4 !important } }');

        self::assertSame(['reset' => [['page', 2]], 'increment' => [['page', 5]], 'set' => [['page', 9]], 'boxes' => []],
            $styles->marginsFor('', 0));
        self::assertSame(['reset' => [['page', 2]], 'increment' => [['page', -3]], 'set' => [['page', 0]], 'boxes' => []],
            $styles->marginsFor('Report', 1));
        self::assertSame(['reset' => [['page', -4]], 'increment' => [['page', 7]], 'set' => [], 'boxes' => []],
            $styles->marginsFor('Report', 0));
        self::assertSame($styles->paperFor('', 1), $styles->paperFor('Report', 0));
    }

    public function testNoneAndDeclarationsTargetingTheTotalReplaceEarlierValues(): void
    {
        $styles = $this->styles('@page { counter-reset:page 8; counter-increment:page 5; counter-set:page 6 }'
            .'@page Front { counter-reset:pages 0; counter-increment:pages -1; counter-set:pages }'
            .'@page Index { counter-reset:NoNe; counter-increment:NONE; counter-set:none }');
        foreach (['Front', 'Index'] as $name) {
            self::assertSame(['reset' => [], 'increment' => [['page', 1]], 'set' => [], 'boxes' => []],
                $styles->marginsFor($name, 0));
        }
    }

    #[DataProvider('numberFormats')]
    public function testCounterStylesApplyToEachPartOfTheLabel(string $style, int $number, string $expected): void
    {
        $styles = $this->styles('@page { @top-center { content: counter(page, '.$style.') "/"'
            .' COUNTER(pages/**/,/**/UPPER-LATIN) } }');
        $box = $styles->marginsFor('', 1)['boxes']['top-center'];
        self::assertSame($expected.'/AA', $box['content']->text($number, 27));
    }

    public static function numberFormats(): iterable
    {
        yield ['decimal', -3, '-3'];
        yield ['decimal-leading-zero', -1, '-1'];
        yield ['decimal-leading-zero', 0, '00'];
        yield ['DeCiMaL-LeAdInG-ZeRo', 9, '09'];
        yield ['decimal-leading-zero', 123, '123'];
        yield ['lower-latin', 26, 'z'];
        yield ['upper-alpha', 27, 'AA'];
        yield ['lower-alpha', 52, 'az'];
        yield ['upper-latin', 702, 'ZZ'];
        yield ['lower-alpha', 703, 'aaa'];
        yield ['lower-alpha', 0, '0'];
        yield ['upper-alpha', -9, '-9'];
        yield ['upper-roman', 0, '0'];
        yield ['lower-roman', -5, '-5'];
        yield ['upper-roman', 4, 'IV'];
        yield ['lower-roman', 49, 'xlix'];
        yield ['Upper-Roman', 944, 'CMXLIV'];
        yield ['lower-roman', 1999, 'mcmxcix'];
        yield ['upper-roman', 3999, 'MMMCMXCIX'];
        yield ['lower-roman', 4000, '4000'];
        yield ['upper-roman', PHP_INT_MIN, strval(PHP_INT_MIN)];
    }

    #[DataProvider('increments')]
    public function testExplicitIncrementsOverrideThePreviousValue(string $value, int $expected): void
    {
        $styles = $this->styles('@page { counter-increment: page 7 }'
            .'@page Report { counter-increment: '.$value.' }');

        self::assertSame([['page', 7]], $styles->marginsFor('', 1)['increment']);
        self::assertSame([['page', $expected]], $styles->marginsFor('Report', 1)['increment']);
        self::assertSame([['page', $expected]], $styles->marginsFor('Report', 0)['increment']);
    }

    public static function increments(): iterable
    {
        yield ['page', 1];
        yield ['none', 1];
        yield ['NoNe', 1];
        yield ['page 0', 0];
        yield ['page -0', 0];
        yield ['page +12', 12];
        yield ['page+2', 2];
        yield ['page -23', -23];
        yield ['page 00017', 17];
        yield ["page\t\n+3", 3];
        yield ['page/**/-5', -5];
        yield ['page 2147483647', 2147483647];
        yield ['page -2147483648', -2147483647 - 1];
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRulesFailEvenInInactiveMedia(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->styles($rule);
    }

    public static function invalidRules(): iterable
    {
        foreach (self::unsupportedRules() as $rule) {
            yield [$rule];
            yield ['@media screen { '.$rule.' }'];
        }
    }

    private static function unsupportedRules(): iterable
    {
        foreach ([
            '', 'initial 2', 'inherit', 'unset 2', 'chapter,', 'chapter 2.0', 'none 2', 'none page',
            'page none', 'page 1.5', 'page 1e2', 'page + 1', 'page -', 'page +',
            'page ++2', 'page 2px', 'page 1 2', 'page 1 page 2px', 'page 1 chapter,',
            'page 2/**/3', 'page 1/**/2', 'page +/**/2', '1page', '-2page',
            'page -2147483649', 'page 2147483648',
            'page 999999999999999999999999999999999999',
            'page -999999999999999999999999999999999999',
        ] as $value) {
            yield '@page { counter-increment: '.$value.' }';
        }

        foreach ([
            '', 'title', '123', 'normal "Text"', 'none counter(page)', 'no/**/ne',
            'url("image.png")', 'attr(title)', 'var(title)', 'counters(page)',
            'counter(none)', 'counter(default)', 'counter(1chapter)', 'counter("page")',
            'counter()', 'counter(page,)', 'counter(page, lower-greek)', 'counter(page pages)',
            'counter(page, upper-roman, decimal)', 'counter(page, "upper-alpha")', 'counter(page, upper-/**/roman)',
            'counter(page', 'counter(page))', 'counter (page)', 'counter/**/(page)',
            'count/**/er(page)', 'counter(p/**/age)', 'counter(page) junk',
            '"A", "B"', '"A" + "B"', '"A" !im/**/portant', '"A" !important !important',
            '"cafē"', "\"A\x01B\"", "\"A\x7fB\"", "\"A\nB\"", '"unterminated', "'unterminated",
            '"\0"', '"\7f"', '"\80"', '"\000113"', '"\110000"', "\"\x1f0\x1f\"",
        ] as $value) {
            yield '@page { @top-left { content: '.$value.' } }';
        }

        foreach ([
            'text-align: justify auto', 'text-align: middle', 'text-align: le/**/ft',
            'vertical-align: center', 'vertical-align: baseline', 'vertical-align: 2px',
            'margin: --1px', 'padding: auto', 'color: transparent', 'font-size: 12',
            'size: 200px', 'page: Report', 'counter-increment: page 1.5', 'counter-reset: reversed(page)',
            'content "Missing colon"', 'content: "A" text-align: right',
        ] as $declaration) {
            yield '@page { @top-left { '.$declaration.' } }';
        }

        foreach ([
            '@top-center-corner', '@bottom-middle', '@left-center', '@right-top-corner',
            '@unknown', '@top-left extra', '@top-left:first', '@top-le/**/ft',
        ] as $selector) {
            yield '@page { '.$selector.' { content: "Text" } }';
        }

        foreach (['counter-reset', 'counter-set'] as $property) {
            foreach (['custom 2.5', 'page 1.5', 'page 1 page 2.0', 'page -2147483649', 'pages 2147483648'] as $value) {
                yield '@page { '.$property.': '.$value.' }';
            }
            yield 'p { '.$property.': page 1 }';
            yield '@page { @top-center { '.$property.': page 1 none } }';
        }
        yield '@page { content: "Text" }';
        yield '@page { text-align: center end }';
        yield '@page { vertical-align: middle }';
        yield '@page { display: grid; @top-left { content: "Text" } }';
        yield '@page { @top-left { content: "Text" } display: grid }';
        yield '@page { @top-left { content: "Text" } margin: invalid }';
        yield '@page { margin: 5px @top-left { content: "Text" } }';
        yield '@page { @top-left; }';
        yield '@page { @top-left { @bottom-right { content: "Nested" } } }';
        yield '@page { @top-left { content: "Text"; @unknown {} } }';
        yield '@page { @media print { @top-left { content: "Nested" } } }';
        yield '@page { @page Report { @top-left { content: "Nested" } } }';
        yield '@page { p { content: "Text" } }';
        yield '@top-left { content: "Outside" }';
        yield 'p { counter-increment: page }';
        yield '@page Report :first { @top-left { content: "Text" } }';
        yield '@page Report, :empty { @top-left { content: "Text" } }';
        foreach ([':ri/**/ght', ': left', 'Report :left', 'Report:right :first', ':right:', ':left:blanked'] as $selector) {
            yield '@page '.$selector.' { counter-increment: page }';
        }
        yield '@page A/**/B { @top-left { content: "Text" } }';
        yield '@page { @top-left { content: "Text" }';
        yield '@page { @top-left { content: "Text"';
        yield '@page { @top-left { content: "Text" /* unterminated } }';
    }

    private function assertBoxes(array $expected, Stylesheet $styles, string $name = '', int $index = 1): void
    {
        $boxes = $styles->marginsFor($name, $index)['boxes'];
        self::assertCount(count($expected), $boxes);

        foreach ($expected as $position => [$text, $horizontal, $vertical]) {
            self::assertArrayHasKey($position, $boxes);
            $box = $boxes[$position];
            self::assertIsArray($box);
            self::assertEqualsCanonicalizing([
                'font', 'font-size', 'line-height', 'content', 'text-align', 'text-indent', 'text-transform', 'vertical-align', 'visible', 'color',
                'letter-spacing', 'word-spacing', 'background-color', 'background-clip', 'padding', 'margin', 'width', 'height', 'decorations', 'outline', 'z-index',
                'border-width', 'border-style', 'border-color', 'box-sizing', 'min-width', 'max-width', 'min-height', 'max-height',
                'counter-reset', 'counter-increment', 'counter-set',
            ], array_keys($box));
            foreach (['counter-reset', 'counter-increment', 'counter-set'] as $property) {
                self::assertSame([], $box[$property]);
            }
            self::assertNull($box['background-color']);
            self::assertTrue($box['visible']);
            self::assertSame(0, $box['z-index']);
            self::assertNull($box['outline']);
            self::assertSame([], $box['decorations']);
            self::assertSame('border-box', $box['background-clip']);
            self::assertSame([0, 0, 0, 0], $box['padding']);
            self::assertSame([0, 0, 0, 0], $box['margin']);
            self::assertNull($box['width']);
            self::assertNull($box['height']);
            self::assertSame('content-box', $box['box-sizing']);
            foreach (['min-width', 'max-width', 'min-height', 'max-height'] as $limit) {
                self::assertNull($box[$limit]);
            }
            self::assertSame([0, 0, 0, 0], $box['border-width']);
            self::assertSame(array_fill(0, 4, 'none'), $box['border-style']);
            self::assertSame(array_fill(0, 4, '000000'), $box['border-color']);
            self::assertSame(Font::Courier, $box['font']);
            self::assertSame(16, $box['font-size']);
            self::assertSame(20, $box['line-height']);
            self::assertSame('none', $box['text-transform']->value);
            self::assertSame(0, $box['text-indent']);
            self::assertSame(0, $box['letter-spacing']);
            self::assertSame(0, $box['word-spacing']);
            self::assertSame('000000', $box['color']);
            self::assertInstanceOf(MarginContent::class, $box['content']);
            self::assertSame($text, $box['content']->text(3, 12), $position);
            $offset = match ($horizontal) {
                'left' => 0, 'center' => 10, 'right' => 20,
                default => self::fail($position),
            };
            self::assertEquals([$offset, 0, 0], $box['text-align']->offsets('X', 20, wraps: false), $position);
            self::assertSame($vertical, $box['vertical-align'], $position);
        }
    }

    private function styles(string $css): Stylesheet
    {
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style>', overrideEncoding: 'UTF-8');

        return new Stylesheet($document, new Paper(200, 300, 0));
    }
}
