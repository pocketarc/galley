<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\DeferredLabel;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\MarginLayout;
use PocketArc\Galley\Layout\OpeningPagination;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use ReflectionProperty;
use WeakMap;

final class MarginBoxBorderTest extends PaginationTestCase
{
    #[TestWith(['@top-center', 'content:"X";font-size:15px;border-bottom:solid calc(.5em)', ''])]
    #[TestWith(['@top-left', 'content:"";font-size:15px;border-right:solid calc(.5em)', ''])]
    #[TestWith(['@top-center', 'content:counter(page);font-size:15px;border-block:solid calc(.5em)', ''])]
    #[TestWith(['@top-center', 'content:counter(pages);font-size:15px;border-block:solid calc(.5em)', ''])]
    #[TestWith(['@top-center', 'content:"X";border-bottom:solid calc(30px + 3px)', ''])]
    #[TestWith(['@top-center', 'content:"X";border-bottom:solid calc(10px);padding-top:50%', ''])]
    #[TestWith(['@top-center', 'content:counter(page);border-bottom:solid calc(30px)', ''])]
    #[TestWith(['@top-left', 'content:"";border-right:solid calc(100px + 11px)', ''])]
    #[TestWith(['@top-center', 'content:counter(pages);border-bottom:solid calc(2px)', 'Cover'])]
    #[TestWith(['@top-center', 'content:"X";font-size:16px;border-bottom:solid calc(.5em)', 'Cover'])]
    #[TestWith(['@top-center', 'content:"X";font-size:15px;border-bottom:none calc(.5em)', 'Cover'])]
    #[TestWith(['@top-center', 'font-size:15px;border-bottom:solid calc(.5em)', 'Cover'])]
    public function testAnOptionalCoverChecksItsActiveMarginBorders(string $box, string $style, string $page): void
    {
        $this->assertOptionalCover($box, $style, $page);
    }

    private function assertOptionalCover(string $box, string $style, string $page, string $after = 'A'): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'.$box.' {'.$style.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><div></div>'.$after;
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        $pdf = Pdf::html($html);
        self::assertSame($page === '' ? 120 : 110, $pdf->papers[0]->widthPx);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), $pdf->output());
        }
    }

    #[TestWith(['counter(pages)', 5, ''])]
    #[TestWith(['counter(pages)', 9, 'Cover'])]
    #[TestWith(['counter(pages, decimal-leading-zero)', 17, ''])]
    #[TestWith(['counter(pages, decimal-leading-zero)', 18, 'Cover'])]
    #[TestWith(['counter(pages, upper-roman)', 4, ''])]
    #[TestWith(['counter(pages, lower-roman)', 4, ''])]
    #[TestWith(['counter(pages, lower-roman)', 8, 'Cover'])]
    #[TestWith(['counter(pages, upper-alpha)', 4, ''])]
    #[TestWith(['"W" counter(pages)', 23, ''])]
    #[TestWith(['"W" counter(pages)', 24, 'Cover'])]
    #[TestWith(['"W" string(title)', 15, ''])]
    #[TestWith(['"W" string(title)', 16, 'Cover'])]
    #[TestWith(['"W " counter(pages)', 28, ''])]
    #[TestWith(['counter(page) "/" counter(pages)', 22, ''])]
    #[TestWith(['"w" counter(pages)', 23, '', 'text-transform:uppercase'])]
    #[TestWith(['"W" counter(pages)', 21, 'Cover', 'text-transform:lowercase'])]
    #[TestWith(['"W " counter(pages)', 31, '', 'word-spacing:2px;letter-spacing:1px'])]
    #[TestWith(['"W " counter(pages)', 29, 'Cover', 'word-spacing:2px;letter-spacing:-1px'])]
    public function testDeferredLabelsUseTheirOwnGlyphWidths(string $content, int $width, string $page, string $extra = ''): void
    {
        $this->assertOptionalCover('@top-center',
            'content:'.$content.';font-family:Helvetica;font-size:16px;width:'.$width.'px;'.$extra, $page);
    }

    #[TestWith(['', 'Cover'])]
    #[TestWith(['counter(pages)', 'Cover'])]
    #[TestWith(['string(title)', ''])]
    public function testOnlyNamedStringsLimitTheNumberOfZeroAdvanceSpaces(string $suffix, string $page): void
    {
        $literal = str_repeat("\u{00a0}", 65536).'X';
        $this->assertOptionalCover('@top-center',
            'content:"'.$literal.'" '.$suffix.';font:20px Courier;word-spacing:-12px;width:24px', $page);
    }

    public function testAOnePageCountCanUseANarrowerRomanNumeral(): void
    {
        $this->assertOptionalCover('@top-center',
            'content:counter(pages, lower-roman);font-family:Helvetica;font-size:16px;width:4px', 'Cover', '');
    }

    public function testTheDecimalFallbackCanFitWhenTheLastRomanNumeralDoesNot(): void
    {
        $content = MarginContent::parse('counter(pages, upper-roman)', []);
        $breaker = new LineBreaker(Font::Helvetica, 16);
        $label = new DeferredLabel($breaker, TextTransform::None, null, 36, $content->fragments([], null, true));
        self::assertSame([3999, 4000], iterator_to_array(DeferredLabel::counts([$label], 3999), false));
        self::assertSame($breaker->advanceIfFits('4000', 36000), $label->measure(4000)[0]);
        $this->expectException(InvalidArgumentException::class);
        $label->measure(3999);
    }

    #[TestWith([20])]
    #[TestWith([5000])]
    public function testAnOversizedLiteralStopsMeasurementBeforeTheSymbolicCounter(int $length): void
    {
        $parts = static function () use ($length): iterable {
            $content = MarginContent::parse("\x1f0\x1f counter(pages, symbols(\x1f1\x1f))", [str_repeat('W', $length), 'X']);
            foreach ($content->fragments([], null, true) as $fragment) {
                self::assertIsString($fragment);
                yield $fragment;
            }
        };
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The text in the page margin must fit on one line');
        new DeferredLabel(new LineBreaker(Font::Helvetica, 16), TextTransform::None, null, 110, $parts());
    }

    public function testALongLiteralIsMeasuredOnceForAllSymbolicCounts(): void
    {
        $text = str_repeat('W', 1000);
        $content = MarginContent::parse("\x1f0\x1f counter(pages, symbols(\x1f1\x1f))", [$text, 'X']);
        $breaker = new LineBreaker(Font::Helvetica, 16);
        $label = new DeferredLabel($breaker, TextTransform::None, null, 18000, $content->fragments([], null, true));
        $counts = iterator_to_array(DeferredLabel::counts([$label], 0), false);
        self::assertSame([...range(1, 61), 100, 1000], $counts);
        self::assertStringNotContainsString($text, serialize($label));
        foreach ($counts as $count) {
            $suffix = $count <= 60 ? str_repeat('X', $count) : strval($count);
            self::assertSame($breaker->advanceIfFits($text.$suffix, 18000000), $label->measure($count)[0]);
        }
    }

    public function testCyclicCountersRepeatTogetherAtTheirLeastCommonMultiple(): void
    {
        $labels = [];
        foreach (["\x1f0\x1f \x1f1\x1f", "\x1f0\x1f \x1f1\x1f \x1f2\x1f"] as $symbols) {
            $content = MarginContent::parse('counter(pages, symbols(cyclic '.$symbols.'))', ['W', 'i', 'M']);
            $labels[] = new DeferredLabel(new LineBreaker(Font::Helvetica, 16), TextTransform::None,
                null, 110, $content->fragments([], null, true));
        }
        self::assertSame(range(9, 14), iterator_to_array(DeferredLabel::counts($labels, 9), false));
    }

    public function testAnOversizedCyclicSymbolFallsBackToDecimal(): void
    {
        $this->assertOptionalCover('@top-center',
            'content:counter(pages, symbols(cyclic "'.str_repeat('W', 61).'"));font:16px Helvetica;width:9px', 'Cover');
    }

    #[TestWith(['counter(pages)', 9, '', '', ''])]
    #[TestWith(['counter(pages)', 18, '', '', 'Cover'])]
    #[TestWith(['counter(pages)', 9, '', '', '', 'p:last-child {padding-left:5vw}', 15])]
    #[TestWith(['counter(pages, upper-roman)', 5, '', '', '', 'p:last-child {padding-left:5vw}', 15])]
    #[TestWith(['counter(pages, lower-roman)', 8, '', 'text-transform:uppercase', '', 'p:last-child {padding-left:5vw}', 15])]
    #[TestWith(['string(title)', 5, 'string-set:title counter(pages, upper-roman)', '', '', 'p:last-child {padding-left:5vw}', 15])]
    #[TestWith(['counter(pages, symbols(cyclic "W"))', 9, '', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['counter(pages, symbols(cyclic "W" "M"))', 12, '', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['counter(pages, symbols(cyclic "W" "i")) counter(pages, symbols(cyclic "i" "W"))',
        18, '', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title)', 9, 'string-set:title counter(pages, symbols(cyclic "W"))', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['"w" counter(pages)', 22, '', 'text-transform:capitalize', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['"w" string(title)', 14, 'string-set:title counter(pages, symbols(cyclic ""))', 'text-transform:capitalize', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title)', 22, 'string-set:title "w" counter(pages)', 'text-transform:capitalize', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['counter(pages, decimal-leading-zero)', 18, '', '', '', 'p:last-child {padding-left:5vw}', 105])]
    #[TestWith(['string(title)', 9, 'string-set:title counter(pages)', '', '', 'p:last-child {padding-left:5vw}', 15])]
    #[TestWith(['string(title)', 18, 'string-set:title counter(pages, decimal-leading-zero)', '', '', 'p:last-child {padding-left:5vw}', 105])]
    #[TestWith(['string(title)', 30, 'string-set:title "WW"', '', ''])]
    #[TestWith(['string(title)', 30, 'string-set:title "WW"', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title)', 14, 'string-set:title "w"', 'text-transform:capitalize', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title) counter(pages)', 39, 'string-set:title "WW"', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title)', 39, 'string-set:title "WW" counter(pages)', '', '', 'p:last-child {padding-left:5vw}'])]
    #[TestWith(['string(title)', 31, 'string-set:title "WW"', '', 'Cover'])]
    #[TestWith(['counter(pages, upper-alpha)', 10, '', 'text-transform:lowercase', 'Cover'])]
    #[TestWith(['counter(pages, symbols("W" "X"))', 9, '', '', ''])]
    public function testTheFinalMarginLabelMustFit(
        string $content, int $width, string $block, string $label, string $page, string $extra = '', int $paragraphs = 9,
    ): void {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:'.$content.';width:'.$width.'px;'.$label.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);'.$block.'} p {break-before:page}'.$extra;
        $html = '<html lang="tr"><style>'.$css.'</style><div></div>'.str_repeat('<p>A</p>', $paragraphs);
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        $control = $page === '' ? str_replace('page:Cover;', '', $html) : str_replace('calc(12px - 10vw)', '1px', $html);
        self::assertSame(Pdf::html($control)->output(), Pdf::html($html)->output());
    }

    #[TestWith(['"WW"', 31])]
    #[TestWith(['counter(pages, lower-roman)', 4])]
    #[TestWith(['counter(pages, upper-roman)', 9])]
    #[TestWith(['counter(pages, symbols(cyclic "W" "i"))', 4])]
    public function testALaterLayoutErrorStillSurfacesWhenTheOpeningTitleFits(string $title, int $width): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:string(title);width:'.$width.'px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title '.$title.'}'
            .'p {break-before:page} p:last-child {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div>'.str_repeat('<p>A</p>', 9);
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html($html);
    }

    #[TestWith(['counter(pages, symbols(cyclic "W" "i"))', 'counter(pages, symbols(cyclic "i" "W"))', ''])]
    #[TestWith(['counter(pages, symbols(cyclic "W" "i"))', 'counter(pages, symbols(cyclic "W" "i"))', 'Cover'])]
    #[TestWith(['string(title)', 'counter(pages, symbols(cyclic "i" "W"))', ''])]
    #[TestWith(['string(title)', 'counter(pages, symbols(cyclic "W" "i"))', 'Cover'])]
    public function testAllMarginBoxesNeedACommonPageCount(string $left, string $right, string $page): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-left {font:16px Helvetica;content:'.$left.';width:9px}'
            .'@top-right {font:16px Helvetica;content:'.$right.';width:9px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title counter(pages, symbols(cyclic "W" "i"))}'
            .'p {break-before:page} p:last-child {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div>'.str_repeat('<p>A</p>', 9);
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['counter(pages)', 'text-align:left', ''])]
    #[TestWith(['counter(pages)', 'text-align:right', 'Cover'])]
    #[TestWith(['counter(pages)', 'text-align:center', 'Cover'])]
    #[TestWith(['counter(pages)', 'text-align:right;text-align-last:left', ''])]
    #[TestWith(['counter(pages)', 'text-align:left;padding-left:1px', 'Cover'])]
    #[TestWith(['counter(pages, symbols(cyclic "" "W"))', 'text-align:left', 'Cover'])]
    #[TestWith(['"W " counter(pages)', 'text-align-last:justify', ''])]
    public function testADeferredLabelMustStartInsideTheSheet(string $content, string $style, string $page): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-left {font:16px Helvetica;content:'.$content.';width:40px;text-indent:-1px;'.$style.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} p {break-before:page} p:last-child {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div>'.str_repeat('<p>A</p>', 9);
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['first', '', ''])]
    #[TestWith(['start', '', ''])]
    #[TestWith(['last', '', ''])]
    #[TestWith(['first', 'div {string-set:title "i"}', ''])]
    #[TestWith(['last', 'div {string-set:title "i"}', 'Cover'])]
    #[TestWith(['first-except', '', 'Cover'])]
    public function testMetadataCanDetermineTheTitleBeforeLayoutYieldsASheet(string $position, string $extra, string $page): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:string(title, '.$position.');width:30px}}'
            .'title {string-set:title content()} div {page:Cover;border-top:solid calc(12px - 10vw)}'
            .'p {padding-left:5vw}'.$extra;
        $html = '<title>WW</title><style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['section', 'content()', true, '', 'WW'])]
    #[TestWith(['span', 'content()', true, '', 'WW'])]
    #[TestWith(['section', 'content()', false, '', 'WW'])]
    #[TestWith(['span', 'content()', false, '', 'WW'])]
    #[TestWith(['section', 'content() "W"', false, '', 'W'])]
    #[TestWith(['span', '"W" content()', false, '', 'W'])]
    #[TestWith(['section', 'content()', false, 'Cover'])]
    #[TestWith(['span', 'content()', false, 'Cover'])]
    #[TestWith(['section', '"WW" content()', false, ''])]
    #[TestWith(['span', '"WW" content()', false, ''])]
    public function testAnOpeningTitleCanEndOnALaterSheet(
        string $tag, string $title, bool $complete, string $page, string $prefix = 'i',
    ): void {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:string(title);width:30px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} '.$tag.' {string-set:title '.$title.'}'
            .'p {break-before:page} .late {padding-left:5vw}';
        $end = '</'.$tag.'>';
        $html = '<style>'.$css.'</style><'.$tag.'><div></div><p>'.$prefix.'</p>'.($complete ? $end : '')
            .str_repeat('<p>i</p>', 2).'<p class="late">A</p>'.($complete ? '' : $end);
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['min-width:31px;max-width:31px;text-indent:50%', ''])]
    #[TestWith(['min-width:31px;max-width:30px;text-indent:50%', ''])]
    #[TestWith(['min-width:32px;max-width:32px;text-indent:50%', 'Cover'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:1%', ''])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:0.000000000000000001%', ''])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:-0.000000000000000001%', ''])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:5.000000000000000001%', ''])]
    #[TestWith(['max-width:5px;margin-left:14px;text-indent:calc(0.000000000000000001% - 14px)', 'Cover'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:calc(50% - 0.000000000000000001%)', ''])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:0.0000000000000000000000%', 'Cover'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:1% hanging', ''])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:50%', 'Cover'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:64%', 'Cover'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:calc(1% - 1%)', ''])]
    #[TestWith(['min-width:24px;max-width:26px;text-indent:calc(50% - 20%)', ''])]
    #[TestWith(['min-width:24px;max-width:30px;text-indent:calc(50% - 20%)', 'Cover'])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 15px)', ''])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 32px)', 'Cover'])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 50px)', 'Cover'])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 65px)', ''])]
    #[TestWith(['text-align:left;text-indent:-1px', ''])]
    #[TestWith(['text-align:left;text-indent:-10%', ''])]
    #[TestWith(['text-align:left;text-indent:calc(20% - 1px - 20%)', ''])]
    #[TestWith(['text-align:left;text-indent:calc(10% - 12px)', ''])]
    #[TestWith(['text-align:left;max-width:20px;text-indent:calc(10% - 3px)', ''])]
    #[TestWith(['text-align:left;max-width:30px;text-indent:calc(10% - 3px)', 'Cover'])]
    #[TestWith(['text-align:left;max-width:30px;text-indent:calc(10% - 3px);box-sizing:border-box;padding-right:10px', ''])]
    #[TestWith(['text-align:left;max-width:30px;text-indent:calc(10% - 3px);box-sizing:border-box;border-right:solid 10px', ''])]
    #[TestWith(['text-align:left;max-width:20px;text-indent:calc(10% - 3px);margin-left:1px', 'Cover'])]
    #[TestWith(['text-align:left;min-width:30px;text-indent:-10%;padding-left:2px', ''])]
    #[TestWith(['text-align:left;margin-right:90px;text-indent:calc(10% - 3px)', ''])]
    #[TestWith(['text-align:left;text-indent:calc(10% - 3px)', '', 'X', 'min-width:90px'])]
    #[TestWith(['text-align:left;text-indent:calc(10% - 3px)', '', 'X', 'min-width:70px', 'left', 'center'])]
    #[TestWith(['text-align:left;text-indent:-56px', '', 'X', '', 'center'])]
    #[TestWith(['text-align:left;text-indent:-111px', '', 'X', '', 'right', 'left'])]
    #[TestWith(['text-align:center;max-width:20px;text-indent:-20px', ''])]
    #[TestWith(['text-align:right;max-width:20px;text-indent:-20px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-10%;padding-left:12px', 'Cover'])]
    #[TestWith(['text-align:right;text-align-last:left;text-indent:-1px', ''])]
    #[TestWith(['text-align:left;text-indent:-1px;margin-left:1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px;padding-left:1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px;border-left:solid 1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px hanging', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:calc(50% - 1px)', 'Cover'])]
    #[TestWith(['text-align:center;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align:left;text-align-last:right;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align-last:justify;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align-last:justify;text-indent:-1px', '', 'X Y'])]
    public function testAnUnfinishedTitleDoesNotHideAFixedIndent(
        string $style, string $page, string $text = 'X', string $neighbor = '',
        string $position = 'left', string $other = 'right',
    ): void {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-'.$position.' {content:"'.$text.'";'.$style.'}'
            .'@top-'.$other.' {content:string(title);'.$neighbor.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title content()}'
            .'p {break-before:page} .late {padding-left:5vw}';
        $html = '<style>'.$css.'</style><section><div></div><p>i</p><p>i</p><p class="late">A</p></section>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['1.5%', '1.5%', ''])]
    #[TestWith(['2%', '2%', ''])]
    #[TestWith(['2%', '5%', 'Cover'])]
    #[TestWith(['2%', '2%', 'Cover', 'max-width:50px'])]
    #[TestWith(['10%', '10%', 'Cover'])]
    #[TestWith(['1.5%', '1.5%', '', '', 'center'])]
    #[TestWith(['5%', '5%', '', '', 'center'])]
    #[TestWith(['10%', '10%', 'Cover', '', 'center'])]
    public function testNeighboringIndentsNeedCompatibleWidths(
        string $left, string $other, string $page, string $style = '', string $position = 'right',
    ): void {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-left {content:"X" string(title);text-indent:'.$left.';'.$style.'}'
            .'@top-'.$position.' {content:"X" string(title);text-indent:'.$other.';'.$style.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title content()}'
            .'p {break-before:page} .late {padding-left:5vw}';
        $html = '<style>'.$css.'</style><section><div></div><p>i</p><p>i</p><p class="late">A</p></section>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['w', 16, 'Cover'])]
    #[TestWith([' w', 23, ''])]
    #[TestWith([' w', 24, 'Cover'])]
    #[TestWith(['w w', 35, ''])]
    public function testCapitalizationAfterAnUnfinishedTitle(string $suffix, int $width, string $page): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:string(title) "'.$suffix.'";text-transform:capitalize;width:'.$width.'px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title content()}'
            .'p {break-before:page} .late {padding-left:5vw}';
        $html = '<style>'.$css.'</style><section><div></div><p>i</p><p>i</p><p class="late">A</p></section>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
    }

    #[TestWith([10])]
    #[TestWith([64])]
    public function testEquivalentSheetsSharePaginationForDeferredLabels(int $count): void
    {
        $pages = $blocks = '';
        for ($i = 0; $i < $count; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px 140px;@top-center {content:counter(pages);font:16px Helvetica;width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'p {border-top:solid calc(12px - 10vw)}</style>'.$blocks;
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial, $count): OpeningPagination {
                ++$calls;
                $result = OpeningPagination::measure($trial);
                self::assertTrue($result->complete);
                self::assertSame($count, $result->completedPages);

                return $result;
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame(1, $calls);
        self::assertEquals([new Paper(120, 140, 0, 40)], Pdf::html($html)->papers);
    }

    #[TestWith(['string(title)', 'page'])]
    #[TestWith(['string(title)', 'chapter'])]
    #[TestWith(['counter(chapter)', 'chapter'])]
    public function testSharedPaginationKeepsEachPagesOwnCounters(string $label, string $counter): void
    {
        $css = '@page {size:110px 140px;margin:40px 0 0;@top-center {content:'.$label.';font:16px Helvetica;width:9px}}'
            .'@page First {counter-set:'.$counter.' 10} @page Second {counter-set:'.$counter.' 2}'
            .'@page Third {counter-reset:'.$counter.' 10;counter-increment:'.$counter.' 1}'
            .'@page Wide {counter-set:'.$counter.' 10;@top-center {width:40px}}'
            .'@page Tall {size:110px 150px} @page Narrow {size:100px 140px}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title counter('.$counter.')}';
        $html = '<!doctype html><style>'.$css.'</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function (string $name) use (&$calls, $trial): OpeningPagination {
                $calls[] = $name;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        self::assertFalse($resolver->reservesSpace($block, pageName: 'First'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Wide'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Second'));
        self::assertFalse($resolver->reservesSpace($block, pageName: 'Third'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Tall'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Narrow'));
        self::assertSame($label === 'counter(chapter)' ? [] : ['First', 'Tall', 'Narrow'], $calls);
    }

    #[TestWith(['word-spacing:4px'])]
    #[TestWith(['font-size:22px'])]
    #[TestWith(['letter-spacing:2px'])]
    public function testASharedTitleUsesTheFontAndSpacingOfEachBox(string $style): void
    {
        $html = '<!doctype html><style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-center {content:string(title);font:16px Helvetica;width:14px}}'
            .'@page First {@top-center {'.$style.'}} @page Second {size:110px 140px}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title "i i"}</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        self::assertFalse($resolver->reservesSpace($block, pageName: 'First'));
        self::assertTrue($resolver->reservesSpace($block, pageName: 'Second'));
        self::assertSame(1, $calls);
    }

    public function testOpeningAssignmentsKeepEachTitleAndPositionSeparate(): void
    {
        $html = '<!doctype html><style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-center {font:16px Helvetica;width:9px}}'
            .'@page First {@top-center {content:string(title)}} @page Last {@top-center {content:string(title, last)}}'
            .'@page Short {@top-center {content:string(short)}} @page Late {@top-center {content:string(late)}}'
            .'@page Start {@top-center {content:string(late, start)}} @page Missing {@top-center {content:string(missing)}}'
            .'div {border-top:solid calc(12px - 10vw);string-set:title "WW", short "i"}'
            .'p {string-set:title "i", late "WW"}</style><div></div>A<p>B</p>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        foreach (['First' => false, 'Last' => true, 'Short' => true, 'Late' => false, 'Start' => true, 'Missing' => true] as $name => $fits) {
            self::assertSame($fits, $resolver->reservesSpace($block, pageName: $name), $name);
        }
        self::assertSame(1, $calls);
    }

    #[TestWith(['section'])]
    #[TestWith(['span'])]
    public function testOnlyTheTextOfARunningTitleIsSharedAcrossPageCounters(string $tag): void
    {
        $title = str_repeat('WW ', 128).'W';
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;@top-center {content:string(title)}}'
            .$tag.' {string-set:title content() counter(page)}</style><'.$tag.'>'.$title.'</'.$tag.'>';
        $pagination = OpeningPagination::measure(Flow::read($html, new Paper()));
        self::assertTrue($pagination->complete);
        $content = MarginContent::parse('string(title)', []);
        $titles = $pagination->titles;
        $cache = new ReflectionProperty($titles, 'openingText');
        foreach ([1, 23, 456] as $page) {
            $counters = ['page' => $page, 'pages' => $pagination->completedPages];
            $strings = $titles->openingValues($counters, $pagination->completedPages);
            self::assertNull($content->text($counters, $strings, 10));
            self::assertSame($title.$page, $content->text($counters, $strings));
            self::assertSame($cache->getValue($titles), $cache->getValue($strings));
            self::assertCount(1, $cache->getValue($titles));
        }
    }

    #[TestWith([1, 128, false])]
    #[TestWith([9, 128, false])]
    #[TestWith([9, 2, true])]
    #[TestWith([32, 128, false])]
    #[TestWith([9, 2, false, 'neighbor'])]
    #[TestWith([9, 128, false, 'neighbor'])]
    #[TestWith([9, 2, false, 'prefix'])]
    #[TestWith([9, 128, false, 'prefix'])]
    #[TestWith([9, 1, false, 'spacing'])]
    #[TestWith([9, 128, false, 'spacing'])]
    #[TestWith([9, 1, false, 'font'])]
    #[TestWith([9, 1, false, 'name'])]
    #[TestWith([9, 128, false, 'name'])]
    #[TestWith([9, 2, false, 'suffix'])]
    public function testOnlyABoundedNumberOfPageSizesRetainRunningTitles(
        int $sizes, int $words, bool $varyWidth, string $variation = '',
    ): void
    {
        $pages = $blocks = '';
        $assignments = [];
        for ($i = 0; $i < 32; ++$i) {
            $width = $variation === 'prefix' ? 24 : ($varyWidth ? 9 + $i : 9);
            $name = in_array($variation, ['name', 'suffix'], true) ? 't'.$i : 'title';
            $assignments[$name] = $name.' content()'.($variation === 'suffix' ? ' "'.$i.'"' : '');
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i % $sizes).'px;counter-set:unused '.$i.';'
                .($variation === 'neighbor' ? '@top-left {content:"'.$i.'"}' : '')
                .'@top-center {content:'.($variation === 'prefix' ? '"'.$i.'" ' : '').'string('.$name.');'
                .($variation === 'spacing' ? 'word-spacing:'.$i.'px;' : '')
                .($variation === 'font' ? 'font-size:'.(10 + $i % 24).'px;line-height:36px;' : '')
                .'color:'.sprintf('#%06x', $i).';width:'.$width.'px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'section {string-set:'.implode(', ', $assignments).'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.str_repeat('WW ', $words).'</section>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $titles = new WeakMap();
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$calls, $trial, $titles): OpeningPagination {
                self::assertCount(0, $titles);
                ++$calls;
                $result = OpeningPagination::measure($trial);
                $titles[$result->titles] = true;

                return $result;
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertSame($sizes, $calls);
        self::assertCount(0, $titles);
    }

    #[TestWith(['section'])]
    #[TestWith(['span'])]
    public function testNestedTitlesShareOverlappingPassages(string $tag): void
    {
        $pages = $nested = '';
        for ($i = 0; $i < 48; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px 140px;@top-center {content:string(t'.$i.');width:9px}}';
            $nested .= '<'.$tag.' style="string-set:t'.$i.' content()">'.($tag === 'span' ? $i.' ' : '<div>'.$i.'</div>');
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'body {font:1px/1px Courier} aside {border-top:solid calc(12px - 10vw)}</style><aside></aside>'
            .$nested.str_repeat('WW ', 24576).str_repeat('</'.$tag.'>', 48);
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static fn () => OpeningPagination::measure($trial));
        $block = $document->querySelector('aside');
        gc_collect_cycles();
        $before = memory_get_usage();
        for ($i = 0; $i < 48; ++$i) {
            self::assertFalse($resolver->reservesSpace($block, pageName: 'Cover'.$i));
        }
        gc_collect_cycles();
        self::assertLessThan(3 * 1024 * 1024, memory_get_usage() - $before);
    }

    public function testEquivalentSheetsReuseAllNineMarginLabels(): void
    {
        $boxes = '@top-left {content:'.str_repeat('counter(page, symbols(cyclic "")) " " ', 1024).'}'
            .'@top-center {content:string(title);width:9px}';
        $positions = ['top-right', 'bottom-left', 'bottom-center', 'bottom-right', 'left-top', 'left-middle', 'left-bottom'];
        foreach ($positions as $i => $position) {
            $boxes .= '@'.$position.' {content:"'.$i.'"}';
        }
        $pages = '';
        for ($i = 0; $i < 12; ++$i) {
            $pages .= '@page Cover'.$i.' {counter-set:unused '.$i.'}';
        }
        $html = '<!doctype html><style>@page {size:150px 200px;margin:40px 20px;'.$boxes.'}'.$pages
            .'div {border-top:solid calc(12px - 10vw);string-set:title "WW"}</style><div></div>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $calls = 0;
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use ($trial, &$calls): OpeningPagination {
                ++$calls;

                return OpeningPagination::measure($trial);
            });
        $block = $document->querySelector('div');
        $labels = new ReflectionProperty($resolver, 'openingLabels');
        $seen = [];
        for ($i = 0; $i < 12; ++$i) {
            self::assertFalse($resolver->reservesSpace($block, pageName: 'Cover'.$i));
            $cache = $labels->getValue($resolver);
            foreach ((new ReflectionProperty($cache, 'measurements'))->getValue($cache) as $label) {
                if ($label instanceof DeferredLabel) {
                    $seen[spl_object_id($label)] = $label;
                }
            }
            if ($i === 0) {
                $initial = count($seen);
                self::assertGreaterThan(0, $initial);
            }
            self::assertCount($initial, $seen);
        }
        self::assertSame(1, $calls);
    }

    public function testDistinctTitlesShareLongPassagesAcrossSheetSizes(): void
    {
        $pages = $blocks = '';
        $assignments = [];
        for ($i = 0; $i < 32; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i).'px;@top-center {content:string(t'.$i.');width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
            $assignments[] = 't'.$i.' content() "'.$i.'"';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0}'.$pages
            .'section {font:1px/2px Courier;string-set:'.implode(', ', $assignments).'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.str_repeat('<div>'.str_repeat('WW ', 4096).'</div>', 6).'</section>A';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $retained = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$retained, $trial): OpeningPagination {
                $retained[] = memory_get_usage();

                return OpeningPagination::measure($trial);
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertCount(32, $retained);
        self::assertLessThan(1024 * 1024, $retained[31] - $retained[10]);
    }

    #[TestWith(['label'])]
    #[TestWith(['mixed'])]
    #[TestWith(['title'])]
    #[TestWith(['label', true])]
    #[TestWith(['mixed', true])]
    #[TestWith(['title', true])]
    public function testPageSizesShareTheFragmentsOfAnInheritedCounterLabel(string $source, bool $varySpacing = false): void
    {
        $label = str_repeat('counter(page, symbols(cyclic "")) " " ', 1024);
        $left = match ($source) {
            'label' => $label,
            'mixed' => $label.'string(title)',
            'title' => 'string(other)',
            default => self::fail($source),
        };
        $other = $source === 'title' ? ', other '.$label : '';
        $pages = $blocks = '';
        for ($i = 0; $i < 40; ++$i) {
            $pages .= '@page Cover'.$i.' {size:110px '.(140 + $i).'px;'
                .($varySpacing ? '@top-left {word-spacing:'.$i.'px}' : '')
                .'@top-center {content:string(title);width:9px}}';
            $blocks .= '<p style="page:Cover'.$i.'"></p>';
        }
        $html = '<!doctype html><style>@page {size:120px 140px;margin:40px 0 0;@top-left {content:'.$left.'}}'
            .$pages.'section {string-set:title content()'.$other.'} p {border-top:solid calc(12px - 10vw)}</style>'
            .'<section>'.$blocks.'WW</section>';
        $document = HTMLDocument::createFromString($html);
        $trial = Flow::read(str_replace('calc(12px - 10vw)', '1px', $html), new Paper());
        $retained = [];
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => null, null,
            static function () use (&$retained, $trial): OpeningPagination {
                $retained[] = memory_get_usage();

                return OpeningPagination::measure($trial);
            });
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
        self::assertCount(40, $retained);
        self::assertLessThan(4 * 1024 * 1024, $retained[39] - $retained[9]);
    }

    public function testInvariantTitlesNeedOneMeasurementAcrossAllPageCounts(): void
    {
        $prefix = str_repeat('counter(page, symbols(cyclic "")) " " ', 1024);
        $html = '<style>@page {size:110px 140px;margin:40px 0 0;'
            .'@top-left {content:'.$prefix.'string(title)} @top-right {content:counter(pages, lower-alpha);width:1px}}'
            .'p {string-set:title counter(chapter)}</style><p>A</p>';
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];
        $layout = new MarginLayout(null);
        $pagination = OpeningPagination::measure($flow);
        $strings = $pagination->titles->openingValues([], $pagination->completedPages);
        $title = $layout->openingLabel($boxes['top-left'], $strings->fragments('title', 'first'));
        $label = $layout->openingLabel($boxes['top-left'])->withTitles(['title first' => $title]);
        $neighbor = $layout->openingLabel($boxes['top-right']);
        $fixed = new ReflectionProperty($label, 'fixed');
        $misses = $trials = 0;
        foreach (DeferredLabel::counts([$label, $neighbor], 0) as $pages) {
            if ($fixed->getValue($label) === null) {
                self::assertSame(1, ++$misses);
            }
            $label->measure($pages, ['chapter' => 1]);
            ++$trials;
        }
        self::assertSame(8191, $trials);
        self::assertSame(1, $misses);
        self::assertSame(1, $label->measure(1, ['chapter' => 1])[1]);
        self::assertSame(2, $label->measure(1, ['chapter' => 10])[1]);
        $variable = $layout->openingLabel($boxes['top-left'], MarginContent::parse('counter(pages)', [])->fragments([], null, true));
        $rebound = $label->withTitles(['title first' => $variable]);
        self::assertSame(1, $rebound->measure(1)[1]);
        self::assertSame(2, $rebound->measure(10)[1]);
    }

    public function testAnImpossiblePageCountFailsBeforeOpeningLayout(): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {font:16px Helvetica;content:counter(pages);width:5px}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><div></div>A');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()), static fn () => self::fail());
        self::assertSame('', $resolver->resolve($document->documentElement, $document->body, ''));
    }

    public function testTheMarginBoxOnARequiredCoverStillNeedsWholePixels(): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {content:"X";font-size:15px;border-bottom:solid calc(.5em)}}'
            .'div {page:Cover;border-top:solid calc(10vw)}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('whole number of pixels');
        Pdf::html('<style>'.$css.'</style><div></div>A');
    }

    #[TestWith(['@bottom-center {content:counter(pages)}'])]
    #[TestWith(['@top-right {content:counter(pages)}'])]
    #[TestWith(['@top-left {content:string(chapter)}'])]
    public function testAnUnknownLabelDoesNotHideAnOversizedBorder(string $neighbor): void
    {
        $css = '@page {size:120px 180px;margin:40px 0} @page Cover {size:110px 180px;'
            .'@top-center {content:"X";border-bottom:solid calc(33px)} '.$neighbor.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><div></div>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['@top-center {content:counter(pages);border-bottom:solid calc(41px)}'])]
    #[TestWith(['@top-center {content:counter(pages);border-bottom:solid calc(33px)}'])]
    #[TestWith(['@top-center {content:string(title);border-left:solid calc(111px)}'])]
    #[TestWith(['@top-left {content:string(title);border-right:solid calc(56px)} @top-center {content:""}'])]
    #[TestWith(['@top-right {content:counter(pages)} @top-center {content:"X";width:1px}'])]
    #[TestWith(['@top-right {content:counter(pages)} @top-center {content:"X";max-width:1px}'])]
    #[TestWith(['@top-center {content:"X";border-left:solid 108px} @top-right {content:counter(pages)}'])]
    #[TestWith(['@top-center {content:"X";border-left:solid 92px} @top-right {content:counter(pages)}'])]
    #[TestWith(['@top-center {content:"X";border-left:solid 107px;text-indent:-100%} @top-right {content:string(title)}'])]
    #[TestWith(['@top-center {content:"X";border-left:solid 100px;text-indent:50%} @top-right {content:string(title)}'])]
    #[TestWith(['@top-center {content:counter(pages);width:1px}'])]
    #[TestWith(['@top-center {content:"X" string(title);border-bottom:solid 33px}'])]
    #[TestWith(['@top-left {content:string(chapter);min-width:56px} @top-center {content:""}'])]
    #[TestWith(['@left-top {content:"X";border-top:solid 98px} @left-bottom {content:string(title)}'])]
    #[TestWith(['@left-top {content:counter(pages)} @left-middle {content:"X";border-right:solid calc(38px)}'])]
    #[TestWith(['@left-top {content:string(title);padding-top:101%}'])]
    #[TestWith(['@top-left-corner {content:string(title);padding-left:41px}'])]
    #[TestWith(['@top-left {content:"X";margin-left:-41px} @top-right {content:string(title)}'])]
    #[TestWith(['@top-right {content:"X";margin-right:-41px} @top-left {content:string(title)}'])]
    #[TestWith(['@left-top {content:"X";margin-top:-41px} @left-bottom {content:string(title)}'])]
    #[TestWith(['@right-bottom {content:"X";margin-bottom:-41px} @right-top {content:string(title)}'])]
    #[TestWith(['@top-center {content:"X";margin-left:-96px} @top-right {content:string(title)}'])]
    #[TestWith(['@left-middle {content:"X";margin-bottom:-91px} @left-top {content:string(title)}'])]
    #[TestWith(['@top-left {content:string(title);margin-left:-41px} @top-right {content:"X"}'])]
    public function testUnknownLabelsStillNeedRoomForTheirBoxes(string $rules): void
    {
        $css = '@page {size:200px 180px;margin:40px} @page Cover {size:190px 180px;'.$rules.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><div></div>A';
        self::assertSame('', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
    }

    #[TestWith(['@top-center {content:counter(pages);border-bottom:solid 20px}'])]
    #[TestWith(['@top-center {content:string(chapter);border-bottom:solid 40px}'])]
    #[TestWith(['@top-left {content:string(chapter);min-width:55px} @top-center {content:""}'])]
    #[TestWith(['@top-center {content:"X";border-bottom:solid 20px} @top-right {content:counter(pages)}'])]
    #[TestWith(['@top-left {content:"X";border-left:solid 45px} @top-center {content:string(title)}'])]
    #[TestWith(['@top-center {content:"X";border-left:solid 105px;text-indent:-100%} @top-right {content:string(title)}'])]
    #[TestWith(['@left-top {content:"X";border-top:solid 80px} @left-bottom {content:string(title)}'])]
    #[TestWith(['@top-left {content:"X";margin-left:-40px} @top-right {content:string(title)}'])]
    #[TestWith(['@top-right {content:"X";margin-right:-40px} @top-left {content:string(title)}'])]
    #[TestWith(['@left-top {content:"X";margin-top:-40px} @left-bottom {content:string(title)}'])]
    #[TestWith(['@right-bottom {content:"X";margin-bottom:-40px} @right-top {content:string(title)}'])]
    public function testAnUnknownLabelCanShareTheEdgeWhenBothBoxesFit(string $rules): void
    {
        $css = '@page {size:200px 180px;margin:40px} @page Cover {size:190px 180px;'.$rules.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)}';
        $html = '<style>'.$css.'</style><div></div>A';
        self::assertSame('Cover', Flow::read($html, new Paper())->firstPageName);
        self::assertSame(Pdf::html(str_replace('calc(12px - 10vw)', '1px', $html))->output(), Pdf::html($html)->output());
    }

    public function testEqualSheetsCanHaveDifferentMarginBorders(): void
    {
        $css = '@page {size:120px 140px;margin:40px 0 0} @page Cover {size:110px 140px;'
            .'@top-center {content:"X";font-size:15px;border-bottom:solid calc(.5em)}}'
            .'@page Other {size:110px 140px;@top-center {content:"Y";font-size:16px;border-bottom:solid calc(.5em)}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} p {page:Other;border-top:solid calc(12px - 10vw)}';
        $document = HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><div></div><p></p>A');
        $resolver = new FirstPageResolver(new Stylesheet($document, new Paper()));
        self::assertFalse($resolver->reservesSpace($document->querySelector('div'), pageName: 'Cover'));
        self::assertTrue($resolver->reservesSpace($document->querySelector('p'), pageName: 'Other'));
    }

    public function testTheHeaderAndFooterRepeatWithoutMovingTheBody(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/margin-box-borders-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(['Document', 'P', 'P'], $this->structure($bytes, [1, 1]));
        preg_match_all('/^stream\n(.*?)endstream/ms', $bytes, $streams);
        self::assertCount(2, $streams[1]);
        foreach (['North', 'South'] as $i => $text) {
            $stream = $streams[1][$i];
            self::assertSame(1, substr_count($stream, '/MCID '));
            self::assertSame(5, substr_count($stream, '/Artifact BMC'));
            self::assertSame(2, substr_count($stream, '/Type /Pagination'));
            self::assertStringContainsString('15.00 35.25 Tm <'.bin2hex($text).'> Tj', $stream);
            self::assertStringContainsString('55.50 58.50 Tm <'.bin2hex('Orders').'> Tj', $stream);
            self::assertStringContainsString('123.00 9.75 Tm <'.bin2hex('P'.($i + 1)).'> Tj', $stream);
            preg_match_all('/^([\d. ]+) re f$/m', $stream, $fills);
            self::assertSame([
                '15.00 48.75 135.00 30.00', '15.00 48.75 135.00 1.50', '15.00 51.75 135.00 1.50',
                '15.00 4.50 135.00 23.25', '15.00 27.75 135.00 2.25',
            ], $fills[1]);
        }
    }

    #[TestWith(['', '', [[20, 38, 180, 2]]])]
    #[TestWith(['@top-left {content:"Title"}', '', []])]
    #[TestWith(['@top-left {content:"Title"}', 'padding:0 12px', [[95, 38, 30, 2]]])]
    public function testTheLineUnderAnEmptyCenterBoxUsesItsShareOfTheRow(
        string $neighbor,
        string $padding,
        array $expected,
    ): void {
        $html = '<style>@page {size:220px 105px; margin:40px 20px; font:20px/25px Courier;'.$neighbor
            .'@top-center {content:""; border-bottom:2px solid navy; '.$padding.'}}</style>X';
        $lines = [];
        foreach ($this->items($html) as $item) {
            if ($item instanceof Rectangle) {
                $lines[] = [$item->leftPx, $item->topPx, $item->widthPx, $item->heightPx];
            }
        }
        self::assertSame($expected, $lines);
        self::assertSame(count($expected), substr_count(Pdf::html($html)->output(), ' re f'));
    }

    public function testATransparentSideClipsTheAdjacentBorderDiagonally(): void
    {
        $html = '<style>@page {size:220px 105px; margin:40px 20px;'
            .' @bottom-right {content:"P1"; border-top:3px solid navy; border-right:12px solid transparent}}'
            .'</style>X';
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString("15.00 30.00 m 15.00 27.75 l 141.00 27.75 l 150.00 30.00 l h W n\n"
            .'15.00 27.75 135.00 2.25 re f', $pdf);
        self::assertSame(1, substr_count($pdf, ' re f'));
        self::assertStringContainsString('126.60 10.875000 Tm <5031> Tj', $pdf);
    }

    public function testFractionalPositionsAndSizesSurviveOnBothAxes(): void
    {
        $css = '';
        foreach (['top-left', 'top-right', 'right-top', 'right-bottom'] as $box) {
            $css .= '@'.$box.' {content:""; border:1px solid}';
        }
        $html = '<style>@page {size:121px 101px; margin:20px;'.$css.'}</style>X';
        $items = $this->items($html);
        self::assertCount(16, $items);
        self::assertEquals(new Rectangle('000000', 20, 0, 40.5, 1), $items[0]);
        self::assertEquals(new Rectangle('000000', 60.5, 0, 40.5, 1), $items[4]);
        self::assertEquals(new Rectangle('000000', 101, 21, 1, 28.5), $items[10]);
        self::assertEquals(new Rectangle('000000', 101, 50.5, 20, 1), $items[12]);
        $pdf = Pdf::html($html)->output();
        self::assertStringContainsString('45.375000 75.00 30.375000 0.75 re f', $pdf);
        self::assertStringContainsString('75.75 37.125000 15.00 0.75 re f', $pdf);
    }

    #[TestWith(['border-box', [40, 0, 120, 40]])]
    #[TestWith(['padding-box', [44, 1, 114, 36]])]
    #[TestWith(['content-box', [52, 6, 100, 24]])]
    public function testEachClipUsesTheFinalWidthsAndPadding(string $clip, array $bounds): void
    {
        $html = '<style>@page {size:200px 140px; margin:40px;'
            .' @top-center {content:"X"; font:20px/24px Courier; padding:5px 6px 7px 8px;'
            .' border:solid transparent; border-width:1px 2px 3px 4px; background:navy '.$clip.'}}</style>X';
        [$background, $line] = $this->items($html);
        self::assertEquals(new Rectangle('000080', ...$bounds), $background);
        self::assertInstanceOf(TextLine::class, $line);
        self::assertSame(96, $line->leftPx);
        self::assertSame(24, $line->baselinePx);
    }

    public function testAsymmetricCornerJoinsUseTheFinalTextColorAndBoxFont(): void
    {
        $html = '<style>@page {size:200px 140px; margin:40px; color:red;'
            .' @top-right-corner {content:"X"; border:solid; border-width:thin 0.5em medium 0.5ch;'
            .' border-left-color:blue; border-right-color:lime; font:20px/24px Courier; color:navy}}</style>X';
        [$top, $bottom, $left, $right, $line] = $this->items($html);
        self::assertEquals(new Rectangle('000080', 160, 0, 40, 1), $top);
        self::assertEquals(new Rectangle('000080', 160, 37, 40, 3), $bottom);
        self::assertInstanceOf(BorderSide::class, $left);
        self::assertInstanceOf(BorderSide::class, $right);
        self::assertSame('0000ff', $left->bounds->color);
        self::assertSame('00ff00', $right->bounds->color);
        self::assertSame([[160, 0], [166, 1], [166, 37], [160, 40]], $left->corners);
        self::assertSame([[200, 0], [190, 1], [190, 37], [200, 40]], $right->corners);
        self::assertSame([166, 25], [$line->leftPx, $line->baselinePx]);
    }

    public function testOuterWidthsDetermineTheHeaderSplitEvenForEmptyLabels(): void
    {
        $html = '<style>@page {size:160px 120px; margin:20px;'
            .' @top-left {content:""; border-left:3px solid blue; border-right:1px solid blue; background:yellow}'
            .' @top-right {content:""; border:4px solid transparent; background:red}}</style>X';
        self::assertEquals([
            new Rectangle('ffff00', 20, 0, 40, 20),
            new Rectangle('0000ff', 20, 0, 3, 20),
            new Rectangle('0000ff', 59, 0, 1, 20),
            new Rectangle('ff0000', 60, 0, 80, 20),
        ], $this->items($html));
    }

    public function testCalculatedLogicalBordersUseTheLabelFont(): void
    {
        $html = '<style>html {font-size:24px} @page {margin:60px; font-size:12px;'
            .' @top-center {content:"X"; font:20px/24px Courier; border:solid calc(.5ch);'
            .' border-block-width:calc(.5em - 12px) calc(1rem / 3); border-inline-end-width:calc(1lh / 6)}}'
            .'@page :left {@top-center {font-size:30px}}</style>X';
        $flow = Flow::read($html, new Paper());
        self::assertSame([0, 4, 8, 6], $flow->marginsFor('', 0)['boxes']['top-center']['border-width']);
        self::assertSame([3, 4, 8, 9], $flow->marginsFor('', 1)['boxes']['top-center']['border-width']);
    }

    public function testBoxBordersDoNotAffectPageBordersOrRequireSectionPlanning(): void
    {
        $html = '<style>@page {margin:40px; border:4px solid green; @top-left {content:"A"; border:solid}}'
            .'@page :first {@top-left {border:none}} @page :left {@top-left {border-top:6px double red !important}}'
            .'@page Notes {@top-left {border:2px solid navy}}</style>A';
        $flow = Flow::read($html, new Paper());
        self::assertFalse($flow->needsSectionPlan());
        self::assertSame(4, $flow->paper->borderTopPx);
        self::assertSame([0, 0, 0, 0], $flow->marginsFor('', 0)['boxes']['top-left']['border-width']);
        self::assertSame([3, 3, 3, 3], $flow->marginsFor('', 2)['boxes']['top-left']['border-width']);
        $box = $flow->marginsFor('Notes', 1)['boxes']['top-left'];
        self::assertSame([6, 2, 2, 2], $box['border-width']);
        self::assertSame(['double', 'solid', 'solid', 'solid'], $box['border-style']);
        self::assertSame(['ff0000', '000080', '000080', '000080'], $box['border-color']);
    }

    #[TestWith(['border:initial'])]
    #[TestWith(['border:unset'])]
    #[TestWith(['border-style:none'])]
    #[TestWith(['border-style:hidden'])]
    #[TestWith(['border-width:0'])]
    public function testSuppressedBordersReleaseTheirSpace(string $reset): void
    {
        $prefix = '<style>@page {margin:20px; @top-center {content:"A";';
        $suffix = '}}</style>X';
        self::assertSame(Pdf::html($prefix.$suffix)->output(),
            Pdf::html($prefix.'border:100px double red;'.$reset.$suffix)->output());
    }

    #[TestWith(['@top-left {content:"A"; border-bottom:1px solid}'])]
    #[TestWith(['@bottom-right-corner {content:"A"; border-left:11px solid transparent}'])]
    #[TestWith(['@right-top {content:""; border-top:40px solid} @right-bottom {content:""; border-bottom:21px solid}'])]
    #[TestWith(['@top-left {content:""; border-left:61px solid} @top-center {content:""}'])]
    #[TestWith(['@bottom-center {content:""; border-width:.1em; border-style:solid}'])]
    public function testBordersAndContentMustFitTogether(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@page {size:160px 100px; margin:20px;'.$css.'}</style>X');
    }

    private function items(string $html): array
    {
        $flow = Flow::read($html, new Paper());
        $boxes = $flow->marginsFor('', 0)['boxes'];

        return iterator_to_array((new MarginLayout(null))->items($flow->paper, $boxes, ['page' => 1, 'pages' => 1]));
    }
}
