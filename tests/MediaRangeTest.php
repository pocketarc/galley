<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MediaRangeTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/mediaqueries/';

    public function testUpstreamWidthAndHeightComparisons(): void
    {
        $html = file_get_contents(self::WPT.'test_media_queries.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/var width_val = (\d+);.*?var height_val = (\d+);/s', $html, $size));
        $paper = new Paper(intval($size[1]), intval($size[2]), 0);
        self::assertSame(1, preg_match('/var value = features\[feature\];(.*?)iframe_style\.width = "0";/s', $html, $group));
        preg_match_all('/should_(not_)?apply\("(.*?)"\);/', $group[1], $cases, PREG_SET_ORDER);
        self::assertCount(44, $cases);
        foreach (['width' => $paper->widthPx, 'height' => $paper->heightPx] as $feature => $value) {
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
            }
        }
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

    #[TestWith(['001', true])]
    #[TestWith(['002', false])]
    #[TestWith(['003', true])]
    #[TestWith(['004', true])]
    #[TestWith(['005', true])]
    #[TestWith(['006', true])]
    public function testUpstreamStylesWithThePrintMediaType(string $case, bool $matches): void
    {
        $html = file_get_contents(self::WPT.'aspect-ratio-'.$case.'.html');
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
    #[TestWith(['(width > -1px) and (max-height:+3in)', true])]
    #[TestWith(['(min-height:-100px) and (min-width:-100px)', true])]
    #[TestWith(['(width:-480px)', false])]
    #[TestWith(['(max-height:-0)', false])]
    #[TestWith(['(0.0 < width) and (.0 < height)', true])]
    #[TestWith(['(width > -0.0) and (height > +.0)', true])]
    #[TestWith(['(3in >= height > 00.000)', true])]
    #[TestWith(['(max-width: -00.00)', false])]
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
    #[TestWith(['height > 0.'])]
    #[TestWith(['width > -.'])]
    #[TestWith(['0.01 < width'])]
    #[TestWith(['height > -0.001'])]
    #[TestWith(['height > 1vw'])]
    #[TestWith(['height > .01in'])]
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
