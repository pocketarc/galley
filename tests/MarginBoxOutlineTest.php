<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\Outline;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MarginBoxOutlineTest extends PaginationTestCase
{
    public function testTheLabelUsesItsOwnFontForCalculatedOutlines(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-outlines-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        foreach ([2, 4] as $index => $width) {
            self::assertSame(['800000', 3, 6, 'solid'], $flow->pageOutlineFor('', $index));
            $header = $flow->marginsFor('', $index)['boxes']['top-center'];
            self::assertSame(['008000', $width, -$width, 'solid'], $header['outline']);
        }
    }

    public static function upstreamValues(): iterable
    {
        foreach (['width' => [7, 3], 'offset' => [5, 5], 'style' => [10, 3]] as $part => [$valid, $invalid]) {
            $name = 'outline-'.$part;
            foreach (['valid' => $valid, 'invalid' => $invalid] as $kind => $count) {
                $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-ui/parsing/'.$name.'-'.$kind.'.html');
                if ($html === false || preg_match_all('/test_'.$kind.'_value\("'.$name.'", "([^"]+)"/', $html, $values) !== $count) {
                    throw new InvalidArgumentException($name.'-'.$kind);
                }
                foreach ($values[1] as $value) {
                    $supported = $kind === 'valid' && match ($part) {
                        'style' => in_array($value, ['solid', 'double', 'none'], true),
                        'offset' => $value !== 'calc(3rem + 4vw)',
                        'width' => true,
                    };
                    yield $name.':'.$value => [$name.':'.$value, $supported];
                }
            }
        }
    }

    #[DataProvider('upstreamValues')]
    public function testUpstreamOutlineSyntaxInAMarginBox(string $css, bool $supported): void
    {
        $rule = 'font:20px Times;outline:6px solid navy;'.$css;
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('page margin box');
        }
        $flow = Flow::read('<style>@page {@top-left {content:"A";'.$rule.'}}</style>X', new Paper());
        if (!$supported) {
            self::fail($css);
        }
        $actual = $flow->marginsFor('', 0)['boxes']['top-left']['outline'];
        $page = Flow::read('<style>@page {'.$rule.'}</style>X', new Paper());
        self::assertSame($page->pageOutlineFor('', 0), $actual);
    }

    public function testTheHeaderAndFooterKeepTheirPositionsAndTagsAcrossBothSheets(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-outlines-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        foreach (['North', 'South'] as $i => $body) {
            $stream = $streams[1][$i];
            $page = 'P'.($i + 1);
            preg_match_all('/<([0-9a-f]*)>\s+Tj\b/i', $stream, $text);
            self::assertSame([$body, 'Orders', $page], array_map(hex2bin(...), $text[1]));
            self::assertSame(1, substr_count($stream, '/MCID '));
            self::assertSame(2, substr_count($stream, '/Type /Pagination'));
            self::assertSame(4, substr_count($stream, '/Artifact BMC'));
            self::assertSame(13, substr_count($stream, ' re f'));
            self::assertStringContainsString('15.00 46.50 Tm <'.bin2hex($body).'> Tj', $stream);
            self::assertStringContainsString('48.00 70.50 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString('66.00 10.50 Tm <'.bin2hex($page).'> Tj', $stream);
            self::assertStringContainsString('34.500 85.500 81.000 1.500 re f', $stream);
            self::assertStringContainsString('51.000 4.500 48.000 1.500 re f', $stream);
            self::assertStringContainsString('48.000 1.500 54.000 1.500 re f', $stream);
        }
        $plain = Pdf::html(str_replace(['outline: 2px solid navy;', 'outline: 6px double maroon;'], '', $html));
        self::assertEquals($plain->papers, $pdf->papers);
        preg_match_all('/^.* Tj$/m', $bytes, $outlined);
        preg_match_all('/^.* Tj$/m', $plain->output(), $original);
        self::assertSame($original, $outlined);
    }

    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    public function testTheLabelUsesItsOwnFontAndColorAndDoesNotInheritThePageOutline(string $reset): void
    {
        $html = '<style>html {font-size:16px} @page {font-size:20px; color:navy; outline:5px solid red;'
            .'@top-left {content:"A"; font:12px/18px Courier; outline-offset:-.5lh; outline:double .5em; color:green}'
            .'@top-right {content:"B"}} @page :first {@top-left {outline-color:'.$reset.'!important; outline:solid red}}'
            .'@page Report {@top-left {outline-width:.25rem; outline-offset:'.$reset.'}}'
            .'@page :left {@top-left {outline:'.$reset.'}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame(['ff0000', 5, 0, 'solid'], $flow->pageOutlineFor('', 0));
        self::assertNull($flow->marginsFor('', 0)['boxes']['top-right']['outline']);
        self::assertSame(['008000', 3, -9, 'solid'], $flow->marginsFor('', 0)['boxes']['top-left']['outline']);
        self::assertNull($flow->marginsFor('', 1)['boxes']['top-left']['outline']);
        self::assertSame(['008000', 6, -9, 'double'], $flow->marginsFor('', 2)['boxes']['top-left']['outline']);
        self::assertSame(['008000', 4, 0, 'double'], $flow->marginsFor('Report', 2)['boxes']['top-left']['outline']);
    }

    public function testTheEmptyCornerClipsTheTwoLinesAtTheSheetEdges(): void
    {
        $html = '<style>@page {size:120px 80px; margin:20px; @top-left-corner {content:""; outline:6px double}}'
            .'</style><body hidden>';
        $bytes = Pdf::html($html)->output();
        self::assertSame(4, substr_count($bytes, ' re f'));
        self::assertStringContainsString("0.000 43.500 16.500 1.500 re f\n15.000 45.000 1.500 15.000 re f", $bytes);
        self::assertStringContainsString("0.000 40.500 19.500 1.500 re f\n18.000 42.000 1.500 18.000 re f", $bytes);
        self::assertStringNotContainsString('/Type /Pagination', $bytes);
    }

    public function testTheOutlineFollowsTheBorderBoxWithFractionalAutomaticMargins(): void
    {
        $html = '<style>@page {size:151px 100px; margin:41px 20px 0;'
            .'@top-center {content:""; margin:auto; width:40px; height:12px; padding:2px;'
            .' border:2px solid; outline:1px double navy; outline-offset:2px}}</style>X';
        $flow = Flow::read($html, new Paper());
        $layout = new MarginLayout(null);
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $items = iterator_to_array($layout->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
        self::assertEquals(new Outline(51.5, 10.5, 48, 20, '000080', 1, 2, 'double'), array_pop($items));
        self::assertStringContainsString('36.875 68.625 39.500 0.250 re f', Pdf::html($html)->output());
    }

    public function testAnInsetOutlineCanCoverTheLabelButStopsAtTheCenterOfEachAxis(): void
    {
        $html = '<style>@page {size:120px 100px; margin:40px 20px 0;'
            .'@top-left {content:"X"; outline:3px solid red; outline-offset:-50px; text-decoration:line-through}}'
            .'</style>X';
        $bytes = Pdf::html($html)->output();
        self::assertMatchesRegularExpression('~/Type /Pagination.*<58> Tj.* re f.*1.000000 0.000000 0.000000 rg'
            .'\n42.750 57.750 4.500 4.500 re f~s', $bytes);
    }

    #[TestWith(['outline:solid transparent'])]
    #[TestWith(['outline:double 0'])]
    #[TestWith(['outline:solid; outline:none'])]
    #[TestWith(['outline:solid; outline-offset:19200px'])]
    #[TestWith(['outline:double; content:none'])]
    public function testInvisibleOutlinesLeaveThePdfUnchanged(string $css): void
    {
        $html = '<style>@page {@bottom-right {content:"";'.$css.'}}</style>X';
        self::assertSame(Pdf::html('X')->output(), Pdf::html($html)->output());
    }

    #[TestWith(['outline-width:calc(19200px + 1px)', 'calculated length must be between'])]
    #[TestWith(['outline:solid 0;outline-offset:calc(1em / 3)', 'whole number of pixels'])]
    public function testInvisibleMarginBoxOutlinesStillValidateLengths(string $css, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>@page {@top-left {content:"X";'.$css.'}}</style>A');
    }

    #[TestWith(['outline-color:#0001'])]
    #[TestWith(['outline-width:calc(1vw + 3px)'])]
    #[TestWith(['outline-offset:calc(1px + 1%)'])]
    #[TestWith(['outline:solid calc(1lh / 0)'])]
    #[TestWith(['outline-width:1vw'])]
    #[TestWith(['outline-offset:1vh'])]
    #[TestWith(['outline:2px solid solid'])]
    #[TestWith(['outline-left:solid'])]
    public function testInvalidDeclarationsAreRejectedEvenWithoutContent(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {@page {@right-top {'.$css.'}}}</style>X');
    }
}
