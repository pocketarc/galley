<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxStackingTest extends PaginationTestCase
{
    private static function upstreamValues(string $kind): array
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-position/parsing/z-index-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("z-index", "([^"]+)"\)/', $html, $values);
        self::assertCount(4, $values[1]);

        return $values[1];
    }

    public function testUpstreamStackLevels(): void
    {
        $expected = ['auto' => 0, '-789' => -789, '0' => 0, '123' => 123];
        foreach (self::upstreamValues('valid') as $value) {
            $flow = Flow::read('<style>@page {@top-left {content:""; z-index:'.$value.'}}</style>X', new Paper());
            self::assertSame($expected[$value], $flow->marginsFor('', 0)['boxes']['top-left']['z-index']);
        }
        foreach (self::upstreamValues('invalid') as $value) {
            try {
                Pdf::html('<style>@page {@top-left {content:""; z-index:'.$value.'}}</style>X');
                self::fail($value);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('margin box', $error->getMessage());
            }
        }
    }

    public function testTheOutlineMovesBehindTheDocumentAndTheAdjacentBoxOnTheSecondSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-z-index-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        foreach (['North', 'South'] as $i => $text) {
            $stream = $streams[1][$i];
            $number = ['1', '2'][$i];
            preg_match_all('/<([0-9a-f]*)>\s+Tj\b/i', $stream, $runs);
            self::assertSame([$number, $text], array_map(hex2bin(...), $runs[1]));
            self::assertSame(1, substr_count($stream, '/MCID '));
            self::assertSame(1, substr_count($stream, '/Type /Pagination'));
            self::assertStringContainsString('0.00 42.75 Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString('63.00 6.75 Tm <'.bin2hex($number).'> Tj', $stream);
            preg_match_all('/^([\d. ]+) re f$/m', $stream, $rectangles);
            $page = '0.00 0.00 135.00 90.00';
            $footer = '0.00 0.00 135.00 22.50';
            $body = '0.00 22.50 135.00 45.00';
            $right = '67.50 67.50 67.50 22.50';
            $left = ['0.00 67.50 67.50 22.50', '0.000 63.000 72.000 4.500', '67.500 67.500 4.500 22.500'];
            self::assertSame($i === 0 ? [$page, $footer, $body, $right, ...$left]
                : [$page, $footer, ...$left, $body, $right], $rectangles[1]);
        }
    }

    public function testTiesFollowClockwiseOrderRegardlessOfSourceOrder(): void
    {
        $css = '@page {margin:40px; @left-top {content:"E"; z-index:2} @top-right {content:"C"; z-index:-1}'
            .'@bottom-left {content:"D"; z-index:0} @top-center {content:"B"; z-index:-1}'
            .'@top-left-corner {content:"A"; z-index:2}}';
        $html = '<style>'.$css.'</style>X';
        $flow = Flow::read($html, new Paper());
        $layout = new MarginLayout(null);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $counters = ['page' => 1, 'pages' => 1];
        $lines = iterator_to_array($layout->lines($flow->paper, $boxes, $counters));
        self::assertSame(['B', 'C', 'D', 'A', 'E'], array_column($lines, 'text'));
        preg_match_all('/<([0-9a-f]+)> Tj/', Pdf::html($html)->output(), $text);
        self::assertSame(['42', '43', '58', '44', '41', '45'], $text[1]);
        $plain = preg_replace('/; z-index:-?\d/', '', $html);
        self::assertIsString($plain);
        $base = Flow::read($plain, new Paper());
        $baseBoxes = $base->marginsFor('', 0)['boxes'];
        $order = iterator_to_array($layout->lines($base->paper, $baseBoxes, $counters));
        self::assertEquals([$order[1], $order[2], $order[3], $order[0], $order[4]], $lines);
    }

    public function testABoxPaintsAsAUnitBetweenThePageBackgroundAndTheBody(): void
    {
        $html = '<style>@page {margin:48px; background:yellow; border:solid blue; outline:solid navy;'
            .'@top-center {content:"A"; background:lime; border:solid red; text-decoration:line-through;'
            .'outline:solid purple; z-index:-1} @left-top {content:"B"}} body {background:cyan}</style>X';
        $bytes = Pdf::html($html)->output();
        self::assertMatchesRegularExpression('~1.000000 1.000000 0.000000 rg.*0.000000 1.000000 0.000000 rg'
            .'.*1.000000 0.000000 0.000000 rg.*<41> Tj.* re f.*0.501961 0.000000 0.501961 rg'
            .'.*0.000000 1.000000 1.000000 rg.*0.000000 0.000000 1.000000 rg.*<58> Tj'
            .'.*0.000000 0.000000 0.501961 rg.*<42> Tj~s', $bytes);
        self::assertSame(1, substr_count($bytes, '/S /P '));
        self::assertSame(1, substr_count($bytes, '/MCID 0 >> BDC'));
    }

    public function testNegativeLabelsKeepPageTotalsBookmarksAndFontResources(): void
    {
        $html = '<style>@page {margin:48px; counter-reset:page 3; @bottom-left {content:counter(page) "/" counter(pages);'
            .'font-family:Helvetica; text-decoration:underline wavy; z-index:-2}} h1 + h1 {break-before:page}</style>'
            .'<h1>North</h1><h1>South</h1>';
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(2, substr_count($bytes, '<342f32> Tj'));
        self::assertSame(2, substr_count($bytes, '/Wave Do'));
        self::assertSame(2, substr_count($bytes, '/S /H1 '));
        self::assertSame(1, substr_count($bytes, '/BaseFont /Helvetica'));
        self::assertStringContainsString('/PageLabels', $bytes);
        self::assertStringContainsString('/Outlines', $bytes);
        self::assertMatchesRegularExpression('~<342f32> Tj.*/MCID 0.*<4e6f727468> Tj.*<342f32> Tj.*/MCID 0.*<536f757468> Tj~s', $bytes);
    }

    #[TestWith(['auto'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    #[TestWith(['inherit'])]
    #[TestWith(['+0000'])]
    #[TestWith(['-0'])]
    public function testZeroRestoresDefaultPaintOrder(string $value): void
    {
        $html = '<style>@page {@top-left {content:"A"} @top-right {content:"B"}}';
        $css = '@page :first {@top-left {z-index:7; z-index:'.$value.'!important; z-index:-4}}';
        self::assertSame(Pdf::html($html.'</style>X')->output(), Pdf::html($html.$css.'</style>X')->output());
    }

    public function testPageSelectorsAndIntegerLimits(): void
    {
        $css = '@page {@top-left {content:"A"; z-index:+0002147483647}}'
            .'@page :left {@top-left {z-index:-2147483648}} @page Report {@top-left {z-index:+0012}}';
        $flow = Flow::read('<style>'.$css.'</style>X', new Paper());
        self::assertSame(2147483647, $flow->marginsFor('', 0)['boxes']['top-left']['z-index']);
        self::assertSame(-2147483647 - 1, $flow->marginsFor('', 1)['boxes']['top-left']['z-index']);
        self::assertSame(12, $flow->marginsFor('Report', 1)['boxes']['top-left']['z-index']);
    }

    #[TestWith(['+', '2147483647', 2147483647])]
    #[TestWith(['-', '2147483648', -2147483647 - 1])]
    #[TestWith(['-', '12', -12])]
    public function testPageCountersAndStackLevelsIgnoreLeadingZeros(string $sign, string $digits, int $expected): void
    {
        $value = $sign.str_repeat('0', 32).$digits;
        $css = '@page {counter-set:page '.$value.'; @bottom-left {content:counter(page); z-index:'.$value.'}}';
        $flow = Flow::read('<style>'.$css.'</style>X', new Paper());
        $margins = $flow->marginsFor('', 0);
        self::assertSame([['page', $expected]], $margins['set']);
        self::assertSame($expected, $margins['boxes']['bottom-left']['z-index']);
    }

    #[TestWith(['@page {z-index:1}'])]
    #[TestWith(['p {z-index:1}'])]
    #[TestWith(['@page {@top-right {z-index:1e2}}'])]
    #[TestWith(['@page {@top-right {z-index:1.0}}'])]
    #[TestWith(['@page {@top-right {z-index:- 2}}'])]
    #[TestWith(['@page {@top-right {z-index:1/**/2}}'])]
    #[TestWith(['@page {@top-right {z-index:2147483648}}'])]
    #[TestWith(['@page {@top-right {z-index:-2147483649}}'])]
    #[TestWith(['@page {@top-right {z-index:+0002147483648}}'])]
    #[TestWith(['@page {@top-right {z-index:-999999999999999999999999999999999999}}'])]
    public function testInvalidStackLevelsFailEvenInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style>X');
    }
}
