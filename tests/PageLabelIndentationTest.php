<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageLabelIndentationTest extends PaginationTestCase
{
    private function labels(string $rules, string $root = ''): array
    {
        $html = '<style>html {'.$root.'} body {text-indent:0} @page {size:300px 180px; margin:40px 50px;'
            .'font:20px/24px Courier;'.$rules.'}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];

        return iterator_to_array((new MarginLayout(null))->lines($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
    }

    private function label(string $page, string $box, string $root = ''): TextLine
    {
        return $this->labels($page.';@top-left {content:"A B"; width:100px;'.$box.'}', $root)[0];
    }

    public function testUpstreamIndentValuesOnPagesAndLabels(): void
    {
        $positions = [
            '10px' => 60, '20%' => 70, '-30px' => 20, '-40%' => 10, '10px hanging' => 50,
            '20% each-line' => 70, 'each-line 10px' => 60, 'hanging 20% each-line' => 50,
            'calc(2em + 3ex)' => 117, 'calc(50% + 60px)' => 210, 'calc(2em + 3ex) hanging each-line' => 50,
            'hanging calc(50% + 60px)' => 50, 'each-line hanging calc(2em + 3ex)' => 50,
            'calc(50% + 60px) each-line hanging' => 50,
        ];
        foreach (['valid' => 14, 'invalid' => 7] as $kind => $count) {
            $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/text-indent-'.$kind.'.html');
            self::assertIsString($source);
            preg_match_all('/test_'.$kind.'_value\("text-indent", "([^"]+)"/', $source, $values);
            self::assertCount($count, $values[1]);
            foreach ($values[1] as $value) {
                $rule = 'text-indent:'.$value;
                if ($kind === 'valid') {
                    $box = str_contains($value, 'calc(') ? 'width:200px;' : '';
                    self::assertEquals($positions[$value], $this->label('font-family:Times;'.$rule, $box)->leftPx, $rule);
                    self::assertEquals($positions[$value], $this->label('font-family:Times', $box.$rule)->leftPx, $rule);
                    unset($positions[$value]);
                    continue;
                }
                foreach ([$rule, '@top-left {'.$rule.'}'] as $css) {
                    try {
                        Pdf::html('<style media="screen">@page {'.$css.'}</style>X');
                        self::fail($css);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString('declaration', $error->getMessage(), $css);
                    }
                }
            }
        }
        self::assertSame([], $positions);
    }

    #[TestWith(['', '', 66])]
    #[TestWith(['text-indent:inherit', 'font-size:10px', 66])]
    #[TestWith(['text-indent:1em', 'font-size:10px; text-indent:unset', 70])]
    #[TestWith(['text-indent:1lh', 'font-size:10px; line-height:16px', 74])]
    #[TestWith(['text-indent:3ch', 'font-size:10px; text-indent:inherit', 86])]
    #[TestWith(['text-indent:3ch', 'font-size:10px; text-indent:2ch', 62])]
    #[TestWith(['text-indent:initial', '', 50])]
    #[TestWith(['text-indent:1em', 'text-indent:initial', 50])]
    #[TestWith(['text-indent:1em', 'text-indent:2rem !important; text-indent:3px', 82])]
    #[TestWith(['text-indent:unset', 'text-indent:10% EACH-LINE', 60])]
    #[TestWith(['text-indent:CaLc(1ch + 10%)', 'font-size:10px', 72])]
    #[TestWith(['text-indent:unset', 'font-size:10px;text-indent:CALC(1CH + 10%)', 66])]
    public function testTheDeclaringFontDeterminesAnInheritedLength(string $page, string $box, int $left): void
    {
        self::assertEquals($left, $this->label($page, $box, 'text-indent:1em')->leftPx);
    }

    public function testAnInheritedViewportIndentUsesTheFirstPrintableWidth(): void
    {
        self::assertEquals(70, $this->label('', '', 'text-indent:10vw')->leftPx);
        self::assertEquals(80, $this->label('', '', 'text-indent:calc(10vw + 10%)')->leftPx);
    }

    public function testOnlyLabelsThatInheritThePageIndentResolveIt(): void
    {
        $page = 'font-size:15px;text-indent:calc(.1em + 10%)';
        self::assertEquals(50, $this->label($page, 'text-indent:initial')->leftPx);
        $this->expectException(InvalidArgumentException::class);
        $this->label($page, 'text-indent:inherit');
    }

    #[TestWith(['left', 70, 0, 0])]
    #[TestWith(['center', 92, 0, 0])]
    #[TestWith(['right', 114, 0, 0])]
    #[TestWith(['justify-all', 70, 44, 0])]
    #[TestWith(['justify-all; text-justify:inter-character', 70, 0, 22])]
    public function testAlignmentUsesTheSpaceAfterTheIndent(string $align, int $x, int $word, int $letter): void
    {
        $line = $this->label('text-indent:20%', 'text-align:'.$align);
        self::assertEquals([$x, $word, $letter], [$line->leftPx, $line->wordSpacingPx, $line->letterSpacingPx]);
    }

    public function testLengthsAndPercentagesContributeDifferentlyToAutomaticWidths(): void
    {
        [$a, $b] = $this->labels('@top-left {content:"A"; text-indent:12px} @top-right {content:"BB"; text-align:left}');
        self::assertEquals([62, 150], [$a->leftPx, $b->leftPx]);

        [$a, $b] = $this->labels('@top-left {content:"A"; text-indent:30%} @top-right {content:"BB"; text-align:left}');
        self::assertEquals(70, $a->leftPx);
        self::assertEqualsWithDelta(50 + 200 / 3, $b->leftPx, 1e-10);
    }

    public function testAutomaticLabelWidthsIncludeOnlyTheFixedPartOfTheIndent(): void
    {
        [$a, $b] = $this->labels('@top-left {content:"A"; text-indent:calc(12px + 30%)}'
            .'@top-right {content:"BB"; text-align:left}');
        self::assertEquals([92, 150], [$a->leftPx, $b->leftPx]);
    }

    public function testCalculatedIndentsUseTheExactFractionalBoxWidth(): void
    {
        [$a, $b] = $this->labels('@top-left {content:"A"; text-indent:calc(6px + 30%)}'
            .'@top-right {content:"BBB"; text-align:left}');
        self::assertEquals(76, $a->leftPx);
        self::assertEqualsWithDelta(50 + 200 / 3, $b->leftPx, 1e-10);
    }

    #[TestWith(['15% * 2', 76])]
    #[TestWith(['15% / 2', 61])]
    #[TestWith(['-15% / 2', 51])]
    public function testPercentageProductsUseTheFinalWidthOfTheLabel(string $term, int $left): void
    {
        [$a, $b] = $this->labels('@top-left {content:"A"; text-indent:calc(1ch/2 + '.$term.')}'
            .'@top-right {content:"BBB"; text-align:left}');
        self::assertEquals($left, $a->leftPx);
        self::assertEqualsWithDelta(50 + 200 / 3, $b->leftPx, 1e-10);
    }

    public function testCalculatedIndentsRespectPaddingAndBorders(): void
    {
        $line = $this->label('text-indent:calc(1ch + 25%)',
            'font-size:10px; box-sizing:border-box; border:2px solid; padding:0 8px');
        self::assertEquals(92, $line->leftPx);
    }

    #[TestWith(['calc(50% + 15px)'])]
    #[TestWith(['calc(50% - 101px)'])]
    #[TestWith(['calc(1px + 0.5%)'])]
    #[TestWith(['calc(19200px + 1%) hanging'])]
    public function testCalculatedIndentsMustFitTheLabel(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->label('', 'text-indent:'.$value);
    }

    public function testTheCenterAndBothSidesKeepTheirExactShares(): void
    {
        $lines = $this->labels('text-indent:30%; @top-left {content:"A"} @top-center {content:"B"; text-align:left}'
            .'@top-right {content:"C"; text-align:left}');
        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            $offset = ['A' => 0, 'B' => 1, 'C' => 2][$line->text];
            self::assertEqualsWithDelta(70 + $offset * 200 / 3, $line->leftPx, 1e-10);
        }
    }

    public function testPercentagesUseTheFinalContentWidthForRowsColumnsAndCorners(): void
    {
        $lines = $this->labels('text-indent:25%;'
            .'@top-left {content:"A"; max-width:96px; box-sizing:border-box; border:2px solid; padding:6px}'
            .'@left-middle {content:"B"; padding:5px; text-align:left}'
            .'@top-right-corner {content:"C"; border:1px solid}');
        $positions = array_column($lines, 'leftPx', 'text');
        self::assertEquals(['A' => 78, 'B' => 15, 'C' => 263], $positions);
    }

    #[TestWith(['@top-left', 'AAAAAAAAAAAAAAAAAA', 10])]
    #[TestWith(['@right-middle', 'ABCDE', 240])]
    #[TestWith(['@bottom-right-corner', 'ABCDE', 240])]
    public function testNegativePercentagesCanMakeAnAutomaticLabelFit(string $box, string $text, int $left): void
    {
        [$line] = $this->labels($box.' {content:"'.$text.'"; text-indent:-20%; text-align:left}');
        self::assertEquals($left, $line->leftPx);
    }

    public function testNegativePercentagesPreserveTheProportionsOfAnOverfullRow(): void
    {
        [$left, $right] = $this->labels('text-indent:-20%; @top-left {content:"AAAAA"}'
            .'@top-right {content:"BBBBBBBBBBBBBBB"; text-align:left}');
        self::assertEquals([40, 70], [$left->leftPx, $right->leftPx]);
    }

    public function testLargeSharesKeepTheExactIndentOnWideSheets(): void
    {
        $html = '<style>@page {size:16100px 180px; margin:40px 50px; font:20px/24px Courier;'
            .'@top-left {content:"A"; font:1px/2px Helvetica}'
            .'@top-center {content:"BB"; letter-spacing:12476px; text-align:left; text-indent:0.6250667%}'
            .'@top-right {content:"B"; font:1px/2px Helvetica}}</style>X';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $lines = iterator_to_array($layout->lines($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
        $positions = array_column($lines, 'leftPx', 'text');
        self::assertEqualsWithDelta(150 + 16000 * 667 / 12501334, $positions['BB'], 1e-10);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html(str_replace('0.6250667%', '0.625066700000000001%', $html));
    }

    public function testLargePercentagesCanIndentNarrowLabelsByWholePixels(): void
    {
        // After padding, the left box's content width is 1/171251 px.
        [$left, $right] = $this->labels('margin:40px 16px 40px 150px; font:1px/2px Helvetica;'
            .'@top-left {content:"t"; padding-right:1px; text-indent:-2157762600%}'
            .'@top-right {content:"*+"; text-align:left; letter-spacing:37px; padding-right:132px; text-indent:-13700.08%}');

        self::assertEquals(24, $left->leftPx);
        self::assertEqualsWithDelta(14 + 1 / 171251, $right->leftPx, 1e-10);
    }

    public function testThePercentageAndItsDivisorCanBothExceedThe32BitIntegerLimit(): void
    {
        $indent = TextIndent::parse('-2500000000%');
        self::assertNotNull($indent);
        self::assertEquals(-1, $indent->labelOffset(1, 25000000));
        self::assertEquals(-19200, $indent->labelOffset(19200, 25000000));

        $this->expectException(InvalidArgumentException::class);
        $indent->labelOffset(19201, 25000000);
    }

    public function testNegativeIndentsCanUseSpaceToTheLeftOfTheContentBox(): void
    {
        self::assertEquals(34, $this->label('', 'width:20px; text-indent:-80%')->leftPx);
        self::assertEquals(0, $this->label('', 'text-indent:-50px')->leftPx);
        self::assertEquals(114, $this->label('', 'text-indent:-80px; text-align:right')->leftPx);
    }

    #[TestWith(['@top-left {content:"AAAAAAAAAAAAAAAAAAAAA"; text-indent:-20%}'])]
    #[TestWith(['@right-middle {content:"ABCDEF"; text-indent:-20%}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:-26%}'])]
    #[TestWith(['@top-left {content:"A"; padding-left:201px; text-indent:-100%}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:-20% hanging; width:10px}'])]
    #[TestWith(['@top-left {content:""; padding-left:10px}'
        .'@top-right {content:"AAAAAAAAAAAAAAAAAAAA"; text-indent:-25%}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:-51px}'])]
    #[TestWith(['@top-left {content:"ABC"; width:55px; text-indent:20px}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:100%}'])]
    #[TestWith(['@top-left {content:"A"; width:75px; text-indent:50%}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:20%} @top-right {content:"BB"}'])]
    #[TestWith(['@top-left {content:"A"; text-indent:30.000000000000000001%} @top-right {content:"BB"}'])]
    public function testTheIndentMustUseWholePixelsAndLeaveRoomForTheLabel(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->labels($rule);
    }

    public function testAnEmptyLabelDoesNotReserveAnIndent(): void
    {
        [$line] = $this->labels('@top-left {content:""; text-indent:180px} @top-right {content:"ABC"; text-align:left}');
        self::assertEquals(50, $line->leftPx);
    }

    public function testTheFixturesKeepTheBodyAndBackgroundsInPlace(): void
    {
        $path = __DIR__.'/../proof/fixtures/page-label-indentation-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(Pdf::html($ref)->output(), $bytes);
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams));
        foreach ([['North', '45.00', '103.50'], ['South', '67.50', '96.00']] as $i => [$text, $header, $footer]) {
            $stream = $streams[1][$i];
            self::assertSame(2, substr_count($stream, '/Artifact << /Type /Pagination >> BDC'));
            self::assertStringContainsString('15.00 79.50 Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString('15.00 90.00 180.00 30.00 re f', $stream);
            self::assertStringContainsString('60.00 0.00 90.00 30.00 re f', $stream);
            self::assertStringContainsString($header.' 102.00 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString($footer.' 10.50 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
        }
    }
}
