<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextSpacingTest extends TestCase
{
    #[TestWith(['letter-spacing', 4, ['normal' => 0, '0' => 0, '-10px' => -10, '20px' => 20, '120%' => 48, '-10%' => -4]])]
    #[TestWith(['word-spacing', 3, ['normal' => 0, '0' => 0, '-20px' => -20, '10px' => 10, '120%' => 48, '-10%' => -4]])]
    public function testUpstreamParsingExamples(string $property, int $invalid, array $supported): void
    {
        $supported += ['calc(2em + 3ex)' => 1639, 'calc(2ch - 30%)' => 450, 'calc(40% + 50px)' => 250];
        foreach (['valid' => 9, 'invalid' => $invalid] as $kind => $count) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-text/parsing/'.$property.'-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("'.$property.'", "([^"]+)"/', $html, $values);
            self::assertCount($count, $values[1]);
            foreach ($values[1] as $value) {
                $css = $property.':'.$value;
                if ($kind === 'valid' && isset($supported[$value])) {
                    [$size, $width, $height, $baseline] = str_starts_with($value, 'calc(')
                        ? [500, 5000, 625, '609.00'] : [40, 180, 50, '48.75'];
                    $page = 'size:'.$width.'px '.(2 * $height).'px;margin:'.$height.'px 0 0;';
                    $input = '<style>@page {'.$page.'} p {font-size:'.$size.'px;text-align:end;'.$css.'}</style><p>A B</p>';
                    [$line] = $this->lines($input);
                    $extra = $supported[$value] * ($property === 'letter-spacing' ? 2 : 1);
                    $offset = $width - intdiv(18 * $size, 10) - $extra;
                    self::assertSame($offset, $line->leftPx, $css);
                    foreach ([$css.';@top-right {content:"A B"}', '@top-right {content:"A B";'.$css.'}'] as $rule) {
                        $input = '<style>@page {'.$page.'font-size:'.$size.'px;'.$rule.'}</style>X';
                        $bytes = Pdf::html($input)->output();
                        $position = sprintf('%.2F Tf 1 0 0 1 %.2F %s Tm', $size * 0.75, $offset * 0.75, $baseline);
                        self::assertStringContainsString($position, $bytes, $rule);
                    }
                    unset($supported[$value]);
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">p {'.$css.'}</style>A B');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
        }
        self::assertSame([], $supported);
    }

    public function testTheReferencePositionsAndPdfSpacingOperatorsAgree(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-spacing-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(1, $pages);
        self::assertSame(['A B C', 'A B', 'Order 17'], array_column($pages[0], 'text'));
        self::assertEquals([12, 58, 12], array_column($pages[0], 'leftPx'));
        self::assertEquals([20, 0, 24], array_column($pages[0], 'wordSpacingPx'));
        self::assertEquals([5, -4, 0], array_column($pages[0], 'letterSpacingPx'));
        self::assertSame('a b c', $pages[0][0]->original);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('15.000000 Tw 3.750000 Tc /F2', $pdf);
        self::assertStringContainsString("0 Tw\n0 Tc\n/F2 15.00 Tf <43> Tj", $pdf);
        self::assertStringContainsString("-3.000000 Tc <4120> Tj\n0 Tc\n<42> Tj", $pdf);
        self::assertStringContainsString('18.000000 Tw <'.bin2hex('Order 17').'> Tj', $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('a b c').'>', $pdf);
    }

    public function testBothPropertiesCascadeAndResetIndependently(): void
    {
        $html = '<style>html {font-size:20px; letter-spacing: 2PX; word-spacing: +4px}'
            .'section {word-spacing:-1px} #order {letter-spacing:NORMAL !important}</style>'
            .'<body style="text-align:end;width:100px">A <span> B</span><section>A B'
            .'<p id="order" style="letter-spacing:3px">A B</p></section>'
            .'<p style="word-spacing:normal">A B</p><p style="letter-spacing:0;word-spacing:-0">A B</p></body>';
        $lines = $this->lines($html);
        self::assertSame(array_fill(0, 5, 'A B'), array_column($lines, 'text'));
        self::assertEquals([56, 61, 65, 60, 64], array_column($lines, 'leftPx'));
        self::assertEquals([4, -1, -1, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([2, 2, 0, 2, 0], array_column($lines, 'letterSpacingPx'));
    }

    #[TestWith([Font::Courier, 70, 0.0])]
    #[TestWith([Font::TimesRoman, 54, 3.44])]
    public function testFractionalGlyphWidthsStayExactAcrossInlineBoundaries(Font $font, int $width, float $left): void
    {
        $input = '<html style="font-size:20px"><p style="text-align:end;width:'.$width.'px;'
            .'letter-spacing:2px; word-spacing:2px">W<span>i</span>   i<wbr>i</p>';
        $lines = $this->lines($input, $font);
        self::assertSame(['Wi ii'], array_column($lines, 'text'));
        self::assertEqualsWithDelta($left, $lines[0]->leftPx, 0.000001);
    }

    #[TestWith(['inter-word', 26, 2])]
    #[TestWith(['inter-character', 4, 13])]
    #[TestWith(['none', 4, 2])]
    public function testJustificationUsesTheRemainingSpace(string $method, int $word, int $letter): void
    {
        $html = '<html style="font-size:20px"><p style="width:66px;text-align:justify-all;text-justify:'.$method
            .';letter-spacing:2px;word-spacing:4px">A B</p>';
        [$line] = $this->lines($html);
        self::assertEquals([$word, $letter], [$line->wordSpacingPx, $line->letterSpacingPx]);
        self::assertEquals($method === 'none' ? 11 : 0, $line->leftPx);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString(sprintf('%.6F Tw %.6F Tc ', 0.75 * $word, 0.75 * $letter), $pdf);
    }

    public function testTrailingSpaceAndSingleCharactersUseNoExtraSpacing(): void
    {
        $html = '<html style="font-size:20px"><p style="width:44px;word-spacing:4px;letter-spacing:2px">'
            .'A B C<br><br>X</p>';
        $lines = $this->lines($html);
        self::assertSame(['A B', 'C', '', 'X'], array_column($lines, 'text'));
        self::assertSame([true, true, false, false], array_column($lines, 'spaceAfter'));
        self::assertEquals([4, 0, 0, 0], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([2, 0, 0, 0], array_column($lines, 'letterSpacingPx'));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("<4120> Tj\n0 Tw\n0 Tc\n<4220> Tj", $pdf);
        self::assertSame(2, substr_count($pdf, ' Tc'));
        self::assertSame(2, substr_count($pdf, ' Tw'));
    }

    public function testTheLastGapNeverPushesAnExactFitOntoAnotherLine(): void
    {
        $style = '<html style="font-size:20px"><p style="letter-spacing:3px; width:42px">';
        self::assertSame(['ABC'], array_column($this->lines($style.'ABC</p>'), 'text'));
        self::assertSame(['AB', 'C'], array_column($this->lines(str_replace('42px', '41px', $style).'ABC</p>'), 'text'));
        self::assertSame(['A', 'BC'], array_column($this->lines(str_replace('42px', '41px', $style).'A<wbr>BC</p>'), 'text'));
    }

    public function testViewportSpacingUsesTheFirstSheetWhileTheContinuationUsesTheNewWidth(): void
    {
        $input = '<style>@page {size:100px 100px; margin:0} @page:first {size:50px 25px}'
            .'html {font-size:20px; letter-spacing:4vw;word-spacing:8vw}</style>'
            .'<p>A B C D AB<wbr>CD<br>Order 17</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['A B'], array_column($pages[0], 'text'));
        self::assertSame(['C D AB', 'CD', 'Order', '17'], array_column($pages[1], 'text'));
        self::assertEquals([2, 2, 2, 2], array_column($pages[1], 'letterSpacingPx'));
        self::assertEquals([4, 0, 0, 0], array_column($pages[1], 'wordSpacingPx'));
    }

    #[TestWith([
        'ABC<p style="break-inside:avoid">DEFGHIJK</p>',
        [['AB', 'C'], ['DEFG', 'HIJK']],
    ])]
    #[TestWith([
        '<p>ABCDEFGHIJKLMNOPQRSTUVW</p><div style="page:end;height:75px">X</div>',
        [['ABCDEFG', 'HIJKLMN'], ['OPQR', 'STUV'], ['W'], ['X']],
    ])]
    public function testCoverBreaksUseTheChildsSpacingOnNarrowerPages(string $body, array $expected): void
    {
        $html = '<style>@page {size:24px 50px; margin:0} @page:first {size:36px 75px}'
            .'@page end:left {height:75px} html {font-size:20px; letter-spacing:4px}'
            .'p {letter-spacing:-8px}</style>'.$body;
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        $lines = array_map(static fn (array $items) => array_column($items, 'text'), $pages);

        self::assertSame($expected, $lines);
        self::assertSame(strip_tags($body), implode('', array_merge(...$lines)));
    }

    public function testNegativeSpacingCanRemoveTheEntireSpaceWithoutDroppingItsByte(): void
    {
        $html = '<html style="font-size:20px"><p style="width:24px; word-spacing:-1ch">A B C</p>';
        $lines = $this->lines($html);
        self::assertSame(['A B', 'C'], array_column($lines, 'text'));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("-9.000000 Tw <412042> Tj\n0 Tw\n<20> Tj", $pdf);
        preg_match_all('/<([0-9a-f]+)> Tj/', $pdf, $text);
        self::assertSame('A B C', hex2bin(implode('', $text[1])));
    }

    #[TestWith([Font::Courier, -10, -2])]
    #[TestWith([Font::Courier, 0, -11])]
    #[TestWith([Font::TimesRoman, -2, -3])]
    #[TestWith([Font::TimesRoman, 5, 3])]
    public function testCoverEstimatesAllowForSpacing(Font $font, int $word, int $letter): void
    {
        $breaker = new LineBreaker($font, 20, wordSpacingPx: $word, letterSpacingPx: $letter);
        foreach (['A B C', 'ii WW iii W', 'A BBBBBBBBBBB c dd', 'ZZZZZZZZZZZZZZZ'] as $text) {
            foreach ([20, 25, 36, 50, 80] as $width) {
                $starts = iterator_to_array($breaker->suffixStarts($text, $width));
                for ($offset = 0; $offset < strlen($text); ++$offset) {
                    if ($text[$offset] === ' ') {
                        continue;
                    }
                    $lines = iterator_to_array($breaker->wrap(substr($text, $offset), $width, false));
                    $first = array_find_key($starts, static fn (int $at) => $at <= $offset);
                    self::assertNotNull($first);
                    self::assertCount($first + 1, $lines);
                    self::assertLessThanOrEqual($breaker->maxCharactersPerLine($width), strlen($lines[0]->text));
                }
            }
        }
    }

    #[TestWith(['<p style="letter-spacing:2000em"></p>'])]
    #[TestWith(['<div style="word-spacing:0.01em"><p style="word-spacing:normal">X</p></div>'])]
    #[TestWith(['<html style="letter-spacing:0.01em"><body style="letter-spacing:normal">X</body>'])]
    #[TestWith(['<div style="word-spacing:-11px"><p style="letter-spacing:-2px"></p></div>'])]
    #[TestWith(['<p style="letter-spacing:-12px"> </p>'])]
    public function testVisibleBlocksWithoutDirectTextStillRequireValidSpacing(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>html {font-size:20px}</style>'.$html);
    }

    public function testOnlyWinningSpacingOnVisibleBlocksNeedsToResolve(): void
    {
        $html = '<style>div {letter-spacing:2000em} p {word-spacing:0.01em}</style>'
            .'<div hidden><p>X</p></div><div style="letter-spacing:normal"><p style="word-spacing:0">Y</p></div>';
        self::assertSame(['Y'], array_column($this->lines($html), 'text'));
        self::assertCount(1, Pdf::html('<html hidden style="letter-spacing:2000em">X')->papers);
    }

    #[TestWith(['letter-spacing:-12px'])]
    #[TestWith(['word-spacing:-13px'])]
    #[TestWith(['letter-spacing:-2px; word-spacing:-11px'])]
    #[TestWith(['letter-spacing:1.5px'])]
    #[TestWith(['word-spacing:1.5em; letter-spacing:0.01em'])]
    #[TestWith(['letter-spacing:1/**/px'])]
    #[TestWith(['word-spacing:+ 2px'])]
    #[TestWith(['word-spacing:19201px'])]
    public function testInvalidLengthsAndReversedAdvancesFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<html style="font-size:20px"><p style="'.$css.'">A B</p>');
    }

    public function testPageLabelsUseBothAdjustmentsBeforeAligningTheText(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/page-text-spacing-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(1, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(2, substr_count($bytes, '/Type /Pagination'));
        self::assertStringContainsString('9.00 42.75 Tm 15.000000 Tw 3.750000 Tc ', $bytes);
        self::assertMatchesRegularExpression('~0 Tw\n0 Tc\n/F\d+ 15\.00 Tf <43> Tj~', $bytes);
        self::assertStringContainsString('9.00 5.25 Tm 36.000000 Tw <'.bin2hex('Page 1').'> Tj', $bytes);
        self::assertStringContainsString('9.00 24.00 Tm <'.bin2hex('Order 17').'> Tj', $bytes);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace('144px', '143px', $html));
    }

    public function testEachLabelInheritsTheComputedLengthFromTheDeclaringFontAndFirstViewport(): void
    {
        $html = '<style>html {font-size:20px;word-spacing:1ch;letter-spacing:1vw}'
            .'body {letter-spacing:normal;word-spacing:normal}'
            .'@page {size:440px 160px; margin:30px 20px; font-family:Times; font-size:16px;'
            .'@top-left {content:"A B";font-size:10px;font-family:Courier}'
            .'@top-center {content:"A B";font-size:10px;font-family:Courier;word-spacing:1ch;letter-spacing:1rem}'
            .'@top-right {content:"A B";word-spacing:normal !important;letter-spacing:normal}}'
            .'@page Order:first {size:240px 160px; @top-right {word-spacing:1em}}'
            .'@page :left {word-spacing:1ch} p {page:Order}</style><p>X</p>';
        $flow = Flow::read($html, new Paper());
        self::assertSame(200, $flow->paper->printableWidthPx);
        self::assertSame(400, $flow->paperFor('Order', 1)->printableWidthPx);
        foreach ([[12, 6, 0], [8, 6, 0], [12, 6, 0]] as $index => $word) {
            $boxes = $flow->marginsFor('Order', $index)['boxes'];
            self::assertSame($word, array_column($boxes, 'word-spacing'));
            self::assertSame([2, 20, 0], array_column($boxes, 'letter-spacing'));
        }
    }

    public function testNegativeSpacingCanCloseTheGapWithoutAddingATrailingAdjustment(): void
    {
        $html = '<style>@page {size:24px 60px; margin:25px 0 0; font-size:20px;'
            .'@top-right {content:"A B"; word-spacing:-10px;letter-spacing:-2px}}</style>X';
        $bytes = Pdf::html($html)->output();
        self::assertStringContainsString('1.50 31.50 Tm -7.500000 Tw -1.500000 Tc', $bytes);
        self::assertStringContainsString("<4120> Tj\n0 Tw\n0 Tc\n<42> Tj", $bytes);
    }

    public function testSpacingAffectsTheSharedWidthEvenWhenIndividualLabelsFit(): void
    {
        $html = '<style>@page {margin:25px 0 0; @top-left {content:"AB"; font-size:20px;letter-spacing:2px}'
            .'@top-center {content:"A B";font-size:10px;word-spacing:3px}'
            .'@top-right {content:"X";font-size:20px;letter-spacing:100px}}</style>X';
        $bytes = Pdf::html($html, new Paper(73, 60, 0))->output();
        self::assertSame(1, substr_count($bytes, "\n0 Tc\n"));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html, new Paper(72, 60, 0));
    }

    #[TestWith(['<span style="word-spacing:1px">A B</span>'])]
    #[TestWith(['<br style="letter-spacing:1px">'])]
    #[TestWith(['<wbr style="letter-spacing:1px">'])]
    #[TestWith(['<style>@page {word-spacing:1vw}</style>'])]
    #[TestWith(['<style>@page {@top-left {letter-spacing:10%%}}</style>'])]
    #[TestWith(['<style media="screen">@page {@top-left {letter-spacing:1vh}}</style>'])]
    #[TestWith(['<style>@page {word-spacing:1.5px;@top-left {content:"A B"}}</style>'])]
    #[TestWith(['<style>@page {letter-spacing:-4px;@top-left {content:"AB";font-family:Times}}</style>'])]
    #[TestWith(['<style>@page {letter-spacing:-1px;@top-left {content:"A B";word-spacing:-9px}}</style>'])]
    public function testUnsupportedSpacingFails(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testTheNarrowestCharacterSetsTheLimitForNegativeLetterSpacing(): void
    {
        $input = '<html style="font-size:20px"><p style="letter-spacing:-4px">Wii</p>';
        self::assertEquals(-4, $this->lines($input)[0]->letterSpacingPx);
        self::assertEquals(-3, $this->lines(str_replace('-4px', '-3px', $input), Font::TimesRoman)[0]->letterSpacingPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($input, font: Font::TimesRoman);
    }

    public function testSpacingPercentagesFollowTheFontSizeOfEachBlock(): void
    {
        $html = '<style>html {font-size:20px;letter-spacing:10%;word-spacing:.2em} body {width:100px;text-align:end}'
            .'p {font-size:10px}</style>A B<p>A B</p><p style="word-spacing:20%">A B</p>'
            .'<p style="letter-spacing:initial;word-spacing:unset">A B</p>';
        $lines = $this->lines($html);
        self::assertEquals([56, 76, 78, 78], array_column($lines, 'leftPx'));
        self::assertEquals([2, 1, 1, 0], array_column($lines, 'letterSpacingPx'));
        self::assertEquals([4, 4, 2, 4], array_column($lines, 'wordSpacingPx'));
    }

    public function testMarginBoxesResolveInheritedPercentagesAgainstTheirOwnFonts(): void
    {
        $html = '<style>html {font-size:20px;letter-spacing:10%} @page {font-size:16px;word-spacing:20%;'
            .'@top-left {content:"A B";font-size:10px}'
            .'@top-center {content:"A B";font-size:20px;letter-spacing:normal}'
            .'@top-right {content:"A B";font-size:30px;word-spacing:-10%}}</style>Text';
        $boxes = Flow::read($html, new Paper())->marginsFor('', 0)['boxes'];
        self::assertSame([2, 4, -3], array_column($boxes, 'word-spacing'));
        self::assertSame([1, 0, 3], array_column($boxes, 'letter-spacing'));
    }

    #[TestWith([33, ['ABC'], [0]])]
    #[TestWith([32, ['AB', 'C'], [12.5, 20]])]
    public function testDifferentSizesShareTheGapAtAnInlineBoundary(int $width, array $expected, array $offsets): void
    {
        $html = '<p style="width:'.$width.'px;font-size:20px;letter-spacing:+10%;text-align:end">'
            .'A<span style="font-size:10px">B</span>C</p>';
        $lines = $this->lines($html);
        self::assertSame($expected, array_column($lines, 'text'));
        self::assertEquals($offsets, array_column($lines, 'leftPx'));
        self::assertStringContainsString('1.125000 Tc <41> Tj', Pdf::html($html)->output());
    }

    #[TestWith([' '])]
    #[TestWith(['&nbsp;'])]
    public function testWordSpacingUsesTheFontOfTheSpace(string $space): void
    {
        $html = '<p style="width:35px;font-size:20px;letter-spacing:10%;word-spacing:20%;text-align:end">'
            .'A<span style="font-size:10px">'.$space.'</span>B</p>';
        [$line] = $this->lines($html);
        self::assertSame('A B', $line->text);
        self::assertEquals(0, $line->leftPx);
        self::assertStringContainsString("1.125000 Tc <41> Tj\n1.500000 Tw\n/F1 7.50 Tf <20> Tj", Pdf::html($html)->output());
    }

    #[TestWith([' '])]
    #[TestWith(['&nbsp;'])]
    public function testWordSpacingRemainsActiveThroughTheLastSpace(string $space): void
    {
        $start = '<pre style="font-size:20px;word-spacing:20%;letter-spacing:10%;width:60px;text-align:end">';
        $end = '<span style="font-size:10px">'.$space.'</span></pre>';
        [$line] = $this->lines($start.'A'.$end);
        self::assertEquals(38.5, $line->leftPx);
        self::assertEquals(60, $line->textRightPx());
        self::assertStringContainsString("1.500000 Tw\n0 Tc\n/F1 7.50 Tf <20> Tj\n0 Tw\n", Pdf::html($start.'A'.$end)->output());

        [$only] = $this->lines($start.$end);
        self::assertEquals(52, $only->leftPx);
        self::assertEquals(60, $only->textRightPx());
        self::assertStringContainsString("1.500000 Tw <20> Tj\n0 Tw\n", Pdf::html($start.$end)->output());
    }

    public function testPercentageSpacingMatchesFixedPositions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/percentage-spacing-print.html');
        self::assertIsString($html);
        $lines = $this->lines($html);
        self::assertSame(['ABC', 'D E F', 'G H'], array_column($lines, 'text'));
        self::assertEquals([72, 67, 64], array_column($lines, 'leftPx'));
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('3.000000 Tw 1.500000 Tc', $pdf);
        self::assertStringContainsString('4.500000 Tw 2.250000 Tc', $pdf);
    }

    public function testTheHyphenUsesItsOwnFontSize(): void
    {
        $html = '<style>p {width:27px;text-align:end;font-size:20px;letter-spacing:10%;hyphenate-character:"--"}'
            .'span {font-size:10px}</style><p>A<span>&shy;</span>BBBB</p>';
        $lines = $this->lines($html);
        self::assertSame(['A--', 'BB', 'BB'], array_column($lines, 'text'));
        self::assertEquals(0.5, $lines[0]->leftPx);
        self::assertSame('A', $lines[0]->sourceText());
        self::assertSame('AB', $this->lines(str_replace('27px', '26px', $html))[0]->text);
        [$narrow] = $this->lines(str_replace('27px', '25px', $html));
        self::assertSame('A', $narrow->text);
        self::assertEquals(25, $narrow->textRightPx());
        self::assertSame(2, substr_count(Pdf::html($html)->output(), '/ActualText ()'));
    }

    public function testALiteralHyphenAfterASoftHyphenKeepsItsOwnSpacingAndSourceText(): void
    {
        $html = '<p style="font-size:20px;letter-spacing:10%;text-align:end;width:60px">'
            .'A<span style="font-size:10px">&shy;</span>-</p>';
        [$line] = $this->lines($html);
        self::assertSame('A-', $line->sourceText());
        self::assertEquals(60, $line->textRightPx());
    }

    #[TestWith(['<p style="font-size:16px;word-spacing:10%">A B</p>'])]
    #[TestWith(['<p style="font-size:20px;letter-spacing:10%">A<span style="font-size:15px">B</span></p>'])]
    #[TestWith(['<style>@page {font-size:20px;word-spacing:10%;@top-left {font-size:15px;content:"A B"}}</style>X'])]
    public function testPercentageSpacingMustResolveToWholePixels(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testSpacingOnTheNarrowerSecondSheet(): void
    {
        $input = '<style>@page {size:32px 90px;margin:0} @page:first {size:66px 25px}'
            .'html {font-size:20px;letter-spacing:10%;text-align:end} span {font-size:10px}</style>'
            .str_repeat('A<span>B</span>C', 3);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['ABCAB'], array_column($pages[0], 'text'));
        self::assertSame(['CA', 'BC'], array_column($pages[1], 'text'));
        self::assertEquals([6, 12.5], array_column($pages[1], 'leftPx'));
    }

    public function testAnUnderlineFollowsThePrintedText(): void
    {
        $input = '<p style="width:150px;text-align:end;font-size:20px;word-spacing:20%;letter-spacing:10%;'
            .'text-decoration:underline">A<span style="font-size:10px">B C</span>D</p>';
        [$line] = $this->lines($input);
        $underline = $line->decorations()['underline'][0];
        self::assertEquals(101, $underline->leftPx);
        self::assertEquals(49, $underline->widthPx);
    }

    public function testATabUsesTheBlockFontForItsStops(): void
    {
        $html = '<pre style="font-size:20px;letter-spacing:10%;word-spacing:20%;tab-size:2">'
            .'A<span style="font-size:10px">&#9;<mark>B</mark></span>C</pre>';
        [$line] = $this->lines($html);
        self::assertEquals(36, $line->decorations()['background'][0]->leftPx);
        self::assertEquals([1 => 13.5], $line->tabAdjustments);
        self::assertStringContainsString('[-1350.000000] TJ', Pdf::html($html)->output());

        $more = str_replace('</span>C', '&#9;<mark>C</mark></span>&#9;<mark>D</mark>', $html);
        [$line] = $this->lines($more);
        self::assertEquals([36, 72, 108], array_column($line->decorations()['background'], 'leftPx'));
    }

    #[TestWith(['A<span>&#9;</span>'])]
    #[TestWith(['A<span>&#9;</span>B'])]
    #[TestWith(['A&#9;<span>B</span>'])]
    #[TestWith(['A<span>&#9;&#9;B&#9;</span>'])]
    #[TestWith(['A<span>B&#9;</span>C'])]
    public function testZeroWidthTabsDoNotChangeTheGapBetweenFontSizes(string $body): void
    {
        foreach (['10%', '-10%'] as $spacing) {
            $html = '<style>span {font-size:10px}</style><pre style="width:60px;text-align:end;tab-size:0;'
                .'font-size:20px;word-spacing:20%;letter-spacing:'.$spacing.'">'.$body.'</pre>';
            [$line] = $this->lines($html);
            [$plain] = $this->lines(str_replace('&#9;', '', $html));
            self::assertEquals($plain->leftPx, $line->leftPx);
            self::assertEquals(60, $line->textRightPx());
        }
    }

    public function testNegativeSpacingUsesEachFontsOwnMetrics(): void
    {
        $html = '<p style="font-size:20px;letter-spacing:-40%;word-spacing:-20%;text-align:end;width:50px">'
            .'A<span style="font-size:10px">B C</span>D</p>';
        [$line] = $this->lines($html);
        self::assertEquals(30, $line->leftPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace('font-size:10px', 'font-size:10px;font-family:Times', $html));
    }

    public function testJustificationAddsToPercentageSpacing(): void
    {
        $input = '<p style="width:150px;text-align:justify-all;text-justify:inter-character;font-size:20px;'
            .'word-spacing:20%;letter-spacing:10%;text-decoration:underline">A<span style="font-size:10px">B C</span>D</p>';
        [$line] = $this->lines($input);
        self::assertEquals(150, $line->decorations()['underline'][0]->widthPx);
        $pdf = Pdf::html($input)->output();
        self::assertStringContainsString('3.000000 Tw 20.062500 Tc <41> Tj', $pdf);
        self::assertStringContainsString("1.500000 Tw\n19.687500 Tc\n/F1 7.50 Tf", $pdf);
    }

    public function testCalculatedSpacingUsesTheDeclaringFontAndTheCurrentSize(): void
    {
        $html = '<style>section {font-size:20px;word-spacing:calc(1ch - 10%);letter-spacing:calc(.5em - 20%)}'
            .'p {font-size:10px} section {width:100px;text-align:end}</style><section>A B<p>A B</p></section>';
        $lines = $this->lines($html);
        self::assertEquals([10, 11], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([6, 8], array_column($lines, 'letterSpacingPx'));
        self::assertEquals([42, 55], array_column($lines, 'leftPx'));
    }

    public function testAZeroSumCanChangeInsideASpan(): void
    {
        $html = '<style>html {font-size:20px;letter-spacing:calc(10% - 2px);word-spacing:calc(2px - 10%)}'
            .'span {font-size:10px} p {width:40px;text-align:end}</style><p>A<span>B C</span>D</p>';
        [$line] = $this->lines($html);
        self::assertSame('AB CD', $line->text);
        self::assertEquals(0, $line->leftPx);
        $pdf = Pdf::html($html)->output();
        self::assertEquals(40, $line->textRightPx());
        self::assertStringContainsString("0.750000 Tw\n-0.750000 Tc\n/F1 7.50 Tf <4220> Tj", $pdf);
        self::assertSame(['AB', 'CD'], array_column($this->lines(str_replace('40px', '39px', $html)), 'text'));
    }

    public function testCalculatedSpacingOnPagesAndMarginBoxes(): void
    {
        $html = '<style>html {font-size:20px;word-spacing:calc(2ch - 10%)}'
            .'@page {font-size:30px;letter-spacing:calc(.2em - 10%);'
            .'@top-left {content:"A B";font-size:10px}'
            .'@top-center {content:"A B";word-spacing:calc(1ch + 10%)}'
            .'@top-right {content:"A B";font-size:20px;letter-spacing:calc(.5em - 10%)}}</style>X';
        $labels = Flow::read($html, new Paper())->marginsFor('', 0)['boxes'];
        self::assertSame([23, 21, 22], array_column($labels, 'word-spacing'));
        self::assertSame([5, 3, 8], array_column($labels, 'letter-spacing'));
    }

    #[TestWith(['.1em'])]
    #[TestWith(['calc(.1em + 2px)'])]
    public function testMarginBoxesResolveOnlyTheWinningSpacing(string $spacing): void
    {
        $html = '<style>@page {font-size:15px;letter-spacing:'.$spacing.';'
            .'@top-left {content:"A B";letter-spacing:normal}}</style>X';
        $boxes = Flow::read($html, new Paper())->marginsFor('', 0)['boxes'];
        self::assertSame(0, $boxes['top-left']['letter-spacing']);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace('letter-spacing:normal', 'letter-spacing:inherit', $html));
    }

    public function testCalculatedSpacingUsesTheFirstViewport(): void
    {
        $html = '<style>html {font-size:20px;letter-spacing:calc(5vw - 10%)}'
            .'@page {size:80px 75px;margin:25px 0 0;@top-left {content:"AB";font-size:10px}}'
            .'@page :first {size:120px 50px} p {text-align:end}</style><p>AB<br>AB</p>';
        $flow = Flow::read($html, new Paper());
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(2, $pages);
        self::assertEquals([92, 52], [$pages[0][0]->leftPx, $pages[1][0]->leftPx]);
        foreach ([0, 1] as $index) {
            self::assertSame(5, $flow->marginsFor('', $index)['boxes']['top-left']['letter-spacing']);
        }
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {word-spacing:calc(5vw + 1px)}</style>X');
    }

    #[TestWith(['calc()'])]
    #[TestWith(['calc(0)'])]
    #[TestWith(['calc(1px + 0)'])]
    #[TestWith(['calc(+0 - 10%)'])]
    #[TestWith(['calc(.0 + 1px)'])]
    #[TestWith(['calc(1px - -0.00)'])]
    #[TestWith(['calc(1px+ 2px)'])]
    #[TestWith(['calc(1px -2px)'])]
    #[TestWith(['calc(1px + )'])]
    #[TestWith(['calc(1px + + 2px)'])]
    #[TestWith(['calc(1px + 3deg)'])]
    #[TestWith(['calc(calc(1px) - 1px)'])]
    #[TestWith(['calc(1px) calc(2px)'])]
    #[TestWith(['calc(1px + 1.5px)'])]
    #[TestWith(['calc(1px + var(--gap))'])]
    public function testSpacingCalculationsRejectInvalidOrUnsupportedExpressions(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {word-spacing:'.$value.'}</style>X');
    }

    #[TestWith(['<p style="word-spacing:calc(2px/**/+ 1px)">A B</p>'])]
    #[TestWith(['<p style="letter-spacing:calc(1px +/**/.5em)">AB</p>'])]
    #[TestWith(['<style>p {word-spacing:calc(1px -/**/.5em)}</style><p>A B</p>'])]
    #[TestWith(['<style>@page {letter-spacing:calc(1px +/**/.5em)}</style>X'])]
    #[TestWith(['<style>@page {@top-left {word-spacing:calc(1px -/**/.5em)}}</style>X'])]
    #[TestWith(['<style>p {letter-spacing:calc(2px -/**/1px)}</style>X'])]
    #[TestWith(['<style>@page {word-spacing:calc(1ch/**/+/**/2px)}</style>X'])]
    #[TestWith(['<style>@page {@top-left {letter-spacing:calc(2px/**/- 1px)}}</style>X'])]
    public function testACommentCannotReplaceRequiredWhitespace(string $invalid): void
    {
        $html = '<p style="letter-spacing:CALC(2px/**/ + /**/1px - -1px + +1px)">AB</p>';
        self::assertEquals(5, $this->lines($html)[0]->letterSpacingPx);
        $decimal = '<p style="font-size:20px;letter-spacing:calc(1px + /**/.5em -/**/ .25em)">AB</p>';
        self::assertEquals(6, $this->lines($decimal)[0]->letterSpacingPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($invalid);
    }

    public function testSpacingCalculationsAcceptThirtyTwoTerms(): void
    {
        $sum = implode(' + ', array_fill(0, 32, '1px'));
        $html = '<p style="letter-spacing:calc('.$sum.')">AB</p>';
        self::assertEquals(32, $this->lines($html)[0]->letterSpacingPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace($sum, $sum.' + 1px', $html));
    }

    #[TestWith(['calc(19200px + 1px)'])]
    #[TestWith(['calc(-19200px - 1px)'])]
    #[TestWith(['calc(.5em + 1px)'])]
    public function testTheSpacingCalculationMustFitThePixelRange(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="font-size:15px;word-spacing:'.$value.'">A B</p>');
    }

    public function testAResetClearsTheWholeCalculation(): void
    {
        $css = 'html {font-size:20px;word-spacing:calc(1ch - 10%)} p {font-size:10px;word-spacing:inherit}'
            .'#fixed {word-spacing:calc(3px + 4px) !important}';
        $html = '<style>'.$css.'</style><p>A B</p><p style="word-spacing:initial">A B</p>'
            .'<p style="word-spacing:normal">A B</p><p id="fixed" style="word-spacing:unset">A B</p>';
        self::assertEquals([11, 0, 0, 7], array_column($this->lines($html), 'wordSpacingPx'));
    }

    public function testCalculatedSpacingMatchesFixedValues(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-spacing-print.html');
        self::assertIsString($html);
        $lines = $this->lines($html);
        self::assertEquals([154, 173], array_column($lines, 'leftPx'));
        self::assertEquals([10, 11], array_column($lines, 'wordSpacingPx'));
        self::assertEquals([0, -1], array_column($lines, 'letterSpacingPx'));
        $pdf = Pdf::html($html)->output();
        self::assertSame(2, substr_count($pdf, '8.250000 Tw -0.750000 Tc'));
        self::assertSame(2, substr_count($pdf, '7.500000 Tw'));
    }

    #[TestWith(['1px * 2', 2])]
    #[TestWith(['2em / 2', 20])]
    #[TestWith(['0.5*2ch', 12])]
    #[TestWith(['2 * .5px', 1])]
    #[TestWith(['1pt * 3', 4])]
    #[TestWith(['.5 * 2.54cm', 48])]
    #[TestWith(['1px / .25', 4])]
    #[TestWith(['1px / 3 * 6', 2])]
    #[TestWith(['3*2*1ch/2/3', 12])]
    #[TestWith(['.5 * -20% / -2', 1])]
    #[TestWith(['-1 * 2px', -2])]
    #[TestWith(['-2px * -2', 4])]
    #[TestWith(['-2px / +2', -1])]
    #[TestWith(['0 * 100%', 0])]
    #[TestWith(['24px/2/3', 4])]
    #[TestWith(['12px/**/ * /**/.5', 6])]
    #[TestWith(['2 /**/ * /**/ 1ch / 3', 8])]
    #[TestWith(['2px/**// .5', 4])]
    #[TestWith(['2px / /**/.5', 4])]
    #[TestWith(['.5/**/ * 2px', 1])]
    #[TestWith(['1px + /**/.5 * 2px', 2])]
    #[TestWith(['1px -/**/ .5 * 2px', 0])]
    #[TestWith([PHP_INT_SIZE === 4 ? '0.000000001*1000000000px' : '0.000000000000000001*1000000000000000000px', 1])]
    #[TestWith([PHP_INT_MAX.' / '.PHP_INT_MAX.' * 10px', 10])]
    public function testProductsAndQuotientsResolveToWholePixels(string $expression, int $expected): void
    {
        $input = '<p style="font-size:20px;word-spacing:calc('.$expression.')">A B</p>';
        self::assertEquals($expected, $this->lines($input)[0]->wordSpacingPx);
    }

    public function testProductsTakePrecedenceOverAdditionAndSubtraction(): void
    {
        $html = '<p style="font-size:20px;word-spacing:calc(3px + 2 * 1ch - 12px/3);'
            .'letter-spacing:calc(8px - 2*3px + 10% / 2)">A B</p>';
        [$line] = $this->lines($html);
        self::assertEquals([23, 3], [$line->wordSpacingPx, $line->letterSpacingPx]);
    }

    #[TestWith(['<p style="word-spacing:calc(1px +/**/.5 * 2px)">A B</p>'])]
    #[TestWith(['<style>p {letter-spacing:calc(1px -/**/.5 * 2px)}</style><p>AB</p>'])]
    #[TestWith(['<style>@page {text-indent:calc(2px +/**/.5 * 2px)}</style>X'])]
    #[TestWith(['<style>@page {@top-left {content:"A B";word-spacing:calc(2px -/**/.5 * 2px)}}</style>X'])]
    public function testACommentCannotSeparateAnOperatorFromADecimalFactor(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    public function testTheChildInheritsTheLengthAndScalesThePercentage(): void
    {
        $input = '<style>div {font-size:20px;word-spacing:calc(.5 * 1ch + 20% / 2)} p {font-size:10px}</style>'
            .'<div>A B<p>C D</p></div>';
        self::assertEquals([8, 7], array_column($this->lines($input), 'wordSpacingPx'));
    }

    public function testCalculatedSpacingUsesTheSamePositionsAsPixelValues(): void
    {
        $path = __DIR__.'/../proof/fixtures/scaled-text-';
        $html = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($html);
        self::assertIsString($ref);
        $lines = $this->lines($html);
        self::assertSame([36, 26], array_column($lines, 'leftPx'));
        self::assertEquals([3, 4], array_column($lines, 'letterSpacingPx'));
        self::assertEquals([12, 12], array_column($lines, 'wordSpacingPx'));
        self::assertSame(Pdf::html($ref)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['1px * 1px'])]
    #[TestWith(['1px / 1px'])]
    #[TestWith(['1 / 2px'])]
    #[TestWith(['2 * 3'])]
    #[TestWith(['0 * 0'])]
    #[TestWith(['2 * 0 + 1px'])]
    #[TestWith(['1px / 0'])]
    #[TestWith(['0px / -0.0'])]
    #[TestWith(['1px / 0 * 0'])]
    #[TestWith(['0 * 1deg'])]
    #[TestWith(['0 * 1ch * 2%'])]
    #[TestWith(['1px ** 2'])]
    #[TestWith(['2 *'])]
    #[TestWith(['1px * 2 +3px'])]
    #[TestWith(['1px*2/**/+ 3px'])]
    #[TestWith(['1px*2 +/**/3px'])]
    #[TestWith(['1px +/**/.5em'])]
    #[TestWith(['1px -/**/.5em'])]
    #[TestWith(['1px * - 1'])]
    #[TestWith(['1px / 2'])]
    #[TestWith(['1px / 2 + 1px / 2'])]
    #[TestWith(['1px * 2 + .0'])]
    #[TestWith(['2 * 19200px'])]
    public function testInvalidProductsAndQuotients(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {letter-spacing:calc('.$value.')}</style>X');
    }

    #[TestWith(['1px * 1.000000000000000001'])]
    #[TestWith(['1px / 0.9999999999999999999'])]
    #[TestWith(['1px * 1000000000000000000 * 1000000000000000000'])]
    #[TestWith(['1px / 1000000000000000000 / 1000000000000000000'])]
    #[TestWith([(PHP_INT_SIZE === 4 ? '2147483648' : '9223372036854775808').' / '.PHP_INT_MAX.' * 1px'])]
    #[TestWith(['9999999999999999999999999px / 2'])]
    public function testLargeFactorsDoNotRoundToWholePixels(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="word-spacing:calc('.$value.')">A B</p>');
    }

    public function testNumbersCountTowardTheLimitOfThirtyTwoOperands(): void
    {
        $product = '2px'.str_repeat('*1', 29).' + 1px/1';
        $input = '<p style="letter-spacing:calc('.$product.')">AB</p>';
        self::assertEquals(3, $this->lines($input)[0]->letterSpacingPx);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_replace($product, $product.'*1', $input));
    }

    private function lines(string $html, Font $font = Font::Courier): array
    {
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0), $font)));

        return array_merge(...$pages);
    }
}
