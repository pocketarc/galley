<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxStackingTest extends TestCase
{
    private static function upstreamValues(string $kind): array
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-position/parsing/z-index-'.$kind.'.html');
        self::assertIsString($html);
        preg_match_all('/test_'.$kind.'_value\("z-index", "([^"]+)"\)/', $html, $values);
        self::assertCount(4, $values[1]);

        return $values[1];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUpstreamStackLevels(bool $variable): void
    {
        $expected = ['auto' => 0, '-789' => -789, '0' => 0, '123' => 123];
        foreach (self::upstreamValues('valid') as $value) {
            $rule = $variable ? '--level:'.$value.';z-index:var(--level)' : 'z-index:'.$value;
            $flow = Flow::read('<style>@page {@top-left {content:"";'.$rule.'}}</style>X', new Paper());
            self::assertSame($expected[$value], $flow->marginsFor('', 0)['boxes']['top-left']['z-index']);
        }
        foreach (self::upstreamValues('invalid') as $value) {
            try {
                $rule = $variable ? '--level:'.$value.';z-index:var(--level)' : 'z-index:'.$value;
                Pdf::html('<style>@page {@top-left {content:"";'.$rule.'}}</style>X');
                self::fail($value);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('margin box', $error->getMessage());
            }
        }
    }

    #[TestWith(['var(--missing)'])]
    #[TestWith(['var(--cycle)'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    public function testMissingVariablesRestoreEachMarginBoxAlignmentAndStackLevel(string $value): void
    {
        $rule = '{content:"A";vertical-align:bottom;z-index:8;vertical-align:'.$value.';z-index:'.$value.'}';
        $css = '@page {margin:40px;--cycle:var(--cycle);@top-center'.$rule.'@left-top'.$rule.'@right-bottom'.$rule.'}';
        $flow = Flow::read('<style>'.$css.'</style>X', new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        foreach (['top-center' => 'middle', 'left-top' => 'top', 'right-bottom' => 'bottom'] as $name => $edge) {
            self::assertSame($edge, $boxes[$name]['vertical-align']);
            self::assertSame(0, $boxes[$name]['z-index']);
        }
    }

    public function testTheOutlineMovesBehindTheDocumentAndTheAdjacentBoxOnTheSecondSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-z-index-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream/ms', $pdf->output(), $streams);
        foreach (['North', 'South'] as $i => $text) {
            $stream = $streams[1][$i];
            self::assertSame(1, substr_count($stream, '/MCID '));
            self::assertSame(1, substr_count($stream, '/Type /Pagination'));
            self::assertStringContainsString('0.00 42.75 Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString('63.00 6.75 Tm <'.bin2hex(['1', '2'][$i]).'> Tj', $stream);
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
        $lines = iterator_to_array($layout->lines($flow->paper, $boxes, 1, 1));
        self::assertSame(['B', 'C', 'D', 'A', 'E'], array_column($lines, 'text'));
        preg_match_all('/<([0-9a-f]+)> Tj/', Pdf::html($html)->output(), $text);
        self::assertSame(['42', '43', '58', '44', '41', '45'], $text[1]);
        $plain = preg_replace('/; z-index:-?\d/', '', $html);
        self::assertIsString($plain);
        $base = Flow::read($plain, new Paper());
        $order = iterator_to_array($layout->lines($base->paper, $base->marginsFor('', 0)['boxes'], 1, 1));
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
        self::assertSame(-2147483648, $flow->marginsFor('', 1)['boxes']['top-left']['z-index']);
        self::assertSame(12, $flow->marginsFor('Report', 1)['boxes']['top-left']['z-index']);
    }

    public function testCalculatedLevelsSetThePaintOrder(): void
    {
        $html = '<style>@page {@top-left {content:"A";z-index:calc(3 / 2)}'
            .'@top-right {content:"B";z-index:calc(-3 / 2)}}</style>X';
        $fixed = str_replace(['calc(3 / 2)', 'calc(-3 / 2)'], ['2', '-1'], $html);
        self::assertSame(Pdf::html($fixed)->output(), Pdf::html($html)->output());
    }

    public function testCalculatedLevelsRespectTheIntegerRange(): void
    {
        $css = '@page {@top-left {content:"A";z-index:calc(3e9)} @top-right {content:"B";z-index:calc(-3e9)}}';
        $boxes = Flow::read('<style>'.$css.'</style>X', new Paper())->marginsFor('', 0)['boxes'];
        self::assertSame(2147483647, $boxes['top-left']['z-index']);
        self::assertSame(-2147483648, $boxes['top-right']['z-index']);
    }

    #[TestWith(['@page {@top-left {z-index:calc(1/**/+ 2)}}'])]
    #[TestWith(['@page {@top-left {z-index:calc(3px)}}'])]
    #[TestWith(['@page {@top-left {z-index:calc(1 / 0)}}'])]
    #[TestWith(['@page {z-index:1}'])]
    #[TestWith(['p {z-index:1}'])]
    #[TestWith(['@page {@top-right {z-index:1e2}}'])]
    #[TestWith(['@page {@top-right {z-index:1.0}}'])]
    #[TestWith(['@page {@top-right {z-index:- 2}}'])]
    #[TestWith(['@page {@top-right {z-index:1/**/2}}'])]
    #[TestWith(['@page {@top-right {z-index:2147483648}}'])]
    #[TestWith(['@page {@top-right {z-index:-2147483649}}'])]
    public function testInvalidStackLevelsFailEvenInInactiveMedia(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$css.'}</style>X');
    }
}
