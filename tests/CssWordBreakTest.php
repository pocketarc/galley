<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class CssWordBreakTest extends PaginationTestCase
{
    private const string PAGE = '@page {size:72px 125px;margin:0}';

    public static function upstreamValues(): iterable
    {
        $path = __DIR__.'/../proof/wpt/css/css-text/parsing/word-break-';
        foreach (['valid' => 7, 'invalid' => 8] as $kind => $count) {
            $html = file_get_contents($path.$kind.'.html');
            self::assertIsString($html);
            self::assertSame($count, preg_match_all('/test_'.$kind.'_value\("word-break", "([^"]+)"\)/', $html, $matches));
            foreach ($matches[1] as $value) {
                yield $value => [$value, $kind === 'valid' && !in_array($value, ['keep-hangul', 'manual', 'auto-phrase'], true)];
            }
        }
    }

    #[DataProvider('upstreamValues')]
    public function testUpstreamKeywords(string $value, bool $supported): void
    {
        if (!$supported) {
            $this->expectException(InvalidArgumentException::class);
        }
        $css = 'body {font-size:20px;overflow-wrap:normal;word-break:'.$value.'}';
        [$page] = $this->pages('ID ABCDEF', $css, self::PAGE);
        self::assertSame($value === 'break-all' ? ['ID ABC', 'DEF'] : ['ID', 'ABCDEF'], array_column($page, 'text'));
    }

    public function testTheHeadingWrapsAtTheLastFittingLetterAndKeepsItsOriginalBookmark(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/css-word-break-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['ID ABC', 0, 18]], [
            ['DEF123', 0, 18], ['ID', 0, 43], ['ABCDEF', 0, 68], ['12345678', 0, 93], ['9', 0, 118],
        ]], $this->lines($pages));
        self::assertFalse($pages[0][0]->spaceAfter);
        self::assertSame([false, true, false, false, false], array_column($pages[1], 'spaceAfter'));
        self::assertEquals(['background' => [new Rectangle('ffff00', 48, 3, 24, 20)]], $pages[0][0]->decorations());
        self::assertEquals(['background' => [new Rectangle('ffff00', 0, 3, 24, 20)]], $pages[1][0]->decorations());
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'H2', 'P', 'P'], $this->structure($bytes, [1, 3]));
        self::assertStringContainsString('/Title <'.bin2hex('id abcdef123').'>', $bytes);
        preg_match_all('/<([0-9a-f]+)> Tj/', $bytes, $text);
        self::assertSame('ID ABCDEF123ID ABCDEF123456789', hex2bin(implode('', $text[1])));
    }

    #[TestWith(['normal', ['ID', 'ABCDEF']])]
    #[TestWith(['initial', ['ID', 'ABCDEF']])]
    #[TestWith(['keep-all', ['ID', 'ABCDEF']])]
    #[TestWith(['break-word', ['ID', 'ABCDEF']])]
    #[TestWith(['inherit', ['ID ABC', 'DEF']])]
    #[TestWith(['unset', ['ID ABC', 'DEF']])]
    #[TestWith(['BrEaK-All', ['ID ABC', 'DEF']])]
    public function testInlineOverridesInheritOrResetTheBlockValue(string $value, array $expected): void
    {
        $css = 'html {font-size:20px;word-break:break-all} span {word-break:'.$value.'!important}';
        $body = 'ID <span style="word-break:break-all">AB<b>CDE</b>F</span>';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertSame($expected, array_column($page, 'text'));
    }

    #[TestWith(['A<br>BC DEFG', ['A', 'BC', 'DEFG']])]
    #[TestWith(['A<wbr>BC DEFG', ['ABC', 'DEFG']])]
    #[TestWith(['AB<wbr>CDEFG', ['AB', 'CDEFG']])]
    public function testWrappingRulesOnBreakElementsLeaveTheBreakAndSurroundingTextUnchanged(
        string $body,
        array $expected,
    ): void {
        $css = 'body {font:20px Courier;overflow-wrap:normal} br, wbr {word-break:break-all;overflow-wrap:anywhere}';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertSame($expected, array_column($page, 'text'));
    }

    public function testTheCommonAncestorControlsTheBoundaryBetweenInlines(): void
    {
        $body = 'ID <span>ABC</span><span>DEF</span>';
        $css = 'body {font-size:20px;overflow-wrap:normal}';
        [$page] = $this->pages($body, $css.'span {word-break:break-all}', self::PAGE);
        self::assertSame(['ID AB', 'CDEF'], array_column($page, 'text'));
        [$page] = $this->pages($body, $css.'body {word-break:break-all} span {word-break:normal}', self::PAGE);
        self::assertSame(['ID ABC', 'DEF'], array_column($page, 'text'));
    }

    #[TestWith(['ID 12A789', ['ID 12A', '789']])]
    #[TestWith(['ID 123456', ['ID 123', '456']])]
    #[TestWith(['ID AB_CD', ['ID AB_', 'CD']])]
    #[TestWith(['ID AB&amp;CD', ['ID AB&', 'CD']])]
    #[TestWith(['ID AB.CD', ['ID A', 'B.CD']])]
    #[TestWith(['ID ABC!', ['ID AB', 'C!']])]
    #[TestWith(['ID AB&nbsp;CD', ['ID A', 'B CD']])]
    #[TestWith(['ID A<wbr>BCDEF', ['ID ABC', 'DEF']])]
    #[TestWith(['ID A&#8203;BCDEF', ['ID ABC', 'DEF']])]
    public function testBreakAllAddsOnlyLetterAndNumberBoundaries(string $body, array $expected): void
    {
        $css = 'body {font-size:20px;word-break:break-all;overflow-wrap:normal}';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertSame($expected, array_column($page, 'text'));
    }

    public function testAnywhereCanBreakAtPunctuationAndOverridesKeepAll(): void
    {
        $body = '<p>ID AB.CD</p><p>ID ABCDEF</p>';
        $css = 'body {font-size:20px;line-break:anywhere;overflow-wrap:normal} p {word-break:break-all}'
            .'p + p {word-break:keep-all}';
        [$page] = $this->pages($body, $css, self::PAGE);
        self::assertSame(['ID AB.', 'CD', 'ID ABC', 'DEF'], array_column($page, 'text'));
    }

    #[TestWith(['keep-all', 'ABCDEFG'])]
    #[TestWith(['break-all', '.......'])]
    #[TestWith(['normal', 'ABCDEFG'])]
    public function testEmergencySplitsRemainAvailable(string $value, string $text): void
    {
        $css = 'body {font-size:20px;word-break:'.$value.';word-wrap:anywhere}';
        [$page] = $this->pages($text, $css, self::PAGE);
        self::assertSame([substr($text, 0, 6), substr($text, 6)], array_column($page, 'text'));
    }

    public function testBreakWordOverridesOverflowWrapRegardlessOfOrder(): void
    {
        $css = 'body {font-size:20px} p {word-break:break-word;overflow-wrap:normal!important}'
            .'p + p {word-wrap:normal!important;word-break:break-word}';
        [$page] = $this->pages('<p>A BCDEFGH</p><p>ABCDEFG</p>', $css, self::PAGE);
        self::assertSame(['A', 'BCDEFG', 'H', 'ABCDEF', 'G'], array_column($page, 'text'));
    }

    public function testBreakAllUsesTheWidthOfEachGlyph(): void
    {
        $css = 'p {font:20px Times;word-break:break-all;width:30px;overflow-wrap:normal}';
        [$page] = $this->pages('<p>iiii WWW</p>', $css, self::PAGE);
        self::assertSame(['iiii', 'W', 'W', 'W'], array_column($page, 'text'));
    }

    #[TestWith(['p {word-break:break-word;overflow-wrap:normal} span {word-break:initial}'])]
    #[TestWith(['p {word-break:break-all;white-space:nowrap}'])]
    #[TestWith(['p {word-break:break-word;white-space:pre}'])]
    #[TestWith(['p {word-break:keep-all;overflow-wrap:normal}'])]
    #[TestWith(['p {overflow-wrap:normal}', 'A<br style="overflow-wrap:anywhere;word-break:break-all">ABCDEFG'])]
    #[TestWith(['p {overflow-wrap:normal}', 'A<wbr style="overflow-wrap:anywhere;word-break:break-all">ABCDEFG'])]
    #[TestWith(['p {word-break:break-all;overflow-wrap:normal}', '.......'])]
    #[TestWith(['p {word-break:break-/**/all}'])]
    #[TestWith(['@page {word-break:normal}'])]
    #[TestWith(['@page {@top-left {word-break:initial}}'])]
    public function testInvalidStylesAndUnbreakableLinesAreRejected(string $css, string $text = 'ABCDEFG'): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::PAGE.'body {font-size:20px}'.$css.'</style><p><span>'.$text.'</span></p>');
    }
}
