<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MaximumHeightTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:120px 100px; margin:0}';

    public function testHeightLimitFixture(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/height-limits-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([[['Receipt', 20, 34], ['2 items', 10, 84], ['Total 42', 10, 104]]], $this->lines($pages));
        self::assertEquals(new Rectangle('000080', 10, 68, 200, 2), $pages[0][1]);
        self::assertEquals(new Rectangle('add8e6', 10, 70, 200, 20), $pages[0][5]);
        self::assertEquals(new Rectangle('90ee90', 10, 90, 200, 40), $pages[0][7]);
    }

    #[TestWith(['height:120px;max-height:40px', 40])]
    #[TestWith(['height:100%;max-block-size:50%', 40])]
    #[TestWith(['block-size:100%;max-height:62.5%', 50])]
    #[TestWith(['height:70px;max-height:1px;min-height:30px', 30])]
    #[TestWith(['height:25px;max-height:50px;min-block-size:60px', 60])]
    #[TestWith(['height:65px;max-height:20px;max-block-size:none', 65])]
    #[TestWith(['height:70px;max-block-size:2lh!important;max-height:none', 40])]
    #[TestWith(['height:30px;max-height:50vh', 30])]
    #[TestWith(['height:70px;max-height:25vh', 25])]
    public function testHeightLimitsMatchFixedSizes(string $style, int $height): void
    {
        $doc = static fn (string $rule) => Pdf::html('<style>'.self::SHEET.'body {height:80px}'
            .'div {'.$rule.'} p {height:100%;background:green}</style><div><p>A</p></div>')->output();
        self::assertSame($doc('height:'.$height.'px'), $doc($style));
    }

    #[TestWith(['max-height:80px'])]
    #[TestWith(['max-height:40%;max-block-size:0%'])]
    #[TestWith(['max-height:20px;min-height:auto'])]
    #[TestWith(['max-height:0;min-height:20px'])]
    public function testAutomaticHeightDoesNotFillTheMaximum(string $rule): void
    {
        $pages = $this->pages('<div><p>A</p></div>B', 'div {'.$rule.'}p {height:100%;background:red}', self::SHEET);
        self::assertSame([[['A', 0, 14], ['B', 0, 34]]], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 0, 0, 120, 20), $pages[0][0]);
    }

    #[TestWith(['html {max-height:19%}'])]
    #[TestWith(['body {max-block-size:0}'])]
    #[TestWith(['body {height:60px} div {max-height:30%}'])]
    #[TestWith(['div {max-height:29px;box-sizing:border-box;padding:5px}'])]
    #[TestWith(['div {max-height:23px;box-sizing:border-box;border:2px solid}'])]
    #[TestWith(['div {max-height:20px;display:flow-root} p {margin-bottom:1px}'])]
    #[TestWith(['div {max-height:20px} p {min-height:21px}'])]
    #[TestWith(['div {max-height:20px} p {height:21px}'])]
    public function testAutomaticHeightRejectsOverflow(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $this->pages('<div><p>A</p></div>', $css, self::SHEET);
    }

    #[TestWith(['<p>A</p><p>B</p>', 'p {margin-block:15px}', 40])]
    #[TestWith(['<p>A</p><p>B</p>', 'p {margin-top:5px;break-before:page}', 45])]
    #[TestWith(['<p>A</p><p>B</p>', 'p {page:one} p + p {page:two}', 40])]
    #[TestWith(['A<br>B<br>C<br>D<br>E', '', 100])]
    #[TestWith(['A<p>B</p>C', 'p {margin-block:5px}', 65])]
    public function testMaximumHeightAcrossSheets(string $body, string $css, int $limit): void
    {
        $rules = '@page {size:120px 45px;margin:0}'.$css;
        $input = '<div>'.$body.'</div>';
        $doc = static fn (string $style) => Pdf::html('<style>'.$rules.'div {'.$style.'}</style>'.$input)->output();
        self::assertSame($doc(''), $doc('max-height:'.$limit.'px'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $doc('max-height:'.($limit - 1).'px');
    }

    #[TestWith([48, 120, ['111222', '333 444 555666 777 888']])]
    #[TestWith([120, 48, ['111 222 333444 555 666', '777888']])]
    public function testCoverReflowUsesTheFinalLineBreaks(int $first, int $next, array $expected): void
    {
        $pages = '@page {size:'.$next.'px 60px;margin:0}@page:first {size:'.$first.'px 40px}';
        $body = '<div>111 222 333 444 555 666 777 888</div>';
        $this->assertPdfPages($pages.'html, div {max-height:80px}', $body, $expected);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        Pdf::html('<style>'.$pages.'body {max-height:79px}</style>'.$body);
    }

    public function testNestedLimitsUseSeparateContentBoxes(): void
    {
        $css = 'html {max-height:70%} body {max-height:70px} div {max-height:50px;padding:10px}'
            .'p {max-height:20px;margin-bottom:10px}';
        $body = '<div><p>A</p>B</div>';
        $pages = $this->pages($body, $css, self::SHEET);
        self::assertSame([[['A', 10, 24], ['B', 10, 54]]], $this->lines($pages));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $this->pages($body, $css.'body {max-height:69px}', self::SHEET);
    }

    public function testEmptyBlocksRespectTheLimit(): void
    {
        $input = '<div></div><p>A</p>';
        $css = 'div {max-height:0;min-height:25px;box-sizing:border-box;padding:4px}';
        self::assertSame([[['A', 0, 39]]], $this->lines($this->pages($input, $css, self::SHEET)));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $this->pages($input, $css.'body {max-height:44px}', self::SHEET);
    }

    #[TestWith(['max-height:0', '<div></div>'])]
    #[TestWith(['max-height:0', '<div><section></section></div>'])]
    #[TestWith(['max-height:50%', '<article><div><section></section></div></article>'])]
    #[TestWith(['max-block-size:0%', '<article><div><section></section></div></article>'])]
    public function testZeroMaximumSkipsTheEmptyBlockWhenNamingTheFirstPage(string $limit, string $empty): void
    {
        $rules = '@page {size:200px;margin:0}@page Cover {size:120px 100px}';
        $html = '<style>'.$rules.'article {height:0} div {page:Blank;height:80px;'.$limit.'}'
            .'section {height:100%} p {page:Cover}</style>'.$empty.'<p>X</p>';
        self::assertEquals([new Paper(120, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['max-height:0%', ''])]
    #[TestWith(['max-height:0;min-height:20px', ''])]
    #[TestWith(['max-block-size:25%', 'body {height:80px}'])]
    public function testAPositiveHeightStillSelectsTheChildsPage(string $limit, string $css): void
    {
        $html = '<style>'.self::SHEET.'@page Label {size:140px 100px}'.$css.'div {height:80px;'.$limit.'}'
            .'section {page:Label;height:100%}</style><div><section></section></div>';
        self::assertEquals([new Paper(140, 100, 0)], Pdf::html($html)->papers);
    }

    #[TestWith(['max-height:none'])]
    #[TestWith(['max-block-size:none'])]
    #[TestWith(['max-height:10px;max-block-size:none'])]
    #[TestWith(['max-block-size:0;max-height:none'])]
    public function testResettingTheRootMaximumLeavesBodyMarginsUnchanged(string $style): void
    {
        $doc = static fn (string $css) => Pdf::html('<style>@page {size:100px 20px;margin:0}'
            .'body {margin-bottom:5px}'.$css.'</style>A')->output();
        self::assertSame($doc(''), $doc('html {'.$style.'}'));
    }

    public function testResettingTheRootMaximumPreservesOtherRootDimensions(): void
    {
        $css = 'html {width:80px;max-height:0;max-block-size:none} body {background:yellow} p {background:red}';
        [$page] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertEquals(new Rectangle('ff0000', 0, 0, 80, 20), $page[0]);
    }

    #[TestWith(['', 40])]
    #[TestWith(['', 59])]
    #[TestWith(['@page :first {width:80px}', 59])]
    #[TestWith(['@page :first {width:120px}', 59])]
    public function testDiscardedMarginCannotReduceAChildBelowItsMinimum(string $page, int $limit): void
    {
        $css = '@page {size:96px 60px;margin:0}'.$page.'div {min-height:60px;background:yellow} p+p {margin-top:30px}';
        $html = '<section><div><p>A</p><p>B</p></div></section>';
        $this->assertPdfPages($css.'section {max-height:60px}', $html, ['A', 'B']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $this->pages($html, 'section {max-height:'.$limit.'px}', $css);
    }

    #[TestWith(['', 60])]
    #[TestWith(['C', 80])]
    #[TestWith(['<p style="break-before:page">C</p>', 80])]
    public function testRestoredHeightCountsOnlyInsideTheExtendedBlockAndItsParents(string $after, int $height): void
    {
        $css = '@page {size:96px 60px;margin:0} section {min-height:60px} div {max-height:40px} p+p {margin-top:30px}';
        $html = '<section><div><p>A</p><p>B</p></div></section>'.$after;
        $doc = static fn (string $rule) => Pdf::html('<style>'.$css.'body {'.$rule.'}</style>'.$html)->output();
        self::assertSame($doc(''), $doc('max-height:'.$height.'px'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Content exceeds the block's maximum height.");
        $doc('max-height:'.($height - 1).'px');
    }

    public function testGeneratedBlockHeightLimit(): void
    {
        $css = 'p {height:80px}p::before {content:"A";display:block;height:100%;max-block-size:50%}';
        self::assertSame([[['A', 0, 14], ['B', 0, 54]]], $this->lines($this->pages('<p>B</p>', $css, self::SHEET)));
    }

    #[TestWith(['span {max-block-size:20px}'])]
    #[TestWith(['p {max-height:auto}'])]
    #[TestWith(['html {max-height:-1%}'])]
    #[TestWith(['p {max-height:1.5px}'])]
    #[TestWith(['body {height:99px} p {max-height:50%}'])]
    #[TestWith(['p {height:50px;max-height:19px}'])]
    public function testInvalidMaximumHeights(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.self::SHEET.$rules.'</style><p><span>A</span></p>');
    }
}
