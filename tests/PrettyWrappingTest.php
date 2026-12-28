<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Pdf;

final class PrettyWrappingTest extends PaginationTestCase
{
    private const string CSS = 'html{font:20px/24px Courier;text-wrap:pretty} p{width:17ch}';
    private const string STATION = '<p>We are all at the same train station</p>';
    private const string HARBOR = 'A clear view of the little harbor from the top floor';
    private const string CARD = '<p>Next stop Ide&shy;ntity card</p>';

    #[TestWith(['html{text-wrap:pretty}'])]
    #[TestWith(['body{text-wrap:wrap pretty}'])]
    #[TestWith(['p{text-wrap:pretty wrap}'])]
    #[TestWith(['p{text-wrap-style:PRETTY}'])]
    #[TestWith(['p{text-wrap:nowrap pretty;white-space:normal}'])]
    #[TestWith(['p{text-wrap:pretty nowrap;text-wrap-mode:wrap}'])]
    #[TestWith(['p{--wrap:pretty;text-wrap:var(--wrap)}'])]
    #[TestWith(['body{text-wrap-style:pretty} p{text-wrap-style:inherit}'])]
    #[TestWith(['body{text-wrap:pretty} p{text-wrap:unset}'])]
    #[TestWith(['p{text-wrap-style:pretty!important;text-wrap:balance}'])]
    #[TestWith(['@supports (text-wrap:pretty) and (text-wrap-style:pretty) {p{text-wrap:pretty}}'])]
    public function testPrettyWrappingFollowsTheCascade(string $rule): void
    {
        [$page] = $this->pages(self::STATION, 'html{font:20px Courier} p{width:17ch}'.$rule, '');
        self::assertSame(['We are all at', 'the same train', 'station'], array_column($page, 'text'));
    }

    public function testPrettyWrappingLeavesRoomAtTheEndOfTheParagraph(): void
    {
        $body = '<p>Next stop Main Street</p>';
        $css = self::CSS.'p{width:14ch}';
        [$pretty] = $this->pages($body, $css, '');
        [$balanced] = $this->pages($body, $css.'p{text-wrap:balance}', '');
        self::assertSame(['Next stop Main', 'Street'], array_column($pretty, 'text'));
        self::assertSame(['Next stop', 'Main Street'], array_column($balanced, 'text'));
    }

    public function testPrettyWrappingImprovesAnUnevenPairAboveTheFinalLine(): void
    {
        [$short] = $this->pages(self::STATION, self::CSS.'p{text-wrap:avoid-short-last-line}', '');
        [$pretty] = $this->pages(self::STATION, self::CSS, '');
        self::assertSame(['We are all at the', 'same train', 'station'], array_column($short, 'text'));
        self::assertSame(['We are all at', 'the same train', 'station'], array_column($pretty, 'text'));
    }

    public function testAnEarlierBreakAvoidsAnOptionalHyphen(): void
    {
        $css = self::CSS.'p{width:14ch}';
        [$plain] = $this->pages(self::CARD, $css.'p{text-wrap:auto}', '');
        [$pretty] = $this->pages(self::CARD, $css, '');
        self::assertSame(['Next stop Ide-', 'ntity card'], array_column($plain, 'text'));
        self::assertSame(['Next stop', 'Identity card'], array_column($pretty, 'text'));
    }

    public function testPrettyWrappingAddsNoNewHyphens(): void
    {
        [$page] = $this->pages('<p>Just one more red en&shy;velope here</p>', self::CSS.'p{width:14ch}', '');
        self::assertSame(['Just one more', 'red envelope', 'here'], array_column($page, 'text'));
    }

    public function testFourLinesCanChangeAtTheEndOfALongParagraph(): void
    {
        $prefix = str_repeat('We are all at the ', 15);
        [$page] = $this->pages('<p>'.$prefix.self::HARBOR.'</p>', self::CSS, '');
        self::assertSame([...array_fill(0, 15, 'We are all at the'),
            'A clear view', 'of the little', 'harbor from the', 'top floor'], array_column($page, 'text'));
    }

    #[TestWith(['<br>', 'normal'])]
    #[TestWith(['&#10;', 'pre-line'])]
    public function testEachForcedBreakStartsANewGroup(string $break, string $space): void
    {
        $body = '<p>Next stop Main St'.$break.'Next stop Ide&shy;ntity card</p>';
        [$page] = $this->pages($body, self::CSS.'p{width:14ch;white-space:'.$space.'}', '');
        self::assertSame(['Next stop', 'Main St', 'Next stop', 'Identity card'], array_column($page, 'text'));
    }

    #[TestWith(['text-wrap:wrap'])]
    #[TestWith(['text-wrap:initial'])]
    #[TestWith(['text-wrap-style:initial'])]
    #[TestWith(['text-wrap-style:stable'])]
    public function testTheShorthandResetsTheWrappingStyle(string $rule): void
    {
        [$page] = $this->pages(self::STATION, self::CSS.'p{'.$rule.'}', '');
        self::assertSame(['We are all at the', 'same train', 'station'], array_column($page, 'text'));
    }

    #[TestWith(['text-wrap:nowrap pretty'])]
    #[TestWith(['text-wrap:pretty nowrap'])]
    #[TestWith(['text-wrap:nowrap;text-wrap-style:pretty'])]
    public function testPrettyWrappingRespectsNoWrap(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowrap');
        $this->pages(self::STATION, self::CSS.'p{'.$rule.'}', '');
    }

    public function testAWholeWordStaysTogetherWhenItFits(): void
    {
        [$page] = $this->pages('<p>ABCDEFGHIJKLMN Z</p>', self::CSS.'p{width:14ch}', '');
        self::assertSame(['ABCDEFGHIJKLMN', 'Z'], array_column($page, 'text'));
    }

    public function testTheFinalLinesKeepTheirFontChanges(): void
    {
        $body = '<p>We are all at <b>the same</b> train station</p>';
        [$page] = $this->pages($body, self::CSS, '');
        self::assertSame('the same train', $page[1]->text);
        self::assertSame(Font::CourierBold, $page[1]->font);
        self::assertSame([8 => Font::Courier], $page[1]->fontChanges);
    }

    public function testAListMarkerUsesPartOfTheFirstLine(): void
    {
        $css = self::CSS.'ol{padding:0;list-style:"1 " inside} li{width:16ch}';
        $pages = $this->pages('<ol><li>Next stop Ide&shy;ntity card</li></ol>', $css, '@page{margin:0}');
        self::assertSame([[['Next stop', 24, 18], ['Identity card', 0, 42]]], $this->lines($pages));
    }

    public function testAFirstLineIndentReducesTheAvailableWidth(): void
    {
        $pages = $this->pages(self::CARD, self::CSS.'p{width:16ch;text-indent:2ch}', '@page{margin:0}');
        self::assertSame([[['Next stop', 24, 18], ['Identity card', 0, 42]]], $this->lines($pages));
    }

    #[TestWith(['pre-wrap'])]
    #[TestWith(['break-spaces'])]
    public function testPrettyWrappingRespectsTabStops(string $space): void
    {
        $css = self::CSS.'p{width:14ch;white-space:'.$space.';tab-size:4}';
        [$page] = $this->pages('<p>Next stop Main&#9;St</p>', $css, '');
        self::assertSame(['Next stop ', 'Main St'], array_column($page, 'text'));
        self::assertSame([4 => 36], $page[1]->tabAdjustments);
    }

    public function testPreservedSpacesSurviveNewBreaks(): void
    {
        [$page] = $this->pages(self::CARD, self::CSS.'p{width:14ch;white-space:pre-wrap}', '');
        self::assertSame(['Next stop ', 'Identity card'], array_column($page, 'text'));
    }

    public function testAParagraphCanContinueOnANarrowerPage(): void
    {
        $css = 'html{font:20px/24px Courier;text-wrap:pretty}';
        $paper = '@page{size:72px 96px;margin:0} @page :first{size:168px 24px}';
        $pages = $this->pages('<p>Next stop Main St</p>', $css, $paper);
        self::assertSame([[['Next stop', 0, 18]], [['Main', 0, 18], ['St', 0, 42]]], $this->lines($pages));
    }

    public function testPrettyWrappingPreservesThePageBreakLimits(): void
    {
        $pages = $this->pages('<p>'.self::HARBOR.'</p>', self::CSS.'p{widows:2;orphans:2}', '@page{size:204px 72px;margin:0}');
        self::assertSame(['A clear view', 'of the little'], array_column($pages[0], 'text'));
        self::assertSame(['harbor from the', 'top floor'], array_column($pages[1], 'text'));
    }

    public function testALaterErrorStillAllowsAPageBreak(): void
    {
        $css = 'html{font:20px/24px Courier;text-wrap:pretty} span{white-space:nowrap}';
        $paper = '@page{size:96px 72px;margin:0} @page :first{size:60px 24px}';
        $body = '<p>Next <span>Gate 12</span> <span>Row 5</span></p>';
        self::assertSame([[['Next', 0, 18]], [['Gate 12', 0, 18], ['Row 5', 0, 42]]],
            $this->lines($this->pages($body, $css, $paper)));
    }

    public function testALongParagraphStartsStreamingBeforeTheLastLine(): void
    {
        $text = str_repeat('ABC ', 100_000).'Z';
        $lines = (new LineBreaker(Font::Courier, 20))->wrap($text, 48, false, wrapStyle: 'pretty');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame('ABC', $lines->current()[0]);
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testPrettyWrappingMatchesTheReference(): void
    {
        $path = __DIR__.'/../proof/fixtures/pretty-wrapping-';
        $test = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        self::assertSame($this->lines($this->pages($ref, '', '')), $this->lines($this->pages($test, '', '')));
    }

    public function testThePdfRetainsEveryWord(): void
    {
        $bytes = Pdf::html('<style>'.self::CSS.'</style><p>'.self::HARBOR.'</p>')->output();
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame(self::HARBOR, hex2bin(implode('', $text[1])));
    }

    public function testTheLeaderStaysWithItsLabel(): void
    {
        $css = self::CSS.'p{width:14ch}p::after{content:leader(dotted) "12"}';
        [$page] = $this->pages('<p>Next stop Main St</p>', $css, '');
        self::assertSame(['Next stop Main', 'St..........12'], array_column($page, 'text'));
    }

    public function testPrettyWrappingUsesTheWidthOfEachGlyph(): void
    {
        $css = self::CSS.'p{font:15px Helvetica;width:101px;text-align:right}';
        $pages = $this->pages('<p>Next stop Main St</p>', $css, '@page{margin:0}');
        self::assertSame([[['Next stop', 37.64, 13], ['Main St', 50.15, 32]]], $this->lines($pages));
    }

    #[TestWith(['at&#160;the'])]
    #[TestWith(['<span>at the</span>'])]
    public function testAnUnbreakableSpanStaysOnOneLine(string $phrase): void
    {
        $body = str_replace('at the', $phrase, self::STATION);
        [$page] = $this->pages($body, self::CSS.'span{white-space:nowrap}', '');
        self::assertSame(['We are all at the', 'same train', 'station'], array_column($page, 'text'));
    }

    public function testPrettyWrappingKeepsTheOriginalLineCount(): void
    {
        foreach (Font::cases() as $face) {
            $breaker = new LineBreaker($face, 16);
            foreach (range(92, 236, 12) as $width) {
                $plain = iterator_to_array($breaker->wrap(self::HARBOR, $width, false));
                $pretty = iterator_to_array($breaker->wrap(self::HARBOR, $width, false, wrapStyle: 'pretty'));
                self::assertCount(count($plain), $pretty);
                self::assertSame(self::HARBOR, implode(' ', array_column($pretty, 0)));
            }
        }
    }

    public function testPrettyWrappingLeavesAStandaloneMarkerInPlace(): void
    {
        $css = self::CSS.'ol{padding:0;list-style:"1234567 " inside} li{width:10ch}';
        [$page] = $this->pages('<ol><li>Next stop Main St</li></ol>', $css, '');
        self::assertSame(['', 'Next stop', 'Main St'], array_column($page, 'text'));
    }
}
