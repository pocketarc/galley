<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LineHeightUnitTest extends TestCase
{
    public function testUpstreamRootFontSizesAndLineHeightsUseTheInitialLineHeight(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/lh-rlh-on-root-001.html');
        self::assertIsString($html);
        preg_match_all('/documentElement\.style="([^"]+)"/', $html, $matches);
        self::assertCount(10, $matches[1]);
        $expected = [
            [16, 20], [142, 20], [142, 20], [20, 142], [20, 142],
            [142, 40], [142, 40], [40, 142], [40, 142], [16, 20],
        ];
        foreach ($matches[1] as $index => $style) {
            $flow = Flow::read('<html style="font:24px/2 serif;'.$style.'">Text</html>', new Paper());
            self::assertSame($expected[$index], [$flow->fontSizePx, $flow->lineHeightPx], $style);
        }
    }

    public function testUpstreamTenLineBlockIsSquareInEachBuiltInFont(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-values/lh-unit-003.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/font-size: \d+px;/', $html, $size));
        self::assertSame(1, preg_match('/width: \d+lh;/', $html, $width));
        self::assertSame(1, preg_match('~<div id="lh">.*?</div>~s', $html, $block));
        $input = '<style>html {'.$size[0].'} #lh {'.$width[0].' background:green}</style>'.$block[0];

        foreach (Font::cases() as $font) {
            $pages = iterator_to_array(TextLayout::pages(Flow::read($input, new Paper(), $font)));
            self::assertCount(1, $pages);
            self::assertEquals(new Rectangle('008000', 48, 48, 250, 250), $pages[0][0]);
            self::assertSame(array_fill(0, 10, 'X'), array_column($pages[0], 'text'));
            self::assertSame(range(66, 291, 25), array_column($pages[0], 'baselinePx'));
        }
    }

    public function testThreeLinesFitAboveThePageNumberAfterRoundingUpEachLine(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/line-height-units-print.html');
        self::assertIsString($html);
        $document = Pdf::html($html);
        self::assertEquals([new Paper(220, 110, 22), new Paper(220, 110, 22)], $document->papers);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertCount(2, $pages);
        self::assertEquals(new Rectangle('eeeeff', 22, 22, 154, 66), $pages[0][0]);
        self::assertEquals(new Rectangle('eeeeff', 22, 22, 154, 44), $pages[1][0]);
        self::assertSame([37, 59, 81], array_column($pages[0], 'baselinePx'));
        self::assertSame([37, 59], array_column($pages[1], 'baselinePx'));
        self::assertSame(33, $pages[0][1]->leftPx);
        self::assertSame(33, $pages[1][1]->leftPx);

        preg_match_all('/^stream\n(.*?)endstream$/ms', $document->output(), $streams);
        self::assertCount(2, $streams[1]);
        foreach ($streams[1] as $index => $stream) {
            preg_match_all('/<([0-9a-f]*)> Tj/', $stream, $lines);
            self::assertSame($index === 0 ? ['Books ', 'Paper ', 'Ink ', '1'] : ['Pens ', 'Stamps', '2'],
                array_map('hex2bin', $lines[1]));
        }
    }

    public function testQueriesUseInitialMetricsAndMatchedRulesUseTheWinningRootSize(): void
    {
        $html = '<style>html {font-size:21px} @media (width:12LH) and (height:6rLh) {'
            .'@page {margin:1rlh; width:6lh; height:2rlh}'
            .'p {border:.5lh solid navy; background:yellow; margin-left:.5rlh; min-width:3lh; width:1lh; min-height:1rlh}'
            .'} :root {font-size:17px}</style><p>Ink</p>';
        $paper = new Paper(240, 120, 0);
        self::assertEquals([new Paper(176, 88, 22)], Pdf::html($html, $paper)->papers);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, $paper)));
        self::assertEquals(new Rectangle('000080', 33, 22, 88, 11), $pages[0][0]);
        self::assertEquals(new Rectangle('ffff00', 44, 33, 66, 22), $pages[0][4]);
        self::assertSame(48, $pages[0][5]->baselinePx);
    }

    #[TestWith(['lh'])]
    #[TestWith(['rlh'])]
    public function testFractionsUseTheRoundedLineHeightOfTheCurrentFontSize(string $unit): void
    {
        $length = Length::parse('.5'.$unit);
        self::assertNotNull($length);
        self::assertSame(10, $length->resolve());
        self::assertSame(11, $length->resolve(17));
        self::assertSame(1, $length->resolve(1));
        self::assertSame(12000, $length->resolve(19200));
        self::assertSame(19200, Length::parse('960'.$unit)?->resolve());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        $length->resolve(20);
    }

    #[TestWith([0])]
    #[TestWith([PHP_INT_MIN])]
    #[TestWith([PHP_INT_MAX])]
    public function testInvalidFontSizesFailBeforeScaling(int $size): void
    {
        $length = Length::parse('1lh');
        self::assertNotNull($length);
        $this->expectException(InvalidArgumentException::class);
        $length->resolve($size);
    }

    #[TestWith(['html {font-size:0lh}'])]
    #[TestWith(['html {font-size:.01rlh}'])]
    #[TestWith(['@page {margin:1.00000000000000001lh}'])]
    #[TestWith(['p {width:960.05rlh}'])]
    #[TestWith(['p {padding-left:9999999999999999999999lh}'])]
    #[TestWith(['p {height:1rlhh}'])]
    #[TestWith(['p {width:1 lh}'])]
    public function testInvalidLengthsAndUnsupportedPropertiesFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p>Text</p>');
    }
}
