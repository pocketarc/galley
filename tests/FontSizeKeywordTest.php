<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\FontSizeKeyword;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FontSizeKeywordTest extends PaginationTestCase
{
    public static function upstreamSizes(): iterable
    {
        $pixels = [
            'xx-small' => 9, 'x-small' => 10, 'small' => 13, 'medium' => 16, 'large' => 18,
            'x-large' => 24, 'xx-large' => 32, 'xxx-large' => 48, 'larger' => 30, 'smaller' => 21,
            '10px' => 10, '20%' => 5, 'calc(30% - 40px)' => null,
        ];
        foreach (['valid' => 13, 'invalid' => 4] as $kind => $count) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-fonts/parsing/font-size-'.$kind.'.html');
            self::assertIsString($html);
            $pattern = "~test_{$kind}_value\('font-size', '([^']+)'\);~";
            self::assertSame($count, preg_match_all($pattern, $html, $cases));
            foreach ($cases[1] as $value) {
                yield $value => [$value, $kind === 'valid' ? $pixels[$value] : null];
            }
        }
    }

    #[DataProvider('upstreamSizes')]
    public function testUpstreamValuesOnAChildOfATwentyFivePixelBlock(string $value, ?int $expected): void
    {
        if ($expected === null) {
            $this->expectException(InvalidArgumentException::class);
        }
        $pages = $this->pages('<p>Text</p>', 'body {font-size:25px} p {font-size:'.$value.'}', '');
        self::assertSame($expected, $pages[0][0]->fontSizePx);
    }

    public function testTheUpstreamFontSizeCalculationWithALargeParent(): void
    {
        $examples = iterator_to_array(self::upstreamSizes());
        [$value] = $examples['calc(30% - 40px)'];
        $pages = $this->pages('<p>Text</p>', 'body {font-size:200px} p {font-size:'.$value.'}', '');
        self::assertSame(20, $pages[0][0]->fontSizePx);
    }

    public function testAbsoluteKeywordsAndRelativeStepsFitTheSheetExactly(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-size-keywords-print.html');
        self::assertIsString($html);
        $flow = Flow::read($html, new Paper());
        self::assertSame(18, $flow->fontSizePx);
        self::assertEquals(new Paper(240, 139, 24), $flow->paper);
        self::assertSame([13, 10], array_column($flow->marginsFor('', 0)['boxes'], 'font-size'));
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertSame([[
            ['Order 42', 24, 45], ['0123456789', 24, 69], ['0123456789', 24, 91], ['Ready to ship', 24, 109],
        ]], $this->lines($pages));
        self::assertSame([24, 17, 17, 13], array_column($pages[0], 'fontSizePx'));
    }

    public function testOnlyTheFooterMovesToTheSecondPageAndKeepsItsFontSize(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/font-size-keywords-print.html');
        self::assertIsString($html);
        $shorter = str_replace('139px', '138px', $html);
        $split = iterator_to_array(TextLayout::pages(Flow::read($shorter, new Paper())));
        self::assertCount(2, $split);
        self::assertSame(['Order 42', '0123456789', '0123456789'], array_column($split[0], 'text'));
        self::assertSame(['Ready to ship'], array_column($split[1], 'text'));

        $pdf = Pdf::html($shorter)->output();
        self::assertSame(2, preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams));
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('~/F\d+ ([\d.]+) Tf [\d. -]+ Tm <([0-9a-f]+)> Tj~', $stream, $lines, PREG_SET_ORDER);
            $pages[] = array_map(static fn (array $line) => [hex2bin($line[2]), $line[1]], $lines);
        }
        self::assertSame([
            [
                ['Order 42', '18.00'], ['0123456789', '12.75'], ['0123456789', '12.75'],
                ['Packing slip', '9.75'], ['1', '7.50'],
            ],
            [['Ready to ship', '9.75'], ['Packing slip', '9.75'], ['2', '7.50']],
        ], $pages);
    }

    #[TestWith(['larger', 19])]
    #[TestWith(['smaller', 13])]
    #[TestWith(['MeDiUm', 16])]
    #[TestWith(['XXX-LARGE', 48])]
    public function testInitialSizeIsIndependentOfTheFontFamily(string $keyword, int $pixels): void
    {
        foreach (Font::cases() as $font) {
            $html = '<html style="font-size:'.$keyword.'"><p>Text</p>';
            self::assertSame($pixels, Flow::read($html, new Paper(), $font)->fontSizePx);
            $reference = '<html style="font-size:'.$pixels.'px"><p>Text</p>';
            self::assertSame(Pdf::html($reference, font: $font)->output(), Pdf::html($html, font: $font)->output());
        }
    }

    public function testRoundingAtEachLevelAndInheritanceAcrossDifferentParents(): void
    {
        $pages = $this->pages('<section>A<p>B</p></section><article>C<p>D</p></article><footer>E</footer>',
            'html {font-size:larger} section {font:larger/1 serif} p {font-size:smaller}'
            .'article {font-size:15px} footer {font:italic medium/1.5 monospace}', '');
        self::assertSame([23, 19, 15, 13, 16], array_column($pages[0], 'fontSizePx'));
    }

    public function testRelativePageSizesAndBoxOverridesUseTheWinningParentSize(): void
    {
        $html = '<style>@page {font:larger/1.5 serif; size:12em 5lh; margin:1lh;'
            .'@top-left {content:"A";font:italic smaller/1 Helvetica} @top-right {content:"B";font-size:medium}}'
            .'@page :first {font-size:x-large!important; font-size:small} html {font-size:25px}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertEquals(new Paper(288, 180, 36), $flow->paper);
        self::assertSame([20, 16], array_column($flow->marginsFor('', 0)['boxes'], 'font-size'));
        self::assertSame([25, 16], array_column($flow->marginsFor('', 1)['boxes'], 'font-size'));
    }

    public function testRelativeKeywordsStayWithinTheSupportedPixelRange(): void
    {
        self::assertSame(1, FontSizeKeyword::Smaller->pixels(1));
        self::assertSame(3, FontSizeKeyword::Smaller->pixels(3));
        self::assertSame(19200, FontSizeKeyword::Larger->pixels(16000));
        self::assertSame(16000, FontSizeKeyword::Smaller->pixels(19200));
        $this->expectException(InvalidArgumentException::class);
        FontSizeKeyword::Larger->pixels(16001);
    }

    #[TestWith(['<p style="width:medium">X</p>'])]
    #[TestWith(['<p style="line-height:large">X</p>'])]
    #[TestWith(['<p style="font:small/larger Times">X</p>'])]
    #[TestWith(['<p style="font-size:math">X</p>'])]
    #[TestWith(['<p style="font-size:xxxx-large">X</p>'])]
    #[TestWith(['<p style="font-size:120%">X</p>'])]
    #[TestWith(['<p style="font-size:small;line-height:1.5">X</p>'])]
    #[TestWith(['<html style="font-size:16001px;line-height:10px"><p style="font-size:larger">X</p>'])]
    public function testUnsupportedUsesAndFractionalLengthsRemainInvalid(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
