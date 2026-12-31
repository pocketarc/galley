<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class OverflowWrapTest extends PaginationTestCase
{
    private const string COLUMN = 'html {font-size:20px} p {width:6ch}';

    #[TestWith([''])]
    #[TestWith(['overflow-wrap:break-word'])]
    #[TestWith(['overflow-wrap:ANYWHERE'])]
    #[TestWith(['word-wrap:break-word'])]
    #[TestWith(['word-wrap:anywhere'])]
    #[TestWith(['word-wrap:normal;overflow-wrap:break-word'])]
    #[TestWith(['overflow-wrap:anywhere!important;word-wrap:normal'])]
    public function testTheLastSpaceOrMarkerTakesPriorityOverSplittingAWord(string $rule): void
    {
        $css = self::COLUMN.'p {'.$rule.'}';
        $pages = $this->pages('<p>ID ABCDEF<br>A BCDEFGH<br>BOX-<wbr>123456</p>', $css, '@page {margin:0}');
        self::assertSame(['ID', 'ABCDEF', 'A', 'BCDEFG', 'H', 'BOX-', '123456'], array_column($pages[0], 'text'));
    }

    #[TestWith(['overflow-wrap:normal'])]
    #[TestWith(['word-wrap:NoRmAl'])]
    #[TestWith(['overflow-wrap:initial'])]
    #[TestWith(['word-wrap:initial'])]
    #[TestWith(['overflow-wrap:break-word;word-wrap:normal'])]
    #[TestWith(['word-wrap:normal!important;overflow-wrap:anywhere'])]
    public function testAWordThatIsTooWideAfterAnOrdinaryBreakFails(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The word is too wide to fit on one line.');
        Pdf::html('<style>'.self::COLUMN.'div {'.$rule.'}</style><div><p>ID ABC<b>DEFG</b></p></div>');
    }

    #[TestWith(['initial'])]
    #[TestWith(['inherit'])]
    #[TestWith(['unset'])]
    public function testRootResetsSelectNormal(string $keyword): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::COLUMN.'html {overflow-wrap:break-word;word-wrap:'.$keyword.'}</style><p>ABCDEFG</p>');
    }

    #[TestWith(['normal'])]
    #[TestWith(['inherit'])]
    #[TestWith(['unset'])]
    public function testAnInlineCanInheritTheBlockRule(string $keyword): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::COLUMN.'p {word-wrap:normal} span {overflow-wrap:anywhere;word-wrap:'.$keyword.'}'
            .'</style><p><span>ABCDEFG</span></p>');
    }

    public function testNestedTextCanRestoreEmergencyBreaksAfterATextWrapReset(): void
    {
        $css = self::COLUMN.'body {overflow-wrap:normal} p {white-space:nowrap} span {text-wrap:wrap;word-wrap:anywhere}';
        $body = '<p><span>ABC<b>DEFGHIJKL</b></span></p>';
        $pages = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame(['ABCDEF', 'GHIJKL'], array_column($pages[0], 'text'));
        self::assertSame(Font::CourierBold, $pages[0][1]->font);
    }

    public function testNormalAllowsMarkersAndExplicitCharacterBreaks(): void
    {
        $css = self::COLUMN.'html {overflow-wrap:normal} p + p {line-break:anywhere}';
        $body = '<p>BOX-<wbr>123456<br>OK</p><p>ID ABCDEFG</p>';
        $pages = $this->pages($body, $css, '@page {margin:0}');
        self::assertSame(['BOX-', '123456', 'OK', 'ID ABC', 'DEFG'], array_column($pages[0], 'text'));
    }

    #[TestWith([4, 'break-word', 'normal', ['ABC', 'DEF']])]
    #[TestWith([3, 'normal', 'anywhere', ['AB', 'CDE', 'F']])]
    public function testTheParentControlsBreaksBetweenSiblingSpans(
        int $width,
        string $parent,
        string $child,
        array $expected,
    ): void {
        $css = 'html {font-size:20px} p {width:'.$width.'ch;overflow-wrap:'.$parent.'} span {overflow-wrap:'.$child.'}';
        $pages = $this->pages('<p><span>ABC</span><span>DEF</span></p>', $css, '@page {margin:0}');
        self::assertSame($expected, array_column($pages[0], 'text'));
    }

    #[TestWith([25])]
    #[TestWith([50])]
    public function testAWordCanFitOnTheWiderSheetAfterTheCover(int $height): void
    {
        $paper = '@page {size:96px 75px;margin:0} @page:first {size:60px '.$height.'px}';
        $css = 'html {font-size:20px;word-wrap:normal} p {text-indent:1ch}';
        $body = '<p>Next ABCDEFGH Box 2</p>';
        $pages = $this->pages($body, $css, $paper);
        self::assertSame([[['Next', 12, 18]], [['ABCDEFGH', 0, 18], ['Box 2', 0, 43]]], $this->lines($pages));
        $this->assertPdfPages($paper.$css, $body, ['Next', 'ABCDEFGHBox 2']);
    }

    public function testTheNextSectionStartsOnTheRightAfterMovingAWordOffTheCover(): void
    {
        $paper = '@page {size:96px 75px;margin:0} @page:first {size:60px 50px} @page Notes:left {height:25px}';
        $css = 'html {font-size:20px;overflow-wrap:normal} div {page:Notes;height:50px}';
        $this->assertPdfPages($paper.$css, '<p>Next ABCDEFGH</p><div>Notes</div>', ['Next', 'ABCDEFGH', 'Notes']);
    }

    #[TestWith([60])]
    #[TestWith([84])]
    public function testTheWordStillHasToFitOnTheSecondSheet(int $width): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The word is too wide to fit on one line.');
        Pdf::html('<style>@page {size:'.$width.'px 75px;margin:0} @page:first {size:60px 50px}'
            .'html {font-size:20px;overflow-wrap:normal}</style><p>Next ABCDEFGH</p>');
    }

    public function testProportionalTextUsesItsActualAdvance(): void
    {
        $html = '<style>p {font:20px Times;width:30px;overflow-wrap:normal}</style><p>iiii WWW</p>';
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read(str_replace('WWW', 'iiii', $html), new Paper())));
        self::assertSame(['iiii', 'iiii'], array_column($lines, 'text'));
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    #[TestWith(['<p style="overflow-wrap:normal;text-indent:1ch">ABCDEF</p>'])]
    #[TestWith(['<p style="overflow-wrap:normal;letter-spacing:1px">ABCDEF</p>'])]
    #[TestWith(['<p style="overflow-wrap:normal">AA<wbr>ABCDEFG</p>'])]
    #[TestWith(['<p style="white-space:nowrap;overflow-wrap:anywhere">AA BB CC</p>'])]
    #[TestWith(['<p style="overflow-wrap:normal"><span style="white-space:nowrap"><b style="text-wrap:wrap">ABCDEFG</b></span></p>'])]
    #[TestWith(['<p style="overflow-wrap:break-word"><span style="word-wrap:normal">ABCDEFG</span></p>'])]
    public function testUnbreakableContentStillHasToFit(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::COLUMN.'</style>'.$body);
    }

    #[TestWith(['p {overflow-wrap:auto}'])]
    #[TestWith(['span {word-wrap:break-all}'])]
    #[TestWith(['p {overflow-wrap:break-/**/word}'])]
    #[TestWith(['p {overflow-wrap:anywhere normal}'])]
    #[TestWith(['p {word-wrap:revert}'])]
    #[TestWith(['@page {overflow-wrap:normal}'])]
    #[TestWith(['@page {@top-left {word-wrap:initial}}'])]
    public function testUnsupportedRulesFailBeforeMediaMatching(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p>A</p>');
    }
}
