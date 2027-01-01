<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextIndentTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/css-text/';

    public function testUpstreamParsingExamplesPositionBothLines(): void
    {
        $positions = [
            '10px' => [60, 50], '20%' => [70, 50], '-30px' => [20, 50], '-40%' => [10, 50],
            '10px hanging' => [50, 60], '20% each-line' => [70, 70], 'each-line 10px' => [60, 60],
            'hanging 20% each-line' => [50, 50],
            'calc(2em + 3ex)' => [147, 80], 'calc(50% + 60px)' => [240, 80],
            'calc(2em + 3ex) hanging each-line' => [80, 80], 'hanging calc(50% + 60px)' => [80, 240],
            'each-line hanging calc(2em + 3ex)' => [80, 80], 'calc(50% + 60px) each-line hanging' => [80, 80],
        ];
        foreach (['valid' => 14, 'invalid' => 7] as $kind => $count) {
            $html = file_get_contents(self::WPT.'parsing/text-indent-'.$kind.'.html');
            self::assertIsString($html);
            preg_match_all('/test_'.$kind.'_value\("text-indent", "([^"]+)"/', $html, $cases);
            self::assertCount($count, $cases[1]);
            foreach ($cases[1] as $value) {
                $css = 'text-indent:'.$value;
                if ($kind === 'valid') {
                    $box = str_contains($value, 'calc(')
                        ? 'margin-left:80px;width:200px;font:20px Times;' : 'margin-left:50px;width:100px;';
                    $input = '<p style="'.$box.$css.'">X<br>X</p>';
                    self::assertSame($positions[$value], array_column($this->lines($input), 'leftPx'), $value);
                    unset($positions[$value]);
                    continue;
                }
                try {
                    Pdf::html('<style media="screen">p {'.$css.'}</style><p>X</p>');
                    self::fail($css);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($css, $error->getMessage());
                }
            }
        }
        self::assertSame([], $positions);
    }

    public function testUpstreamEachLineAndHangingExamplesWithEightCourierColumns(): void
    {
        $html = file_get_contents(self::WPT.'text-indent/text-indent-each-line-hanging.html');
        self::assertIsString($html);
        preg_match_all('/\.(\w+) \{ text-indent: (4em[^;]*);/', $html, $rules);
        self::assertCount(4, $rules[1]);
        $styles = array_combine($rules[1], $rules[2]);
        preg_match_all('~<div class="(\w+)">(.*?)</div>~s', $html, $cases, PREG_SET_ORDER);
        self::assertCount(8, $cases);
        foreach ($cases as [, $class, $markup]) {
            $indent = str_replace('4em', '4ch', $styles[$class]);
            $input = '<html style="font-size:20px"><div style="width:8ch;text-indent:'.$indent.'">'.$markup.'</div>';
            $lines = $this->lines($input);
            preg_match_all('~<span class="indent">xxxx</span>|xxxx~', $markup, $words);
            self::assertSame(['xxxx', 'xxxx', 'xxxx'], array_column($lines, 'text'), $markup);
            $expected = array_map(static fn (string $word) => $word === 'xxxx' ? 0 : 48, $words[0]);
            self::assertSame($expected, array_column($lines, 'leftPx'), $markup);
        }
    }

    public function testUpstreamFirstFormattedLineAfterBlocksAndLineBreaks(): void
    {
        $html = file_get_contents(self::WPT.'text-indent/text-indent-length-002.html');
        self::assertIsString($html);
        preg_match_all('~<article>.*?</article>~s', $html, $articles);
        self::assertCount(5, $articles[0]);
        $starts = [[10, 0], [10, 0], [10, 10, 10], [10, 0, 10, 0, 10], [10, 10, 0, 10, 0]];
        foreach ($articles[0] as $index => $article) {
            $input = '<style>article {text-indent:10px}</style>'.$article;
            self::assertSame($starts[$index], array_column($this->lines($input), 'leftPx'), $article);
        }

        $html = file_get_contents(self::WPT.'text-indent/text-indent-each-line-after-block-level-box.html');
        self::assertIsString($html);
        preg_match_all('~<div class="container">.*</div>~', $html, $containers);
        self::assertCount(2, $containers[0]);
        foreach ($containers[0] as $markup) {
            $input = '<style>html {font-size:10px} .container {width:80px;text-indent:4em each-line}</style>'.$markup;
            self::assertSame([40, 40], array_column($this->lines($input), 'leftPx'), $markup);
        }
    }

    public function testRewrappingOnAWiderSheetPreservesTheIndentationPattern(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-indent-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order'], array_column($pages[0], 'text'));
        self::assertSame(['17 paid in full', 'Books and paper', 'Ink', 'Paid'], array_column($pages[1], 'text'));
        self::assertSame([48, 12, 12, 48, 12], array_column(array_merge(...$pages), 'leftPx'));
        $bytes = Pdf::html($html)->output();
        self::assertSame(2, substr_count($bytes, '/S /P '));
        self::assertSame(2, substr_count($bytes, '1 0 0 1 36.00 '));
    }

    public function testNarrowerSheetRecomputesHangingPercentageWithoutRestartingAWord(): void
    {
        $html = '<style>@page {size:72px 100px;margin:0} @page :first {size:120px 25px}'
            .'html {font-size:20px; text-indent:50% hanging each-line; text-transform:capitalize}</style>'
            .'<p>abcdefghijklmno<br>Order</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Abcdefghij'], array_column($pages[0], 'text'));
        self::assertSame(['klm', 'no', 'Order'], array_column($pages[1], 'text'));
        self::assertSame([0, 36, 36, 0], array_column(array_merge(...$pages), 'leftPx'));
        self::assertSame(1, substr_count(Pdf::html($html)->output(), '/S /P '));
    }

    public function testCoverCanBreakInsideTheFirstLineMeasuredOnAWiderSheet(): void
    {
        $html = '<style>@page {size:96px 25px;margin:0} @page :first {size:48px 100px}'
            .'html {font-size:20px}</style>A<div style="break-inside:avoid">B'
            .'<p style="text-indent:75% hanging">abcdefghij</p></div>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['A', 'B', 'abcd', 'e'], ['fg'], ['hi'], ['j']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([0, 0, 0, 36, 72, 72, 72], array_column(array_merge(...$pages), 'leftPx'));
    }

    #[TestWith([Font::Courier, ['Wi', 'ii Wi', 'ii Wi', 'ii'], [12, 0, 0, 0], [0, 10, 10, 0], [29, 5, 5, 23]])]
    #[TestWith([Font::TimesRoman, ['Wi ii', 'Wi ii Wi', 'ii'], [12, 0, 0], [17.44, 0, 0], [20.72, 0, 29.44]])]
    public function testWrappingAndAlignmentUseTheSpaceAfterIndentation(
        Font $font, array $text, array $left, array $spacing, array $centers,
    ): void {
        $html = '<html style="font-size:20px"><p style="width:70px;text-indent:12px;text-align:justify">Wi ii Wi ii Wi ii</p>';
        $lines = $this->lines($html, $font);
        self::assertSame($text, array_column($lines, 'text'));
        self::assertEquals($left, array_column($lines, 'leftPx'));
        self::assertEqualsWithDelta($spacing, array_column($lines, 'wordSpacingPx'), 0.000001);
        $centered = $this->lines(str_replace('justify', 'center', $html), $font);
        self::assertEqualsWithDelta($centers, array_column($centered, 'leftPx'), 0.000001);

        $bytes = Pdf::html($html, font: $font)->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $matches);
        self::assertSame('Wi ii Wi ii Wi ii', hex2bin(implode('', $matches[1])));
    }

    public function testNegativeIndentCanUseTheBlockMarginAndEndAlignmentKeepsTheRightEdge(): void
    {
        $input = '<html style="font-size:20px"><div style="width:72px;margin-left:24px;text-indent:-2ch">'
            .'<p>abcdefghijklmno</p><p style="text-align:end">X</p></div>';
        $lines = $this->lines($input);
        self::assertSame(['abcdefgh', 'ijklmn', 'o', 'X'], array_column($lines, 'text'));
        self::assertEquals([0, 24, 24, 84], array_column($lines, 'leftPx'));
        $input = '<p style="text-align:end;width:120px;text-indent:-50%">X</p>';
        self::assertSame(Pdf::html(str_replace('-50%', '20%', $input))->output(), Pdf::html($input)->output());
    }

    public function testAnInheritedPercentageUsesEachBlocksContentWidthAfterBoxSizing(): void
    {
        $input = '<style>html {text-indent:25%} body {width:200px; text-align:start}'
            .'#order {text-indent:50% !important} .paid {text-indent:0}</style>'
            .'<body>X<section style="width:120px;box-sizing:border-box;padding:0 10px">'
            .'X<p id="order" style="width:80px;text-indent:10px">X</p><p class="paid">X</p></section></body>';
        self::assertEquals([50, 35, 50, 10], array_column($this->lines($input), 'leftPx'));
    }

    public function testPreservedBreaksRestartEachLineAndHiddenContentDoesNotCount(): void
    {
        $input = '<html style="font-size:20px"><div style="white-space:pre-line;width:120px;text-indent:EACH-LINE/**/+2ch">'
            ."<p hidden>Order</p>Order 17 paid in full\n\n<span>Paid</span><br hidden> X</div>";
        $lines = $this->lines($input);
        self::assertSame(['Order 17', 'paid in', 'full', '', 'Paid X'], array_column($lines, 'text'));
        self::assertSame([24, 0, 0, 0, 24], array_column($lines, 'leftPx'));
        $input = '<div style="text-indent:10px"><p hidden>X</p>X<br><br>X</div>';
        self::assertSame([10, 0, 0], array_column($this->lines($input), 'leftPx'));
    }

    #[TestWith(['+1em', 20])]
    #[TestWith(['1.5rem', 30])]
    #[TestWith(['1lh', 30])]
    #[TestWith(['2rlh', 60])]
    #[TestWith(['2rch', 24])]
    #[TestWith(['10vw', 20])]
    #[TestWith(['10svb', 10])]
    #[TestWith(['12pt', 16])]
    #[TestWith(['-0', 0])]
    public function testRelativeLengthsUseTheRootMetricsAndFirstSheet(string $value, int $expected): void
    {
        $html = '<style>@page {size:300px 200px;margin:0} @page :first {size:200px 100px}'
            .'html {font-size:20px;line-height:30px;text-indent:'.$value.'}</style>'
            .'<p>X</p><h2 style="break-before:page">X</h2>';
        self::assertSame([$expected, $expected], array_column($this->lines($html), 'leftPx'));
    }

    public function testIndentationOnlyNeedsRoomForTheLinesThatUseIt(): void
    {
        $input = '<p style="width:60px;text-indent:100% hanging each-line">X<br>X</p>';
        self::assertSame([0, 0], array_column($this->lines($input), 'leftPx'));
        $input = '<p style="width:60px;text-indent:100%"><br>X</p>';
        self::assertSame(['', 'X'], array_column($this->lines($input), 'text'));
    }

    #[TestWith(['<div style="text-indent:2000em"></div>'])]
    #[TestWith(['<div style="text-indent:2000em"><br></div>'])]
    #[TestWith(['<div style="text-indent:2000em"><p style="text-indent:0">X</p></div>'])]
    #[TestWith(['<html style="text-indent:-2000rem"><body style="text-indent:0">X</body>'])]
    #[TestWith(['<p style="text-indent:-3000vw"></p>'])]
    #[TestWith(['<div style="width:51px;text-indent:50%"><p style="text-indent:0">X</p></div>'])]
    #[TestWith(['<div style="width:100px;text-indent:50%"><p style="width:51px"></p></div>'])]
    #[TestWith(['<div style="width:100px;text-indent:calc(1px + 50%)"><p style="width:51px"></p></div>'])]
    #[TestWith(['<div style="width:100px;text-indent:calc(1px + 50.5% - .5%)"></div>'])]
    public function testBlocksWithoutDirectTextStillRequireValidLengths(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    public function testOnlyWinningVisibleIndentsNeedValidLengthsAndOnlyTextNeedsRoom(): void
    {
        $html = '<style>div {text-indent:2000em}</style><div hidden><p>X</p></div>'
            .'<div style="text-indent:1200em"></div><div style="text-indent:-1200em"><br></div>'
            .'<div style="text-indent:-1200em"><p style="text-indent:0">X</p></div>';
        $lines = $this->lines($html);
        self::assertSame(['', 'X'], array_column($lines, 'text'));
        self::assertSame([0, 0], array_column($lines, 'leftPx'));
    }

    public function testEachEmptyChildUsesItsDestinationSheetForPercentageIndents(): void
    {
        $html = '<style>@page {size:100px 40px;margin:0} @page :first {size:51px 20px}</style>'
            .'A<div><p style="text-indent:50%"></p><p style="text-indent:100%"></p>B</div>';
        self::assertCount(2, Pdf::html($html)->papers);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html(str_replace('100px', '101px', $html));
    }

    #[TestWith(['calc(19200px + 1%)', 'calc(19200px - 1%)'])]
    #[TestWith(['calc(19200px + 1%)', 'calc(1px + 1%)'])]
    #[TestWith(['calc(1px + 1% + 0.5%)', 'calc(1px + 1% + 2%)'])]
    #[TestWith(['calc(1% / 2)', 'calc(1% * 1)'])]
    public function testEmptySiblingsValidateEveryDistinctSum(string $invalid, string $valid): void
    {
        $html = 'A<div style="width:100px;break-before:page"><p style="text-indent:'.$invalid.'"></p>'
            .'<p style="text-indent:'.$valid.'"></p>X</div>';
        self::assertCount(2, Pdf::html(str_replace($invalid, $valid, $html))->papers);
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    #[TestWith(['<p style="text-indent:100%">X</p>'])]
    #[TestWith(['<div style="text-indent:calc(19200px + 1px)"></div>'])]
    #[TestWith(['<p style="text-indent:100% hanging">X<br>X</p>'])]
    #[TestWith(['<p style="text-indent:-1px">X</p>'])]
    #[TestWith(['<p style="text-indent:-50%;width:50px;margin-left:24px">X</p>'])]
    #[TestWith(['<p style="text-indent:50%;width:51px">X</p>'])]
    #[TestWith(['<p style="text-indent:10px hanging hanging">X</p>'])]
    #[TestWith(['<p style="text-indent:each-line 1em each-line">X</p>'])]
    #[TestWith(['<p style="text-indent:1px 1px">X</p>'])]
    #[TestWith(['<p style="text-indent:- 2px">X</p>'])]
    #[TestWith(['<p style="text-indent:--2px">X</p>'])]
    #[TestWith(['<p style="text-indent:1/**/px">X</p>'])]
    #[TestWith(['<span style="text-indent:2px">X</span>'])]
    #[TestWith(['<br style="text-indent:2px">'])]
    #[TestWith(['<style>@page {text-indent:2vw}</style>'])]
    #[TestWith(['<style>@page {@top-left {text-indent:2vh}}</style>'])]
    public function testUnsupportedValuesAndOverflowFail(string $html): void
    {
        foreach (Font::cases() as $font) {
            try {
                Pdf::html($html, font: $font);
                self::fail($html);
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testTheIndentChangesWithTheWidthOfEachSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-indent-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertSame(['Order 17'], array_column($pages[0], 'text'));
        self::assertSame(['paid in full', 'Receipt', 'Books and paper', 'Ink', 'Paid'], array_column($pages[1], 'text'));
        self::assertSame([36, 12, 42, 12, 42, 12], array_column(array_merge(...$pages), 'leftPx'));
        $bytes = Pdf::html($html)->output();
        self::assertSame(1, substr_count($bytes, '1 0 0 1 27.00 '));
        self::assertSame(2, substr_count($bytes, '1 0 0 1 31.50 '));
    }

    public function testAChildKeepsTheLengthAndRecalculatesThePercentage(): void
    {
        $html = '<div style="width:200px;font-size:20px;text-indent:calc(1ch + 10%)">X'
            .'<p style="width:100px;font-size:10px">X</p></div>';
        self::assertSame([32, 22], array_column($this->lines($html), 'leftPx'));
    }

    public function testOnlyThePercentageChangesOnTheSecondSheet(): void
    {
        $html = '<style>@page {size:200px 100px;margin:0} @page :first {size:120px 25px}'
            .'html {font-size:20px;text-indent:calc(10vw + 10%) each-line}</style><p>A<br>B</p>';
        self::assertSame([24, 32], array_column($this->lines($html), 'leftPx'));
    }

    #[TestWith(['CALC(30% - 1ch)'])]
    #[TestWith(['EaCh-LiNe CaLc(30% - 1CH)'])]
    public function testTheIndentParserIgnoresCase(string $value): void
    {
        $indent = TextIndent::parse($value);
        self::assertNotNull($indent);
        $font = ComputedFont::root(['font-size' => [false, Length::parse('20px')]], Font::Courier);
        self::assertSame([24, 0], $indent->computed($font, $font)->offsets(120, true, false));
    }

    public function testCalculatedIndentsCanChangeSign(): void
    {
        $html = '<style>@page {size:104px 100px;margin:0} @page :first {size:224px 25px}'
            .'html {font-size:20px} p {margin-left:24px;text-indent:calc(20% - 20px) each-line}</style>'
            .'<p>Order<br>ABCDEFG</p>';
        $lines = $this->lines($html);
        self::assertSame(['Order', 'ABCDEFG'], array_column($lines, 'text'));
        self::assertSame([44, 20], array_column($lines, 'leftPx'));
    }

    public function testAForcedBreakRestartsACalculatedIndent(): void
    {
        $html = '<p style="width:120px;font-size:20px;text-indent:each-line/**/CALC(30% /**/- 1ch)">'
            .'Order 17 paid<br>Receipt</p>';
        $lines = $this->lines($html);
        self::assertSame(['Order 17', 'paid', 'Receipt'], array_column($lines, 'text'));
        self::assertSame([24, 0, 24], array_column($lines, 'leftPx'));
    }

    #[TestWith(['calc(1em/**/+ 2px)'])]
    #[TestWith(['calc(1em -/**/2px)'])]
    #[TestWith(['calc(1px +/**/.5em)'])]
    #[TestWith(['calc(1px -/**/.5em)'])]
    #[TestWith(['calc(10% + .00)'])]
    #[TestWith(['calc(10% + 0)'])]
    #[TestWith(['calc(10% + 1px)hanging'])]
    #[TestWith(['each-line calc(10% + 1px) each-line'])]
    #[TestWith(['calc(10% + 1px) calc(2em)'])]
    #[TestWith(['calc(20% + 1px'])]
    #[TestWith(['calc(1px + (10% - 2px))'])]
    public function testInvalidIndentCalculations(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {text-indent:'.$value.'}</style>X');
    }

    private function lines(string $html, Font $font = Font::Courier): array
    {
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(marginPx: 0), $font)));

        return array_merge(...$pages);
    }
}
