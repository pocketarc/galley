<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\GlyphWidths;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginLeaderTest extends PaginationTestCase
{
    private const string PAGE = 'size:120px 150px; margin:30px 0; font:20px/25px Courier;';
    private const string ENTRY = 'content:"Terms" leader(dotted) "12"';

    private function labels(string $boxes, string $page = self::PAGE): array
    {
        $flow = Flow::read('<style>@page {'.$page.$boxes.'}</style>X', new Paper());
        $layout = new MarginLayout($flow->language);

        return iterator_to_array($layout->lines($flow->paper, $flow->marginsFor('', 0)['boxes'], 1, 1));
    }

    public function testMarginLeadersMatchFixedTextAcrossBlankSheets(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/margin-leaders-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/margin-leaders-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input);
        self::assertCount(3, $pdf->papers);
        self::assertStringContainsString('/St 7', $pdf->output());
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    #[TestWith(['dotted', 'Terms...12'])]
    #[TestWith(['SoLiD', 'Terms___12'])]
    #[TestWith(['space', 'Terms   12'])]
    #[TestWith(['"\2e "', 'Terms...12'])]
    #[TestWith(['".\A "', 'Terms...12'])]
    #[TestWith(['".-"', 'Terms.-12'])]
    #[TestWith(['"  .  "', 'Terms . 12'])]
    public function testMarginBoxesContainOnlyWholeCopiesOfThePattern(string $pattern, string $expected): void
    {
        [$line] = $this->labels('@top-center {content:"Terms" LeAdEr( '.$pattern.' ) "12"}');
        self::assertSame($expected, $line->text);
        self::assertEquals(120, 12 * strlen($line->text) + array_sum($line->tabAdjustments));
    }

    public function testEveryMarginBoxCanContainALeader(): void
    {
        $boxes = [
            'top-left-corner', 'top-left', 'top-center', 'top-right', 'top-right-corner',
            'bottom-left-corner', 'bottom-left', 'bottom-center', 'bottom-right', 'bottom-right-corner',
            'left-top', 'left-middle', 'left-bottom', 'right-top', 'right-middle', 'right-bottom',
        ];
        foreach ($boxes as $name) {
            $html = '<style>@page {size:360px 360px; margin:120px; font:20px/25px Courier;'
                .'@'.$name.' {'.self::ENTRY.'}}</style>X';
            $reference = str_replace(self::ENTRY, 'content:"Terms...12"', $html);
            self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output(), $name);
        }
    }

    #[TestWith(['"Terms" leader(dotted) target-counter("#x", page)', 'Terms'])]
    #[TestWith(['string(Title) leader(solid) "12"', '12'])]
    #[TestWith(['" " leader(space) "12"', '12'])]
    #[TestWith(['"\a0 Terms\a0" leader(dotted) string(Title)', '\a0 Terms\a0'])]
    #[TestWith(['"" leader(dotted) ""', ''])]
    public function testNoLeaderAppearsIfTextIsMissingOnEitherSide(string $content, string $expected): void
    {
        $html = '<style>@page {'.self::PAGE.'@top-right {content:'.$content.'}}</style>X';
        $reference = str_replace($content, '"'.$expected.'"', $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['leader(dotted) "12"'])]
    #[TestWith(['"A" leader(dotted)'])]
    #[TestWith(['"A" leader(dotted) leader(space) "12"'])]
    #[TestWith(['"A" leader("") "12"'])]
    #[TestWith(['"A" leader(dashed) "12"'])]
    #[TestWith(['"A" leader(dotted, solid) "12"'])]
    public function testMarginLeadersMustAppearOnceBetweenTwoLabels(string $content): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Galley does not support this content in a page margin box.');
        $this->labels('@top-left {content:'.$content.'}');
    }

    public function testThePatternAndBothLabelsMustFitOnOneLine(): void
    {
        [$line] = $this->labels('@top-left {width:96px;'.self::ENTRY.'}');
        self::assertSame('Terms.12', $line->text);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line.');
        $this->labels('@top-left {width:95px;'.self::ENTRY.'}');
    }

    public function testSpaceLeadersMustHaveAPositiveWidth(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->labels('@top-left {word-spacing:-12px; content:"A" leader(space) "B"}');
    }

    public function testTheLeaderFillsOnlyTheSpaceLeftAfterPaddingBordersAndIndentation(): void
    {
        [$line] = $this->labels('@top-center {padding:1px 5px; border:1px solid; text-indent:12px;'.self::ENTRY.'}');
        self::assertSame('Terms.12', $line->text);
        self::assertEquals(18, $line->leftPx);
    }

    public function testTheLeaderEndsAtTheRightEdgeOfABoxWithFractionalWidth(): void
    {
        [$line, $right] = $this->labels('@top-left {content:"A" leader(dotted) "B"; text-decoration:underline}'
            .'@top-right {content:"ABCD"; text-align:left}');
        self::assertSame('A..B', $line->text);
        self::assertEqualsWithDelta(360 / 7, $right->leftPx, 0.000001);
        self::assertEqualsWithDelta($right->leftPx, 48 + array_sum($line->tabAdjustments), 0.000001);
        self::assertEqualsWithDelta($right->leftPx, $line->decorations()['underline'][0]->widthPx, 0.000001);
    }

    #[TestWith(['Courier'])]
    #[TestWith(['Helvetica'])]
    #[TestWith(['Times'])]
    public function testThePageNumberEndsAtTheRightEdgeInEachFont(string $font): void
    {
        [$line] = $this->labels('@bottom-right {font-family:'.$font.'; content:"Fees" leader(".-") "1";'
            .'text-align-last:justify; text-justify:inter-character}');
        self::assertMatchesRegularExpression('/^Fees(\.-)+1$/', $line->text);
        $width = 0;
        foreach (str_split($line->text) as $glyph) {
            $width += GlyphWidths::advance($line->font, $glyph) * $line->fontSizePx;
        }
        self::assertSame(0.0, $line->letterSpacingPx);
        self::assertEqualsWithDelta(120, $line->leftPx + $width / 1000 + array_sum($line->tabAdjustments), 0.000001);
    }

    public function testSourceTextAndPatternBoundariesStayIntactAfterCaseChanges(): void
    {
        [$line] = $this->labels('@top-left {text-transform:uppercase; content:"Maß" leader("ß") "ß"}');
        self::assertSame('MASSSSSSSS', $line->text);
        self::assertSame('Maßßßß', $line->sourceText());
        self::assertSame([], $line->tabAdjustments);
    }

    public function testSpacesAndQuoteDepthStayIntactAcrossTheLeader(): void
    {
        [$line] = $this->labels('@bottom-center {quotes:"[" "]"; content:open-quote "A  " leader(dotted) "  B" close-quote}');
        self::assertSame('[A .... B]', $line->text);
    }

    public function testAutomaticWidthsIncludeSpaceForOneCopyOfThePattern(): void
    {
        $lines = $this->labels('@top-left {content:"A" leader(dotted) "B"} @top-right {content:"X" leader(solid) "Y"}');
        self::assertSame(['A...B', 'X___Y'], array_column($lines, 'text'));
        self::assertEquals([0, 60], array_column($lines, 'leftPx'));
    }

    public function testVariablePatternsMatchThePageRule(): void
    {
        $css = ':root {--pattern:dotted} @page {'.self::PAGE.'@top-left {content:"Fees" leader(var(--pattern)) counter(page)}}'
            .'@page :left {--pattern:solid} p {break-before:page}';
        $this->assertPdfPages($css, '<nav>X</nav><p>Y</p>', ['XFees.....1', 'YFees_____2']);
    }

    #[TestWith(['letter-spacing:1px', 'dotted', 'Terms..12', [4 => 4]])]
    #[TestWith(['word-spacing:2px', 'space', 'Terms  12', [4 => 4, 6 => 4]])]
    public function testMarginLeadersIncludeWordAndLetterSpacing(string $style, string $pattern, string $expected, array $gaps): void
    {
        [$line] = $this->labels('@top-center {'.$style.'; content:"Terms" leader('.$pattern.') "12"}');
        self::assertSame($expected, $line->text);
        self::assertEquals($gaps, $line->tabAdjustments);
    }

    public function testPageNumbersAfterSpaceLeadersMatchSeparatelyAlignedPageNumbers(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/space-leaders-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/space-leaders-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        $pdf = Pdf::html($input)->output();
        $fixed = Pdf::html($reference)->output();
        self::assertStringContainsString('92.25 72.75 Tm <3132> Tj', $fixed);
        self::assertStringContainsString("92.25 72.75 Tm\n<3132> Tj", $pdf);
    }

    public function testLeaderGapsAlignWithMarginLabels(): void
    {
        $css = '@page {size:288px 120px; margin:36px 0; font:13px/30px Helvetica;'
            .'@top-center {content:"Terms" leader(space) "12"}}';
        $pdf = Pdf::html('<style>'.$css.'</style>X')->output();
        self::assertStringContainsString("205.158000 74.25 Tm\n<3132> Tj", $pdf);
    }

    public function testMaxContentIncludesOneCopyOfThePattern(): void
    {
        [$line] = $this->labels('@top-right {width:max-content;'.self::ENTRY.'}');
        self::assertSame('Terms.12', $line->text);
        self::assertEquals(24, $line->leftPx);
    }

    public function testMarginLeadersStayWithinTheByteLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('65,535');
        $this->labels('@top-left {font:1px/2px Helvetica; content:"A" leader(dotted) "B"}', 'size:19200px 60px; margin:10px 0;');
    }

    public function testLeaderWidthDependsOnTheWidthOfEachSheet(): void
    {
        $css = '@page {'.self::PAGE.'@bottom-center {'.self::ENTRY.'}} @page :left {width:144px} p {break-before:page}';
        $this->assertPdfPages($css, '<nav>X</nav><p>Y</p>', ['XTerms...12', 'YTerms.....12']);
    }
}
