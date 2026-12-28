<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\LengthScale;
use PocketArc\Galley\Css\MediaMatch;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MediaRangeTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/mediaqueries/';

    public function testReusedMetricPaperMatchesItsPhysicalDimensions(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-size-011-print.html');
        self::assertIsString($html);
        $papers = Pdf::html($html)->papers;
        self::assertCount(14, $papers);
        $sizes = [[148, 210], [210, 297], [297, 420], [176, 250], [250, 353], [182, 257], [257, 364]];
        foreach ($papers as $index => $paper) {
            [$short, $long] = $sizes[intdiv($index, 2)];
            [$w, $h] = $index % 2 === 0 ? [$short, $long] : [$long, $short];
            $this->assertMatchesPaper("(width:{$w}mm) and (height:{$h}mm) and (aspect-ratio:$w/$h)", $paper, true);
            $this->assertMatchesPaper("(device-width:{$w}mm) and (device-height:{$h}mm) and (device-aspect-ratio:$w/$h)", $paper, true);
            $this->assertMatchesPaper("(width:{$paper->widthPx}px) or (height:{$paper->heightPx}px)", $paper, false);
            self::assertEquals($paper, Pdf::html('X', $paper)->paper);
        }
    }

    public function testA4MediaQueriesMatchTheOrderReference(): void
    {
        $base = __DIR__.'/../proof/fixtures/a4/a4-order-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = Pdf::html('<style>@page{size:A4;margin:0}</style>')->paper;
        $pdf = Pdf::html($html, $paper);
        self::assertSame([559, 794, 38], [$pdf->paper->widthPx, $pdf->paper->heightPx, $pdf->paper->marginPx]);
        self::assertSame(Pdf::html($reference, $paper)->output(), $pdf->output());
        self::assertStringContainsString('<'.bin2hex('Order 17').'> Tj', $pdf->output());
        self::assertStringContainsString('347.55 556.50 Tm <'.bin2hex('Apples').'> Tj', $pdf->output());
    }

    #[TestWith(['(width:210mm) and (height:29.7cm)', true])]
    #[TestWith(['(793.7px < width < 793.71px)', true])]
    #[TestWith(['(device-height < 1123px)', true])]
    #[TestWith(['(width:794px) or (height:1123px)', false])]
    #[TestWith(['(device-aspect-ratio:calc(70/99))', true])]
    #[TestWith(['(aspect-ratio:794/1123)', false])]
    #[TestWith(['(aspect-ratio > 794/1123)', true])]
    public function testTheSameLayoutGridCanGiveDifferentMediaQueryResults(string $query, bool $metric): void
    {
        $paper = Pdf::html('<style>@page{size:calc(3 * 70mm) 297mm;margin:0}</style>')->paper;
        $this->assertMatchesPaper($query, $paper, $metric);
        $this->assertMatchesPaper($query, new Paper(794, 1123, 0), !$metric);
    }

    public function testOrientationUsesTheLongerPhysicalEdge(): void
    {
        $paper = Pdf::html('<style>@page{size:calc(100.25px) calc(99.75px);margin:0}</style>')->paper;
        self::assertSame([100, 100], [$paper->widthPx, $paper->heightPx]);
        $this->assertMatchesPaper('(orientation:landscape) and (aspect-ratio:401/399)', $paper, true);
        $this->assertMatchesPaper('(orientation:portrait)', $paper, false);
        $portrait = Pdf::html('<style>@page{size:portrait}</style>X', $paper)->paper;
        $this->assertMatchesPaper('(orientation:portrait) and (aspect-ratio:399/401)', $portrait, true);
        self::assertSame([74.8125, 75.1875], [$portrait->widthPt, $portrait->heightPt]);
        self::assertEquals($paper, Pdf::html('<style>@page{size:landscape}</style>X', $portrait)->paper);
    }

    public function testMediaQueriesUseTheOriginalPaperBeforePageRulesAndRotation(): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:0;page-orientation:rotate-right}</style>X')->paper;
        $html = '<style>@page{size:landscape}@media (width:210mm) and (orientation:portrait)'
            .'{@page{size:letter !important;margin:10mm}}</style>X';
        $landscape = Pdf::html($html, $paper)->paper;
        self::assertSame([1123, 794, 38], [$landscape->widthPx, $landscape->heightPx, $landscape->marginPx]);
        $this->assertMatchesPaper('(width:297mm) and (height:210mm) and (orientation:landscape)', $landscape, true);
    }

    public function testPageLimitsReplaceOnlyTheAffectedPhysicalDimension(): void
    {
        $paper = Pdf::html('<style>@page{size:A4;margin:0;max-width:300px}</style>X')->paper;
        $this->assertMatchesPaper('(width:300px) and (height:297mm)', $paper, true);
        $this->assertMatchesPaper('(width:210mm) or (height:1123px)', $paper, false);
    }

    public function testPointDimensionsSetTheMediaQuerySize(): void
    {
        $paper = new Paper(399, 267, 0, widthPt: 299, heightPt: 200);
        $this->assertMatchesPaper('(width:299pt) and (height:200pt) and (aspect-ratio:299/200)', $paper, true);
        $this->assertMatchesPaper('(width:399px) or (height:267px)', $paper, false);
        self::assertEquals($paper, Pdf::html('X', $paper)->paper);
    }

    #[TestWith([100, 0, 1])]
    #[TestWith([100, 1, -1])]
    #[TestWith([100, 1, 0])]
    #[TestWith([-100, 1, 1])]
    #[TestWith([201, 2, 1])]
    #[TestWith([9949, 100, 1])]
    public function testInvalidExactDimensionsAreRejected(int $numerator, int $denominator, int $sign): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(100, 100, 0, exactWidthPx: new LengthScale($numerator, $denominator, $sign));
    }

    public function testConflictingPhysicalDimensionsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Paper(100, 100, 0, heightPt: 75, exactHeightPx: new LengthScale(100));
    }

    public function testAspectRatiosKeepLargeFractionalProductsExact(): void
    {
        $html = '<style>@page{size:calc(100.0000000000000001px) calc(100.0000000000000002px);margin:0}</style>X';
        $paper = Pdf::html($html)->paper;
        self::assertSame([75.0, 75.0], [$paper->widthPt, $paper->heightPt]);
        $this->assertMatchesPaper('(aspect-ratio:1000000000000000001/1000000000000000002)', $paper, true);
        $this->assertMatchesPaper('(aspect-ratio:1) or (width:100px)', $paper, false);
        $this->assertMatchesPaper('(width:100.0000000000000001px) and (aspect-ratio < 1)', $paper, true);
    }

    public function testUpstreamWidthAndHeightComparisons(): void
    {
        $html = file_get_contents(self::WPT.'test_media_queries.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/var width_val = (\d+);.*?var height_val = (\d+);/s', $html, $size));
        $paper = new Paper(intval($size[1]), intval($size[2]), 0);
        self::assertSame(1, preg_match('/var value = features\[feature\];(.*?)iframe_style\.width = "0";/s', $html, $group));
        preg_match_all('/should_(not_)?apply\("(.*?)"\);/', $group[1], $cases, PREG_SET_ORDER);
        self::assertCount(44, $cases);
        $features = [
            'width' => $paper->widthPx, 'height' => $paper->heightPx,
            'device-width' => $paper->widthPx, 'device-height' => $paper->heightPx,
        ];
        foreach ($features as $feature => $value) {
            foreach ($cases as [, $not, $expression]) {
                $query = strtr($expression, [
                    '" + feature + "' => $feature,
                    '${value}' => $value,
                    '${value + 1}' => $value + 1,
                    '${value - 1}' => $value - 1,
                    '${Math.ceil(value/em_size) + 1}' => intdiv($value + 15, 16) + 1,
                    '${Math.floor(value/em_size) - 1}' => intdiv($value, 16) - 1,
                ]);
                $this->assertMatchesPaper($query, $paper, $not === '');
                $escaped = strtr($query, ['px' => '\70 x', 'em' => '\65 m']);
                self::assertNotSame($query, $escaped);
                $this->assertMatchesPaper($escaped, $paper, $not === '');
            }
        }
    }

    #[TestWith(['(resolution > 1\78 )'])]
    #[TestWith(['(resolution > 1d\70 cm)'])]
    #[TestWith(['(resolution > 1d\70 px)'])]
    #[TestWith(['(resolution > 9.6e1\64 pi)'])]
    #[TestWith(['(width = 5\69 n)'])]
    #[TestWith(['(width > calc(4\69 n + 1\70 x))'])]
    public function testEscapedMediaUnitsKeepTheOriginalSheetSize(string $query): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), true);
    }

    public function testUpstreamAspectRatiosAndEquivalentFractions(): void
    {
        $html = file_get_contents(self::WPT.'test_media_queries.html');
        self::assertIsString($html);
        preg_match_all('/should_(not_)?apply\("(\((?:min-|max-)?aspect-ratio[^"]*\))"\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount(23, $cases);
        $paper = new Paper(236, 320, 0);
        foreach ($cases as [, $not, $query]) {
            $this->assertMatchesPaper($query, $paper, $not === '');
        }
    }

    public function testUpstreamDeviceAspectRatios(): void
    {
        $html = file_get_contents(self::WPT.'test_media_queries.html');
        self::assertIsString($html);
        preg_match_all('/should_(not_)?apply\("([^"]*\((?:min-|max-)?device-aspect-ratio[^"]*\))"\);/',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount(16, $cases);
        $paper = new Paper(480, 288, 48);
        $ratios = [
            '${real_dar}' => '480/288',
            '${high_dar_1}' => '481/288',
            '${high_dar_2}' => '480/287',
            '${low_dar_1}' => '479/288',
            '${low_dar_2}' => '480/289',
        ];
        foreach ($cases as [, $not, $query]) {
            $this->assertMatchesPaper(strtr($query, $ratios), $paper, $not === '');
        }
    }

    public function testDeviceRatioSyntax(): void
    {
        $html = file_get_contents(self::WPT.'test_media_queries.html');
        self::assertIsString($html);
        $start = strstr($html, 'features = [ "max-aspect-ratio", "device-aspect-ratio" ]');
        self::assertIsString($start);
        $block = strstr($start, 'var is_monochrome', true);
        self::assertIsString($block);
        preg_match_all('/expression_should_be_(known|unknown)\(feature \+ "([^"]+)"\);/', $block, $cases, PREG_SET_ORDER);
        self::assertCount(18, $cases);
        foreach ($cases as [, $expected, $value]) {
            $query = '(device-aspect-ratio'.stripcslashes($value).')';
            try {
                MediaMatch::evaluate($query, new Paper());
                self::assertSame('known', $expected, $query);
            } catch (InvalidArgumentException) {
                self::assertSame('unknown', $expected, $query);
            }
        }
    }

    #[TestWith(['(device-width: 5in)'])]
    #[TestWith(['(min-device-height: 3in)'])]
    #[TestWith(['(1 < device-aspect-ratio < 2)'])]
    #[TestWith(['not (device-height > 3in)'])]
    #[TestWith(['(color) or (device-width: 1px)'])]
    public function testDeviceQueriesKeepTheOriginalPaperSize(string $query): void
    {
        $paper = new Paper(480, 288, 48);
        $rule = '@page {size: 6in !important; margin: 12px}';
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($query, $paper));
        $subject = '<style media="'.$query.'">@media print {'.$rule.'}</style>X';
        self::assertEquals(new Paper(480, 288, 12), Pdf::html($subject, $paper)->paper);
        $independent = '<style>@media '.$query.', print {'.$rule.'}</style>X';
        self::assertEquals(new Paper(576, 576, 12), Pdf::html($independent, $paper)->paper);
    }


    #[TestWith(['001', true])]
    #[TestWith(['002', false])]
    #[TestWith(['003', true])]
    #[TestWith(['004', true])]
    #[TestWith(['005', true])]
    #[TestWith(['006', true])]
    #[TestWith(['002', true, 'device-'])]
    #[TestWith(['003', true, 'device-'])]
    #[TestWith(['004', false, 'device-'])]
    #[TestWith(['006', false, 'device-'])]
    public function testUpstreamStylesWithThePrintMediaType(string $case, bool $matches, string $prefix = ''): void
    {
        $html = file_get_contents(self::WPT.$prefix.'aspect-ratio-'.$case.'.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('~<style>(.*?)</style>~s', $html, $style));
        self::assertSame(1, preg_match('/@media screen and (\(.*?\))/', $style[1], $query));
        $paper = new Paper(800, 600, 0);
        $this->assertMatchesPaper($query[1], $paper, $matches);
        $input = '<style>'.str_replace('@media screen', '@media print', $style[1]).'</style><div></div>';
        $output = Pdf::html($input, $paper)->output();
        self::assertStringContainsString('0.000000 0.501961 0.000000 rg', $output);
        self::assertStringNotContainsString('1.000000 0.000000 0.000000 rg', $output);
    }

    #[TestWith(['(width) and (height) and (aspect-ratio) and (orientation)', true])]
    #[TestWith(['(480px=width)', true])]
    #[TestWith(['(device-width) and (device-height) and (device-aspect-ratio)', true])]
    #[TestWith(['(DEVICE-WIDTH: 5in) and (device-height = 3in)', true])]
    #[TestWith(['(device-width: 384px) or (device-height: 192px)', false])]
    #[TestWith(['(480px = device-width) and (calc(20em - 32px) <= device-height)', true])]
    #[TestWith(['(479.9999px < device-width < 480.0001px)', true])]
    #[TestWith(['(290px > device-height >= 288px)', true])]
    #[TestWith(['(1.6666666666666666666666 < device-aspect-ratio < 1.6666666666666666666667)', true])]
    #[TestWith(['(device-aspect-ratio: calc(10 / 2) / min(4, 3))', true])]
    #[TestWith(['(width > -1px) and (max-height:+3in)', true])]
    #[TestWith(['(min-height:-100px) and (min-width:-100px)', true])]
    #[TestWith(['(width:-480px)', false])]
    #[TestWith(['(max-height:-0)', false])]
    #[TestWith(['(30em <= width < 481px)', true])]
    #[TestWith(['(5in > width >= 400px)', false])]
    #[TestWith(['(height<3in)', false])]
    #[TestWith(['(300px>height>287px)', true])]
    #[TestWith(['(288px >/**/= HEIGHT > 0)', true])]
    #[TestWith(['(1 < aspect-ratio < 2)', true])]
    #[TestWith(['(1.5 <= aspect-ratio </**/= 05.00 / 03.000)', true])]
    #[TestWith(['(aspect-ratio = 1.6666666666666666666667)', false])]
    #[TestWith(['(1.6666666666666666666666 < aspect-ratio < 1.6666666666666666666667)', true])]
    #[TestWith(['(ASPECT-RATIO = +.50/**//**/ / .30)', true])]
    #[TestWith(['(aspect-ratio >= 0 / 1)', true])]
    #[TestWith(['(0/0 > aspect-ratio > 0)', true])]
    #[TestWith(['(aspect-ratio > 10/0)', false])]
    #[TestWith(['(aspect-ratio:0/0)', false])]
    #[TestWith(['(aspect-ratio:-0.0 / 01)', false])]
    #[TestWith(['not print and (3/2 <= aspect-ratio < 5/3)', true])]
    #[TestWith(['only screen and (width >= 5in), (4in <= width < 5in)', false])]
    public function testTheLimitsUseTheWholePaper(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), $matches);
    }

    #[TestWith(['(width:100vw)', true])]
    #[TestWith(['(width:100vi)', true])]
    #[TestWith(['(width:100vmax)', true])]
    #[TestWith(['(width:100svw)', true])]
    #[TestWith(['(width:100svi)', true])]
    #[TestWith(['(width:100svmax)', true])]
    #[TestWith(['(width:100lvw)', true])]
    #[TestWith(['(width:100lvi)', true])]
    #[TestWith(['(width:100lvmax)', true])]
    #[TestWith(['(width:100dvw)', true])]
    #[TestWith(['(width:100dvi)', true])]
    #[TestWith(['(width:100dvmax)', true])]
    #[TestWith(['(height:100vh)', true])]
    #[TestWith(['(height:100vb)', true])]
    #[TestWith(['(height:100vmin)', true])]
    #[TestWith(['(height:100svh)', true])]
    #[TestWith(['(height:100svb)', true])]
    #[TestWith(['(height:100svmin)', true])]
    #[TestWith(['(height:100lvh)', true])]
    #[TestWith(['(height:100lvb)', true])]
    #[TestWith(['(height:100lvmin)', true])]
    #[TestWith(['(height:100dvh)', true])]
    #[TestWith(['(height:100dvb)', true])]
    #[TestWith(['(height:100dvmin)', true])]
    #[TestWith(['(width:90vw)', false])]
    #[TestWith(['(height:90vh)', false])]
    #[TestWith(['(width:100cqw)', true])]
    #[TestWith(['(width:100cqi)', true])]
    #[TestWith(['(width:100cqmax)', true])]
    #[TestWith(['(height:100cqh)', true])]
    #[TestWith(['(height:100cqb)', true])]
    #[TestWith(['(height:100cqmin)', true])]
    #[TestWith(['(width:90cqw)', false])]
    #[TestWith(['(height:90cqh)', false])]
    public function testViewportAndContainerUnitQueriesMatchWptResults(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(200, 100, 0), $matches);
    }

    #[TestWith(['(width:100vw)', false])]
    #[TestWith(['(height:100cqb)', false])]
    #[TestWith(['(width:calc(100vw + 96px))', true])]
    #[TestWith(['(125cqi = device-width)', true])]
    #[TestWith(['(device-width > 50vw)', true])]
    #[TestWith(['(height > 1vw)', true])]
    #[TestWith(['(min-height:150dvb) and (width <= 250svmin)', true])]
    #[TestWith(['(height:min(1em, 1vw))', false])]
    #[TestWith(['(calc(99.9999vi + 96px) < width < calc(100.0001vi + 96px))', true])]
    #[TestWith(['(height:clamp(100vh, 75vmax, 100vw))', true])]
    #[TestWith(['(width:calc(100cqw + 50cqh))', true])]
    #[TestWith(['(height:calc(1e2V\42  + 6em))', true])]
    #[TestWith(['(aspect-ratio:calc(1vw / 1vh))', false])]
    #[TestWith(['(aspect-ratio:calc((100vw + 96px) / (100vh + 96px)))', true])]
    public function testViewportUnitsUseThePrintableAreaOfTheInputPaper(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), $matches);
    }

    public function testMediaQueriesPreserveFractionalViewportDimensions(): void
    {
        $paper = new Paper(100, 100, 5, paddingLeftPx: 2, borderTopPx: 2,
            exactWidthPx: new LengthScale(401, 4), exactHeightPx: new LengthScale(399, 4));
        $this->assertMatchesPaper('(width:calc(100vmax + 12px)) and (height:calc(100vmin + 12px))', $paper, true);
        $this->assertMatchesPaper('(width:calc(100cqmin + 12px)) or (height:calc(100cqmax + 12px))', $paper, false);
        $this->assertMatchesPaper('(100vh < width < 114vw) and (height < calc(100vw + 12px))', $paper, true);
        $a4 = Pdf::html('<style>@page {size:A4;margin:0}</style>X')->paper;
        $this->assertMatchesPaper('(width:100vw) and (height:100vh) and (aspect-ratio:calc(1vi / 1vb))', $a4, true);
        $precise = new Paper(50, 50, 0, exactWidthPx: new LengthScale(5_000_000_000_000_000_001, 100_000_000_000_000_000));
        $this->assertMatchesPaper('(50px < width <= 100vw) and (height < 100vw)', $precise, true);
        $this->assertMatchesPaper('(width > 1e-18vw) and (height > 1e-17vh)', new Paper(200, 100, 0), true);
    }

    #[TestWith(['(color:calc(4 * 1vw / 1vh))'])]
    #[TestWith(['(monochrome:sign(100cqi - 384px))'])]
    #[TestWith(['(grid:sign(50vw - 100vh))'])]
    #[TestWith(['(resolution > calc(1dpi * (1vi / 1vb)))'])]
    #[TestWith(['(color-index:sign(min(10rem, 25vmax) - 1in))'])]
    #[TestWith(['not (monochrome:sign(1vw))'])]
    public function testQueriesWithViewportUnitsInCalculationsDependOnPaperSize(string $query): void
    {
        $paper = new Paper(480, 288, 48);
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($query, $paper));
        $html = '<style media="'.$query.'">@page {size:4in !important;margin:12px}</style>X';
        self::assertEquals(new Paper(480, 288, 12), Pdf::html($html, $paper)->paper);
    }

    public function testViewportCalculationsUseTheInitialFontAndPaperDimensions(): void
    {
        $input = '<style>html {font:40px/50px Helvetica} @page {size:240px 120px;margin:0}'
            .'@media (width:calc(100vw + 6em)) and (height:calc(100vh + 4lh + 1rem)) {'
            .'@page {margin:12px} p {color:navy} }</style><p>A</p>';
        $fixed = '<style>html {font:40px/50px Helvetica} @page {size:240px 120px;margin:12px}'
            .'p {color:navy}</style><p>A</p>';
        $paper = new Paper(480, 288, 48);
        self::assertSame(Pdf::html($fixed, $paper)->output(), Pdf::html($input, $paper)->output());
    }

    public function testGalleyIgnoresPageSizeInGroupedQueriesWithViewportUnits(): void
    {
        $paper = new Paper(480, 288, 48);
        $query = '(color) or (grid:sign(1vw))';
        $rule = '@page {size:4in;margin:12px}';
        $group = '<style>@media '.$query.' {@media print {'.$rule.'}}</style>X';
        self::assertEquals(new Paper(480, 288, 12), Pdf::html($group, $paper)->paper);
        $list = '<style>@media '.$query.', print {'.$rule.'}</style>X';
        self::assertEquals(new Paper(384, 384, 12), Pdf::html($list, $paper)->paper);
    }

    public function testCalculatedMediaLengthsUseTheOriginalSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-calculations-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/media-calculations-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = new Paper(480, 288, 48);
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(240, 120, 0, 12, 24, 12, 24)], $pdf->papers);
        self::assertSame(Pdf::html($reference, $paper)->output(), $pdf->output());
    }

    public function testUpstreamCalculatedWidthQueries(): void
    {
        $paper = new Paper(480, 288, 48);
        foreach (range(1, 7) as $case) {
            $html = file_get_contents(self::WPT.'mq-calc-00'.$case.'.html');
            self::assertIsString($html);
            self::assertSame(1, preg_match('/@media\s+([^{]+)\{/', $html, $query));
            $this->assertMatchesPaper(trim($query[1]), $paper, $case !== 6);
        }
    }

    public function testCalculatedLimitsUseTheInitialFont(): void
    {
        $input = '<style>html {font: 40px/50px Helvetica}'
            .'@media (width > calc(470px + 1ch)) and (height = calc(14rlh + .5em)) { @page {margin:1px} }</style>X';
        $paper = new Paper(479, 288, 0);
        self::assertSame(0, Pdf::html($input, $paper)->paper->marginPx);
        self::assertSame(1, Pdf::html($input, $paper, Font::TimesRoman)->paper->marginPx);
    }

    #[TestWith(['(width:4.8e2px) and (height:3E+0in)', true])]
    #[TestWith(['(0e999 < width < 4.800000000000000001e2px)', true])]
    #[TestWith(['(width <= 4.799999999999999999e2px)', false])]
    #[TestWith(['(height = calc(1.8e1em))', true])]
    #[TestWith(['(height = calc(3e0in - 1e-12px))', false])]
    #[TestWith(['(height > .01in)', true])]
    #[TestWith(['(height: .01in)', false])]
    #[TestWith(['(479.9999999999999999px < width < 480.0000000000000001px)', true])]
    #[TestWith(['(width = calc(480px + .0000000000000001px))', false])]
    #[TestWith(['(min-width:calc(30em + 1px / 3))', false])]
    #[TestWith(['(max-height: calc(3in - .1px))', false])]
    #[TestWith(['(calc(1in / 3 * 15) = width)', true])]
    #[TestWith(['(480.1px > width >= MAX(12.7cm, 4in))', true])]
    #[TestWith(['(width:calc(479.5px + mod(3.5px, 1px)))', true])]
    #[TestWith(['(height:round(up, 287.1px, 1px))', true])]
    #[TestWith(['(width < abs(-480.5px)) and (height <= calc(18rem))', true])]
    #[TestWith(['not ((width < min(480px, max(32rem, 1px))) or (height > 3in))', true])]
    #[TestWith(['(width = calc(1px /**/+ 479px))', true])]
    #[TestWith(['(width = calc(481px -/**/ 1px))', true])]
    public function testMediaRangesKeepFractionalPixels(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), $matches);
    }

    #[TestWith(['1e-999999px'])]
    #[TestWith(['1e+px'])]
    #[TestWith(['1e2'])]
    #[TestWith(['calc(1px + 0%)'])]
    #[TestWith(['min(1em, 1vvw)'])]
    #[TestWith(['calc(100vh + 1%)'])]
    #[TestWith(['calc(1vw / (1vh - 1vh) * 1px)'])]
    #[TestWith(['calc(99999cqmax)'])]
    #[TestWith(['calc(1px + 1)'])]
    #[TestWith(['calc(0)'])]
    #[TestWith(['(480px)'])]
    #[TestWith(['2 * 240px'])]
    #[TestWith(['480px / 1'])]
    #[TestWith(['calc(1px / 0)'])]
    #[TestWith(['calc(1px / 1px)'])]
    #[TestWith(['calc(5in) * 1'])]
    #[TestWith(['calc(19200px + .01px)'])]
    #[TestWith(['-19200.1px'])]
    #[TestWith(['calc(1px + )'])]
    #[TestWith(['max(1px,)'])]
    #[TestWith(['round(2px, 0px)'])]
    public function testInvalidCalculationsFailEvenInInactiveQueries(string $length): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media print, screen and (1000px < width < '.$length.') {}</style>X');
    }

    public function testFunctionCommasKeepThePageSizeRestriction(): void
    {
        $paper = new Paper(480, 288, 48);
        $query = '(width = clamp(2in, 5in, 8in))';
        $rule = '@page {size: 4in; margin: 10px}';
        self::assertEquals(new Paper(480, 288, 10), Pdf::html('<style>@media screen, '.$query.' {'.$rule.'}</style>X', $paper)->paper);
        self::assertEquals(new Paper(384, 384, 10), Pdf::html('<style media="'.$query.', print">'.$rule.'</style>X', $paper)->paper);
    }

    public function testDeepConditionsCanContainCalculations(): void
    {
        $query = str_repeat('(not ', 10000).'(width <= max(5in, 2em))'.str_repeat(')', 10000);
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($query, new Paper(480, 288, 0)));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCalculatedLimitsRespectTheParserBounds(bool $depth): void
    {
        $paper = new Paper(480, 288, 0);
        $limit = static fn (int $count) => $depth ? str_repeat('calc(', $count).'1px'.str_repeat(')', $count)
            : 'calc('.implode(' + ', array_fill(0, $count, '1px')).')';
        $this->assertMatchesPaper('(width > '.$limit(32).')', $paper, true);
        $this->expectException(InvalidArgumentException::class);
        MediaMatch::evaluate('(width > '.$limit(33).')', $paper);
    }

    #[TestWith(['<style media="(width > calc(1px/**/+ 1px))"></style>'])]
    #[TestWith(['<style>@media (width > calc(1px/**/+ 1px)) {}</style>'])]
    #[TestWith(['<style media="(width > calc(1px -/**/1px))"></style>'])]
    #[TestWith(['<style>@media (width > calc(1px -/**/1px)) {}</style>'])]
    public function testCommentsDoNotReplaceRequiredSpaces(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($style.'X');
    }

    public function testUpstreamCalculatedMinimumAspectRatio(): void
    {
        $html = file_get_contents(self::WPT.'mq-calc-008.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/@media screen and ([^{]+)\{/', $html, $query));
        foreach ([78, 79, 80] as $height) {
            $this->assertMatchesPaper(trim($query[1]), new Paper(59, $height, 0), $height <= 79);
        }
    }

    public function testCalculatedRatiosCompareTheOriginalSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-ratios-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/media-ratios-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = new Paper(480, 288, 48);
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(240, 120, 0, 12, 24, 12, 24)], $pdf->papers);
        self::assertSame(Pdf::html($reference, $paper)->output(), $pdf->output());
    }

    #[TestWith(['(aspect-ratio:calc(5/3))', true])]
    #[TestWith(['(min-aspect-ratio: calc(16 / 9))', false])]
    #[TestWith(['(max-aspect-ratio: calc(1 + 2 / 3))', true])]
    #[TestWith(['(calc(10 / 2) / min(3, 7) = aspect-ratio)', true])]
    #[TestWith(['(calc(1 / 3) / .2 = aspect-ratio)', true])]
    #[TestWith(['(aspect-ratio: .5 / calc(3 / 10))', true])]
    #[TestWith(['(calc(4 / 3) < aspect-ratio <= calc(10) / calc(12 / 2))', true])]
    #[TestWith(['(MAX(8, 16) / 9 > aspect-ratio >= 5 / round(3.2))', true])]
    #[TestWith(['screen, (aspect-ratio: clamp(4, 5, 6) / abs(-3))', true])]
    #[TestWith(['(aspect-ratio = calc(-2 + 7) / 3)', true])]
    #[TestWith(['(aspect-ratio > calc(0))', true])]
    #[TestWith(['(aspect-ratio < 1 / calc(2 - 3))', true])]
    #[TestWith(['(aspect-ratio > calc(1) / calc(0))', false])]
    #[TestWith(['(aspect-ratio < calc(0) / 0)', true])]
    #[TestWith(['(aspect-ratio > calc(2 - 3) / 1)', true])]
    #[TestWith(['(aspect-ratio = calc(1.6666666666666667))', false])]
    #[TestWith(['(aspect-ratio < calc(1.6666666666666667))', true])]
    #[TestWith(['(aspect-ratio:calc(10/**//2)/**//**/ / 3)', true])]
    public function testCalculatedAspectRatios(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), $matches);
    }

    #[TestWith(['(aspect-ratio: 4.8e2 / 2.88e2)', true])]
    #[TestWith(['(+.5E+01 / 30e-1 = aspect-ratio)', true])]
    #[TestWith(['(aspect-ratio: 5e0 / 3E-000)', true])]
    #[TestWith(['(1e0 < aspect-ratio < 2E+0)', true])]
    #[TestWith(['(min-aspect-ratio: 5e-1 / calc(3 / 10))', true])]
    #[TestWith(['(max-aspect-ratio: calc(1 / 3) / 2e-1)', true])]
    #[TestWith(['(aspect-ratio: 50e-1/**/ / /**/3)', true])]
    #[TestWith(['(aspect-ratio = 1.6666666666666667e0)', false])]
    #[TestWith(['(16666666666666666e-16 < aspect-ratio < 16666666666666667e-16)', true])]
    #[TestWith(['(aspect-ratio < 1e-999 / -0e-12)', true])]
    #[TestWith(['(aspect-ratio > -0e100 / 1e-999)', true])]
    #[TestWith(['(aspect-ratio < 0e-999 / -0e+99)', true])]
    #[TestWith(['(aspect-ratio < 1e-999)', false])]
    #[TestWith(['(aspect-ratio > 1e999)', false])]
    #[TestWith(['(aspect-ratio: 5e-999 / 30e-1000)', true])]
    #[TestWith(['(aspect-ratio: 50e999 / 3e1000)', true])]
    public function testAspectRatiosAcceptScientificNotation(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, new Paper(480, 288, 48), $matches);
    }

    public function testAdjacentExponentsRemainDistinctBeyondTheIntegerRange(): void
    {
        $high = '1'.str_repeat('0', 10000);
        $low = str_repeat('9', 10000);
        $paper = new Paper(480, 288, 0);
        $this->assertMatchesPaper("(aspect-ratio = 50e{$low} / 3e{$high})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio = 5e-{$low} / 30e-{$high})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > 5e{$low} / 3e{$high})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < 5e-{$low} / 3e-{$high})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < 5e{$low} / 3e-{$high})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > 5e-{$low} / 3e{$high})", $paper, true);
    }

    public function testExponentShiftsPreserveTheLastSignificantDigit(): void
    {
        $zeros = str_repeat('0', 10000);
        $paper = new Paper(480, 288, 0);
        $this->assertMatchesPaper("(aspect-ratio = .{$zeros}5e10001 / 3)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < 5{$zeros}1e-10001 / 3)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > 5 / 3{$zeros}1e-10001)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio = 50e-{$zeros}1 / calc(3))", $paper, true);
    }

    public function testLongDecimalsRetainPrecisionBesideCalculations(): void
    {
        $zeros = str_repeat('0', 10000);
        $paper = new Paper(480, 288, 0);
        $this->assertMatchesPaper("(aspect-ratio = calc(1/3) / .2{$zeros})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > calc(1/3) / .2{$zeros}1)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < .5{$zeros}1 / calc(3/10))", $paper, true);
    }

    public function testCalculatedRatiosKeepLargeDenominatorsExact(): void
    {
        $paper = new Paper(480, 288, 0);
        $divisor = PHP_INT_MAX;
        $bottom = "calc(5534023222112865483 / {$divisor})";
        $this->assertMatchesPaper("(aspect-ratio = calc(9223372036854775805 / {$divisor}) / {$bottom})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < calc(9223372036854775806 / {$divisor}) / {$bottom})", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > calc(9223372036854775804 / {$divisor}) / {$bottom})", $paper, true);
    }

    #[TestWith(['calc(1 / 0)'])]
    #[TestWith(['calc(1px)'])]
    #[TestWith(['1e'])]
    #[TestWith(['1e-'])]
    #[TestWith(['1.e2 / 3'])]
    #[TestWith(['2e+ / 3'])]
    #[TestWith(['2e--1'])]
    #[TestWith(['2e+-1'])]
    #[TestWith(['2e3e4'])]
    #[TestWith(['2e+1.2'])]
    #[TestWith(['2e 3'])]
    #[TestWith(['2e/**/3'])]
    #[TestWith(['2/**/e3'])]
    #[TestWith(['2e+/**/3'])]
    #[TestWith(['1 / 3e-2px'])]
    #[TestWith(['-5e-999 / 3'])]
    #[TestWith(['0 / -3e999'])]
    #[TestWith(['5e1 / 3e+'])]
    #[TestWith(['calc(1) / 1%'])]
    #[TestWith(['min(1, 2) / calc(1em)'])]
    #[TestWith(['calc(5) / -3'])]
    #[TestWith(['-1 / calc(2)'])]
    #[TestWith(['calc(2) /'])]
    #[TestWith(['/ calc(3)'])]
    #[TestWith(['calc(2) / 3 / 4'])]
    #[TestWith(['calc(1 + 2) 3'])]
    #[TestWith(['calc(2/**/+ 3) / 3'])]
    #[TestWith(['calc() / 0'])]
    #[TestWith(['0 / min(1,)'])]
    #[TestWith(['calc(2 / 3'])]
    public function testInvalidRatiosFailEvenInInactiveQueries(string $ratio): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="print, screen and (aspect-ratio:'.$ratio.')"></style>X');
    }

    public function testCalculationLimitsApplyToEachComponent(): void
    {
        $sum = implode(' + ', array_fill(0, 32, '1'));
        $paper = new Paper(480, 480, 0);
        $this->assertMatchesPaper("(aspect-ratio: calc({$sum}) / calc({$sum}))", $paper, true);
        $this->expectException(InvalidArgumentException::class);
        MediaMatch::evaluate("(aspect-ratio: calc({$sum}) / calc({$sum} + 1))", $paper);
    }

    public function testLongDecimalRatiosKeepTheLastSignificantDigit(): void
    {
        $zeros = str_repeat('0', 10000);
        $paper = new Paper(480, 288, 0);
        $this->assertMatchesPaper("(aspect-ratio: .{$zeros}5 / .{$zeros}3)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio < 5.{$zeros}1/3)", $paper, true);
        $this->assertMatchesPaper("(aspect-ratio > 5/3.{$zeros}1)", $paper, true);
        $this->assertMatchesPaper("(5{$zeros}0/3{$zeros}0 = aspect-ratio)", $paper, true);
    }

    public function testTheOriginalPaperControlsBothTheStylesheetAndNestedPageRules(): void
    {
        $input = file_get_contents(__DIR__.'/../proof/fixtures/media-ranges-print.html');
        self::assertIsString($input);
        $pdf = Pdf::html($input, new Paper(480, 288, 48));
        self::assertEquals([new Paper(240, 120, 0, 12, 24, 12, 24)], $pdf->papers);
        self::assertStringContainsString('18.00 67.50 Tm <'.bin2hex('Order 17').'> Tj', $pdf->output());
        self::assertStringContainsString('126.00 48.75 Tm <'.bin2hex('Paid').'> Tj', $pdf->output());
        self::assertSame(2, substr_count($pdf->output(), '0.000000 0.000000 0.501961 rg'));
    }

    public function testACommaSeparatedListAndNestingPreserveTheSizeRestriction(): void
    {
        $input = '<style media="(aspect-ratio = 1), print">@media (width > 0), all { @page { size: 4in } }'
            .'@media (1 <= aspect-ratio) { @media print { @page { size: 2in !important; margin: 10px } } }'
            .'</style>X';
        self::assertEquals(new Paper(384, 384, 10), Pdf::html($input, new Paper(200, 200, 0))->paper);
        self::assertEquals(new Paper(384, 384, 0), Pdf::html($input, new Paper(200, 300, 0))->paper);
    }

    public function testRangesKeepInitialFontMetrics(): void
    {
        $input = '<style>html {font-size:40px;line-height:50px} @media (50ch <= width) and (height = 12lh) {'
            .'@page {margin:1px} }</style>A';
        $paper = new Paper(440, 240, 0);
        self::assertSame(0, Pdf::html($input, $paper)->paper->marginPx);
        self::assertSame(1, Pdf::html($input, $paper, Font::TimesRoman)->paper->marginPx);
    }

    #[TestWith(['width 500px'])]
    #[TestWith(['min-device-aspect-ratio'])]
    #[TestWith(['max-device-aspect-ratio'])]
    #[TestWith(['device-device-width: 480px'])]
    #[TestWith(['device-orientation: landscape'])]
    #[TestWith(['device-color: 8'])]
    #[TestWith(['device-height: 20%'])]
    #[TestWith(['device-width > 50sv'])]
    #[TestWith(['device-aspect-ratio: 5px/3px'])]
    #[TestWith(['device-min-width: 5in'])]
    #[TestWith(['min-device-height > 0'])]
    #[TestWith(['device-width > device-height'])]
    #[TestWith(['width < 480px < 500px'])]
    #[TestWith(['100px < width > 500px'])]
    #[TestWith(['100px >= width <= 500px'])]
    #[TestWith(['100px = width = 100px'])]
    #[TestWith(['width == 100px'])]
    #[TestWith(['width > = 0'])]
    #[TestWith(['width </**/ = 0'])]
    #[TestWith(['width => 0'])]
    #[TestWith(['width < height'])]
    #[TestWith(['min-width > 3px'])]
    #[TestWith(['orientation = portrait'])]
    #[TestWith(['min-aspect-ratio'])]
    #[TestWith(['aspect-ratio > -3 / 2'])]
    #[TestWith(['aspect-ratio:1/-1'])]
    #[TestWith(['aspect-ratio:1 / 2 / 3'])]
    #[TestWith(['aspect-ratio:16px/9px'])]
    #[TestWith(['aspect-ratio:1 /'])]
    #[TestWith(['aspect-ratio:1.'])]
    #[TestWith(['aspect-ratio:1/**/0'])]
    #[TestWith(['aspect-ratio:1/**/.2'])]
    #[TestWith(['1000px < width < 5%'])]
    #[TestWith(['3 < aspect-ratio <= x'])]
    #[TestWith(['height: + 0'])]
    #[TestWith(['height > 1vwpx'])]
    #[TestWith(['height > .01 in'])]
    public function testBadComparisonsFailEvenInAnInactiveQuery(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media print, screen and ('.$expression.') {p {display:none}}</style><p>X</p>');
    }

    private function assertMatchesPaper(string $query, Paper $paper, bool $matches): void
    {
        $rule = '@page {margin:1px}';
        foreach (['<style>@media '.$query.' {'.$rule.'}</style>', '<style media="'.$query.'">'.$rule.'</style>'] as $style) {
            self::assertSame($matches ? 1 : $paper->marginPx, Pdf::html($style.'X', $paper)->paper->marginPx, $query);
        }
    }
}
