<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextIndent;
use PocketArc\Galley\Css\TextTransform;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\FirstPageResolver;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\DeferredLabel;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class OpeningMarginTest extends PaginationTestCase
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

    #[TestWith(['height:1px', ''])]
    #[TestWith(['max-height:1px', ''])]
    #[TestWith(['padding-top:32px', ''])]
    #[TestWith(['height:16px;padding-top:6px;box-sizing:border-box', ''])]
    #[TestWith(['height:16px', 'Cover'])]
    #[TestWith(['height:1px;min-height:16px', 'Cover'])]
    #[TestWith(['height:1px', 'Cover', '10%', ''])]
    #[TestWith(['height:16px', '', '2%', 'i', 'title', 'height:1px'])]
    #[TestWith(['height:16px', '', '2%', 'i', 'title, first', 'max-height:1px'])]
    #[TestWith(['height:16px', 'Cover', '2%', 'iiiiii', 'other', 'height:1px'])]
    #[TestWith(['height:16px', 'Cover', '2%', 'iiiiii', 'title', 'height:16px'])]
    public function testAnEmptyTitleCannotClaimWidthIfNoLineFits(
        string $right, string $page, string $indent = '2%', string $title = 'iiiiii',
        string $bottom = 'other', string $style = '',
    ): void {
        $css = '@page {size:120px 160px;margin:40px 0 20px} @page Cover {size:110px 160px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:'.$indent.'}'
            .'@top-right {content:string(title);font:10px Courier;'.$right.'}'
            .'@bottom-left {content:string('.$bottom.');font:10px Courier;'.$style.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "'.$title.'"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['left-top', 'height:1px', ''])]
    #[TestWith(['right-middle', 'max-height:1px', ''])]
    #[TestWith(['right-bottom', 'height:16px;padding-top:6px;box-sizing:border-box', ''])]
    #[TestWith(['left-middle', 'max-height:16px;border-bottom:6px solid;box-sizing:border-box', ''])]
    #[TestWith(['left-top', 'padding-top:93px', ''])]
    #[TestWith(['right-top', 'height:1px;min-height:12px', 'Cover'])]
    #[TestWith(['left-top', 'height:12px', 'Cover'])]
    public function testSideBoxesCanForceTheTitleToBeEmpty(string $side, string $style, string $page): void
    {
        $margin = str_starts_with($side, 'left') ? '40px 0 40px 20px' : '40px 20px 40px 0';
        $css = '@page {size:140px 180px;margin:'.$margin.'} @page Cover {size:130px 180px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@'.$side.' {content:string(title);font:5px/12px Courier;'.$style.'}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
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

    public function testAnExactFractionalWidthCanResolveALongDecimalIndent(): void
    {
        $document = HTMLDocument::createFromString('<!doctype html><p>X</p>');
        $font = (new Stylesheet($document, new Paper()))->rootFont;
        $indent = TextIndent::parse('6.25000095367431640625%')->computed($font, $font);
        [, , $step] = $indent->labelWidths(0, 9600, 0, 15000, 17000, 0);
        self::assertSame([104857600, 6553601], [$step->numerator, $step->denominator]);
    }

    #[TestWith(['min-width:19px;max-width:21px;text-indent:calc(5.000000000000000001% + 1%)', ''])]
    #[TestWith(['min-width:19px;max-width:21px;text-indent:calc(1% + 5.000000000000000001%)', ''])]
    #[TestWith(['min-width:19px;max-width:21px;text-indent:5.000000000000000001%', ''])]
    #[TestWith(['min-width:15px;max-width:17px;text-indent:6.25000095367431640625%', ''])]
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
    #[TestWith(['min-width:31px;max-width:32px;text-indent:64%', ''])]
    #[TestWith(['min-width:31px;max-width:32px;font:15px Courier;text-indent:calc(64% + 1px)', 'Cover', 'X', 'font:7px Courier'])]
    #[TestWith(['min-width:31px;max-width:32px;text-indent:calc(1% - 1%)', ''])]
    #[TestWith(['min-width:24px;max-width:26px;text-indent:calc(50% - 20%)', ''])]
    #[TestWith(['min-width:24px;max-width:30px;text-indent:calc(50% - 20%)', 'Cover'])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 15px)', ''])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 32px)', 'Cover'])]
    #[TestWith(['text-align:left;min-width:20px;max-width:30px;text-indent:calc(200% - 50px)', ''])]
    #[TestWith(['text-align:left;min-width:25px;max-width:30px;text-indent:calc(200% - 50px)', 'Cover'])]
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
    #[TestWith(['text-align:right;max-width:20px;text-indent:-20px', ''])]
    #[TestWith(['text-align:right;min-width:10px;max-width:20px;text-indent:-20px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-10%;padding-left:12px', 'Cover'])]
    #[TestWith(['text-align:right;text-align-last:left;text-indent:-1px', ''])]
    #[TestWith(['text-align:left;text-indent:-1px;margin-left:1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px;padding-left:1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px;border-left:solid 1px', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:-1px hanging', 'Cover'])]
    #[TestWith(['text-align:left;text-indent:calc(50% - 1px)', ''])]
    #[TestWith(['text-align:left;text-indent:calc(50% - 1px);min-width:20px', 'Cover'])]
    #[TestWith(['text-align:center;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align:left;text-align-last:right;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align-last:justify;text-indent:-1px', 'Cover'])]
    #[TestWith(['text-align-last:justify;text-indent:-1px', '', 'X Y'])]
    public function testAnUnfinishedTitleDoesNotHideAFixedIndent(
        string $style, string $page, string $text = 'X', string $neighbor = '',
        string $position = 'left', string $other = 'right',
    ): void {
        $this->assertOpeningMargins('@top-'.$position.' {content:"'.$text.'";'.$style.'}'
            .'@top-'.$other.' {content:string(title);'.$neighbor.'}', $page);
    }

    #[TestWith(['1.5%', '1.5%', ''])]
    #[TestWith(['2%', '2%', ''])]
    #[TestWith(['2%', '5%', ''])]
    #[TestWith(['2%', '2%', 'Cover', 'max-width:50px'])]
    #[TestWith(['10%', '10%', ''])]
    #[TestWith(['20%', '20%', 'Cover'])]
    #[TestWith(['1.5%', '1.5%', '', '', 'center'])]
    #[TestWith(['5%', '5%', '', '', 'center'])]
    #[TestWith(['10%', '10%', '', '', 'center'])]
    #[TestWith(['30%', '30%', 'Cover', '', 'center'])]
    public function testNeighboringIndentsNeedCompatibleWidths(
        string $left, string $other, string $page, string $style = '', string $position = 'right',
    ): void {
        $this->assertOpeningMargins('@top-left {content:"X" string(title);text-indent:'.$left.';'.$style.'}'
            .'@top-'.$position.' {content:"X" string(title);text-indent:'.$other.';'.$style.'}', $page);
    }

    #[TestWith(['2.5%', '20px', ''])]
    #[TestWith(['2%', '20px', 'Cover'])]
    #[TestWith(['2.5%', '40px', 'Cover'])]
    public function testTheWiderSideDeterminesTheSpaceForTheCenter(string $indent, string $cap, string $page): void
    {
        $this->assertOpeningMargins('@top-left {width:30px;content:"X"} @top-center {content:"X";text-indent:'.$indent.'}'
            .'@top-right {content:string(title);max-width:'.$cap.';font-size:2px}', $page);
    }

    #[TestWith(['5.0000000001%', ''])]
    #[TestWith(['4.9999999999%', ''])]
    #[TestWith(['5.000000000000001%', ''])]
    #[TestWith(['5%', 'Cover'])]
    public function testBothIndentsMustResolveExactly(string $indent, string $page): void
    {
        $this->assertOpeningMargins('@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:"Y" string(title);font:10px Courier;text-indent:'.$indent.'}', $page);
    }

    #[TestWith(['left', 'XX', 'X', ''])]
    #[TestWith(['right', 'XX', 'X', ''])]
    #[TestWith(['left', 'XX', 'X', '', 'Helvetica'])]
    #[TestWith(['left', 'X', 'XX', 'Cover'])]
    #[TestWith(['right', 'X', 'XX', 'Cover'])]
    public function testBothLabelsIncludeTheSameUnfinishedTitle(
        string $side, string $first, string $second, string $page, string $font = 'Courier',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $this->assertOpeningMargins('@top-'.$side.' {content:"'.$first.'" string(title);font:10px '.$font.';text-indent:2%}'
            .'@top-'.$other.' {content:"'.$second.'" string(title);font:10px '.$font.';text-indent:5%}', $page);
    }

    #[TestWith(['left', '2.5%', '10%', ''])]
    #[TestWith(['right', '2.5%', '10%', ''])]
    #[TestWith(['left', '2%', '5%', '', 'letter-spacing:1px'])]
    #[TestWith(['left', '2%', '45%', ''])]
    #[TestWith(['left', '2%', '5%', 'Cover'])]
    #[TestWith(['right', '2%', '5%', 'Cover'])]
    public function testAProportionalSplitNeedsAWholeNumberOfGlyphs(
        string $side, string $first, string $second, string $page, string $style = '',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"XXXXX";font:10px Courier;text-indent:'.$first.'}'
            .'@top-'.$other.' {content:"Y" string(title);font:10px Courier;text-indent:'.$second.';'.$style.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testAWidthLimitCanOverrideTheOrderOfLabelsWithASharedTitle(): void
    {
        $rules = '@top-left {content:"XX" string(title);font:10px Courier;text-indent:2%;max-width:50px}'
            .'@top-right {content:"X" string(title);font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, 'Cover');
        $this->assertOpeningMargins($rules, 'Cover', complete: true);
    }

    #[TestWith(['"XXXXX"', '2.5%', '"Y" string(title)', '10%', ''])]
    #[TestWith(['"XXX"', '10%', 'string(title)', '2%', 'Cover'])]
    public function testACenteredTitleNeedsAnAttainableShare(
        string $side, string $first, string $center, string $second, string $page,
    ): void {
        $rules = '@top-left {content:'.$side.';font:10px Courier;text-indent:'.$first.'}'
            .'@top-center {content:'.$center.';font:10px Courier;text-indent:'.$second.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['left', 'XXXXX', ''])]
    #[TestWith(['right', 'XXXXX', ''])]
    #[TestWith(['left', 'XXX', 'Cover'])]
    #[TestWith(['right', 'XXXX', 'Cover'])]
    public function testTheHeavierSideLimitsTheCenterWidth(string $side, string $text, string $page): void
    {
        $other = $side === 'left' ? 'right' : 'left';
        $rules = '@top-'.$side.' {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"Y" string(title);font:5px Courier;text-indent:10%}'
            .'@top-'.$other.' {content:"'.$text.'";font:10px Courier}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['YY', '10px', ''])]
    #[TestWith(['Y', '5px', 'Cover'])]
    public function testTheCenterAndTheOtherSideNeedTheSameTitleLength(string $prefix, string $size, string $page): void
    {
        $rules = '@top-left {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"'.$prefix.'" string(title);font:5px Courier;text-indent:10%}'
            .'@top-right {content:"X" string(title);font:'.$size.' Courier}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['"X" string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(page) string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(page) string(title) "X" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title) counter(page) string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "Y")) string(title) "X" string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['"X" string(title) counter(pages, symbols(cyclic "X" "Y")) string(title) "X"', 'font:5px Courier', ''])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "")) string(title) "X" string(title) "X"', 'font:5px Courier', 'Cover'])]
    #[TestWith(['string(title) counter(pages, symbols(cyclic " " "  ")) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) counter(pages, symbols(cyclic " " "")) string(title) "XX"', 'font:5px Courier', 'Cover'])]
    #[TestWith(['string(title) " X " string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) " " string(title)', 'font:5px Courier', ''])]
    #[TestWith(['string(title) "XX" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"XX " string(title) string(title) string(title) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['"XX " string(title, first) string(title, start) string(title, last) string(title)', 'font:5px Courier', ''])]
    #[TestWith(['"X " string(title) string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title) "X" string(title) "X"', 'font:5px Courier;word-spacing:1px', ''])]
    #[TestWith(['"XX" string(title) "X" string(title) "XXX"', 'font:5px Courier;word-spacing:-3px', 'Cover'])]
    #[TestWith(['"X" string(title) "X" string(title)', 'font:5px Courier', 'Cover'])]
    #[TestWith(['"X" string(title)', 'font:10px Courier;letter-spacing:2px;word-spacing:1px', ''])]
    #[TestWith(['"X" string(title)', 'font:10px Courier;letter-spacing:2px;word-spacing:-5px', 'Cover'])]
    public function testTheTitleMustContributeAnAttainableWidth(string $content, string $style, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$content.';'.$style.';text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['"X" content() "X" content() "X"', ''])]
    #[TestWith(['"X" content() "X" content()', 'Cover'])]
    #[TestWith(['content() " " content()', ''])]
    #[TestWith(['content() " " content() "X"', 'Cover'])]
    #[TestWith(['"X" content() content() "X"', 'Cover'])]
    #[TestWith(['counter(pages, symbols(cyclic "X" "Y")) content() "X" content() "X"', ''])]
    #[TestWith(['"X" content() counter(pages, symbols(cyclic "X" "")) content() "X"', 'Cover'])]
    #[TestWith(['content(), other content()', '', '"X" string(title) "X" string(other) "X"'])]
    public function testRepeatedPassagesInRunningTitles(string $title, string $page, string $content = 'string(title)'): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$content.';font:5px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page, title: $title);
        $this->assertOpeningMargins($rules, $page, complete: true, title: $title);
    }

    #[TestWith(['"X" string(title)', 'string(title)', ''])]
    #[TestWith(['string(title) "X"', 'string(title)', ''])]
    #[TestWith(['string(title)', '"X" string(title)', 'Cover'])]
    public function testOnlyOneCopyHasFixedText(string $left, string $right, string $page): void
    {
        $rules = '@top-left {content:'.$left.';font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$right.';font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith([5, ''])]
    #[TestWith([3, 'Cover'])]
    public function testBothLabelsNeedTheSameNumberOfSpaces(int $spacing, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%;word-spacing:'.$spacing.'px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testOnlyOneCopyChangesTheCapitalizationOfItsSuffix(): void
    {
        $label = 'content:string(title) "i " string(title) "X";text-transform:capitalize;';
        $rules = '@top-left {'.$label.'font:5px Times;word-spacing:2px;text-indent:2%}'
            .'@top-right {'.$label.'font:6px Times;letter-spacing:1px;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">.</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, 'Cover', complete: true, section: $section);
    }

    #[TestWith(['"0000"', '11px Times', '" "', '4px Courier', 'Cover'])]
    #[TestWith(['"XXXXX"', '10px Helvetica', '" X "', '10px Helvetica', ''])]
    public function testRepeatedTitlesShareWordBoundariesAtBothEndsOfALabel(
        string $text, string $left, string $separator, string $right, string $page,
    ): void {
        $rules = '@top-left {content:'.$text.';font:'.$left.';text-indent:2%}'
            .'@top-right {content:string(title) '.$separator.' string(title);font:'.$right.';'
            .'text-transform:capitalize;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith([5, ''])]
    #[TestWith([12, 'Cover'])]
    #[TestWith([5, '', 2, 1])]
    #[TestWith([5, '', 1, 1])]
    #[TestWith([11, '', 1, 1])]
    #[TestWith([12, 'Cover', 1, 1, ''])]
    #[TestWith([12, 'Cover', 5, 6])]
    public function testTheSameTitleScalesWithTheFont(
        int $size, string $page, int $leftSpacing = 0, int $rightSpacing = 0, ?string $complete = null,
    ): void {
        $rules = '@top-left {content:string(title);font:10px Helvetica;text-indent:2%;letter-spacing:'.$leftSpacing.'px}'
            .'@top-right {content:string(title);font:'.$size.'px Helvetica;text-indent:5%;letter-spacing:'.$rightSpacing.'px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $complete ?? $page, complete: true);
    }

    #[TestWith(['XXXXi..', ''])]
    #[TestWith(['XXXX...', 'Cover'])]
    #[TestWith(['XXXX.i', 'Cover'])]
    public function testAChangedSuffixNeedsAnAttainableContinuation(string $prefix, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" string(title) "i";font:10px Helvetica;text-transform:capitalize;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['first', 'last'])]
    #[TestWith(['start', 'last'])]
    #[TestWith(['first', 'start'])]
    public function testReferencesToTheSameAssignmentHaveEqualWidths(string $left, string $right): void
    {
        $rules = '@top-left {content:"X" string(title, '.$left.');font:10px Courier;text-indent:2%}'
            .'@top-right {content:"X" string(title, '.$right.');font:10px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, '');
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith([10, ''])]
    #[TestWith([6, 'Cover'])]
    public function testLabelsCanUseDifferentNumbersOfCopies(int $size, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title) string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['string(title)', 5, ''])]
    #[TestWith(['string(title)', 10, 'Cover'])]
    #[TestWith(['string(title) string(title)', 5, 'Cover'])]
    #[TestWith(['"X" string(title)', 10, ''])]
    public function testBothEdgesNeedTheSameTitle(string $bottom, int $size, string $page): void
    {
        $left = ' {content:"XXXXX";font:10px Courier;text-indent:2%}';
        $rules = '@top-left'.$left.'@bottom-left'.$left
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-right {content:'.$bottom.';font:'.$size.'px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['width:20px', ''])]
    #[TestWith(['max-width:35px', ''])]
    #[TestWith(['width:36px', 'Cover'])]
    #[TestWith(['width:20px', '', '20px Helvetica'])]
    #[TestWith(['width:40px', 'Cover', '20px Helvetica', '', '', ''])]
    #[TestWith(['width:50px', 'Cover', '20px Helvetica'])]
    #[TestWith(['width:20px', '', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:35px', '', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:36px', 'Cover', '10px Courier', 'min-width:50px'])]
    #[TestWith(['width:20px', '', '10px Courier', '', 'max-width:60px'])]
    #[TestWith(['width:20px', 'Cover', '10px Courier', 'max-width:50px', '', ''])]
    #[TestWith(['width:20px', 'Cover', '10px Courier', '', 'min-width:60px', ''])]
    public function testTheSameTitleMustFitAFixedBoxOnAnotherEdge(
        string $width, string $page, string $font = '10px Courier', string $left = '', string $right = '', ?string $complete = null,
    ): void {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%;'.$left.'}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%;'.$right.'}'
            .'@bottom-left {content:string(title);font:'.$font.';'.$width.'}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $complete ?? $page, complete: true, section: $section);
    }

    #[TestWith(['right', '"XXXXXXXXXX"', 20, ''])]
    #[TestWith(['right', '"XXXXXXXXXX"', 14, ''])]
    #[TestWith(['right', '"XXXXXXXXXX"', 13, 'Cover'])]
    #[TestWith(['center', '"XXXXX"', 14, ''])]
    #[TestWith(['center', '"XXXXX"', 13, 'Cover'])]
    #[TestWith(['right', 'string(title)', 21, ''])]
    #[TestWith(['right', 'string(title)', 20, 'Cover'])]
    public function testTheTitleMustFitAlongsideAnUnindentedNeighbor(
        string $position, string $neighbor, int $size, string $page,
    ): void {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:'.$neighbor.';font:10px Courier}'
            .'@bottom-'.$position.' {content:string(title);font:'.$size.'px Courier}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['min-width:50px', 15, ''])]
    #[TestWith(['max-width:50px', 5, ''])]
    #[TestWith(['min-width:50px', 5, ''])]
    #[TestWith(['min-width:50px', 10, 'Cover'])]
    #[TestWith(['max-width:50px', 15, 'Cover'])]
    public function testAClampedSplitStillBoundsTheOtherEdge(string $limit, int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%;'.$limit.'}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['left', 'min-width:40px', '', ''])]
    #[TestWith(['right', '', 'max-width:30px', ''])]
    #[TestWith(['right', 'min-width:40px', '', '', '@top-left {content:"X";font:10px Courier}'])]
    #[TestWith(['left', 'max-width:40px', '', 'Cover'])]
    #[TestWith(['right', '', 'min-width:30px', 'Cover'])]
    public function testAClampedSideCanLimitTheCenteredTitle(
        string $side, string $limit, string $center, string $page, string $opposite = '',
    ): void {
        $rules = '@top-'.$side.' {content:"XXXXXX";font:10px Courier;text-indent:2.5%;'.$limit.'}'
            .'@top-center {content:string(title);font:10px Courier;text-indent:10%;'.$center.'}'
            .'@bottom-left {content:string(title);font:10px Courier;width:20px}'.$opposite;
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['"XXXX"', ''])]
    #[TestWith(['""', 'Cover'])]
    public function testAddingAnotherTitlePreservesTheSharedPassage(string $separator, string $page): void
    {
        $rules = '@top-left {content:string(title, first);font:5px Courier;text-indent:2%}'
            .'@top-right {content:string(title, first) '.$separator.' string(title, last);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith([12, 'Cover'])]
    #[TestWith([5, ''])]
    public function testOnlyTheSecondSplitCanFitBothEdges(int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:20%}'
            .'@top-right {content:string(title);font:10px Courier}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:'.$size.'px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    public function testSeparateEdgesCanUseDifferentAssignments(): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title, first);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title, last);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', ''])]
    #[TestWith(['XX', 'Cover'])]
    public function testEachAssignmentCanRepeatWithinOneLabel(string $suffix, string $page): void
    {
        $pair = '"X" string(title, first) "X" string(title, last) ';
        $rules = '@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:'.$pair.$pair.'"'.$suffix.'";font:2px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    public function testDifferentAssignmentsCanStartWithTheSameText(): void
    {
        $rules = '@top-left {content:"XXXXX" string(title, last);font:5px Courier;text-indent:2%}'
            .'@top-right {content:"XXXXX" string(title, first);font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, 'Cover', section: $section);
        $this->assertOpeningMargins($rules, 'Cover', complete: true, section: $section);
    }

    #[TestWith(['!', ''])]
    #[TestWith(['!', '', '====M'])]
    #[TestWith(['!', 'Cover', 'I0==X'])]
    #[TestWith(['I', 'Cover'])]
    #[TestWith(['i', 'Cover'])]
    public function testCapitalizationDependsOnWhereTheTitleStopped(string $first, string $page, string $prefix = 'XXXX...'): void
    {
        $rules = '@top-left {content:"XXXXX";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" string(title);font:10px Helvetica;text-transform:capitalize;text-indent:5%}';
        $section = '<section><div></div><p>'.$first.'</p><p>i</p><p class="late">A</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['uppercase', '"XXXX..."', ''])]
    #[TestWith(['uppercase', '"xgg"', 'Cover'])]
    #[TestWith(['lowercase', '"M"', '', 'CM', 'letter-spacing:1px'])]
    #[TestWith(['lowercase', '"a==w"', 'Cover'])]
    #[TestWith(['capitalize', '\'XXXXX"\'', ''])]
    #[TestWith(['capitalize', '"I==M"', 'Cover'])]
    public function testTheRemainingWidthMustFitTheTransformedGlyphs(
        string $transform, string $prefix, string $page, string $left = 'XXXXX', string $style = '',
    ): void {
        $rules = '@top-left {content:"'.$left.'";font:10px Helvetica;text-indent:2%}'
            .'@top-right {content:'.$prefix.' string(title);font:10px Helvetica;text-indent:5%;'
            .'text-transform:'.$transform.';'.$style.'}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $page, complete: true);
    }

    #[TestWith(['left', '2%', ''])]
    #[TestWith(['right', '2%', ''])]
    #[TestWith(['left', '30%', 'Cover'])]
    #[TestWith(['left', '2%', 'Cover', 'max-width:30px'])]
    #[TestWith(['right', '2%', 'Cover', '', 'min-width:50px'])]
    public function testTheCenterAndOneSideHaveMatchingWeights(
        string $side, string $indent, string $page, string $sideLimit = '', string $centerLimit = '',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $this->assertOpeningMargins('@top-'.$side.' {content:"X" string(title);'.$sideLimit.'}'
            .'@top-center {content:"X" string(title);text-indent:'.$indent.';'.$centerLimit.'}'
            .'@top-'.$other.' {content:"Y"}', $page);
    }

    public function testTheCenterMinimumCanReleaseASideFromItsMaximum(): void
    {
        $rules = '@top-left {content:"X" string(title);font:2px Courier;max-width:45px;text-indent:2.5%}'
            .'@top-center {content:"X" string(title);font:2px Courier;min-width:30px;text-indent:10%}'
            .'@top-right {content:"YYYY";font:10px Courier;max-width:32px}';
        $this->assertOpeningMargins($rules, 'Cover');
        $this->assertOpeningMargins($rules, 'Cover', complete: true);
    }

    #[TestWith(['left', 'YYYYYYY', ''])]
    #[TestWith(['right', 'YYYYYYY', ''])]
    #[TestWith(['left', 'Y', 'Cover'])]
    #[TestWith(['left', 'YYYYYYY', 'Cover', 'min-width:50px'])]
    #[TestWith(['right', 'YYYYYYY', 'Cover', '', 'max-width:60px'])]
    public function testKnownTextLimitsTheOtherLabelsShare(
        string $side, string $prefix, string $page, string $limit = '', string $otherLimit = '',
    ): void {
        $other = $side === 'left' ? 'right' : 'left';
        $this->assertOpeningMargins('@top-'.$side.' {content:"XXXXX";font:10px Courier;text-indent:2%;'.$limit.'}'
            .'@top-'.$other.' {content:"'.$prefix.'" string(title);font:10px Courier;text-indent:5%;'.$otherLimit.'}', $page);
    }

    #[TestWith(['left', 6, ''])]
    #[TestWith(['right', 6, ''])]
    #[TestWith(['left', 4, 'Cover'])]
    #[TestWith(['right', 4, 'Cover'])]
    public function testBothSidesMustLeaveRoomForTheCenter(string $fixed, int $count, string $page): void
    {
        $other = $fixed === 'left' ? 'right' : 'left';
        $rules = '@top-'.$fixed.' {content:"X";width:40px}'
            .'@top-center {content:string(title);font:10px Courier;text-indent:10%}'
            .'@top-'.$other.' {content:"'.str_repeat('X', $count).'";font:10px Courier}'
            .'@bottom-left {content:string(title);font:10px Courier;width:20px}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, '', complete: true);
    }

    #[TestWith(['min-width', 'X', ''])]
    #[TestWith(['max-width', 'X', 'Cover'])]
    #[TestWith(['min-width', 'XX', 'Cover'])]
    #[TestWith(['max-width', 'XX', ''])]
    public function testBothWeightsCanChangeAtAWidthLimit(string $limit, string $prefix, string $page): void
    {
        $rules = '@top-left {content:string(title);font:10px Courier;text-indent:2%;'.$limit.':50px}'
            .'@top-right {content:"'.$prefix.'" string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:10px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith(['XXXX', ''])]
    #[TestWith(['XX', 'Cover'])]
    #[TestWith(['XXX', 'Cover'])]
    public function testTwoLabelsShareBothUnfinishedTitles(string $prefix, string $page): void
    {
        $pair = 'string(title, first) string(title, last)';
        $rules = '@top-left {content:'.$pair.';font:5px Courier;text-indent:2%}'
            .'@top-right {content:"'.$prefix.'" '.$pair.';font:5px Courier;text-indent:5%}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['left', 60, 'title', ''])]
    #[TestWith(['right', 51, 'title', ''])]
    #[TestWith(['left', 50, 'title', 'Cover'])]
    #[TestWith(['right', 60, 'other', 'Cover'])]
    public function testSideBoxesShareTheSameEmptyTitle(string $edge, int $height, string $second, string $page): void
    {
        $margin = $edge === 'left' ? '40px 0 40px 20px' : '40px 20px 40px 0';
        $css = '@page {size:140px 180px;margin:'.$margin.'} @page Cover {size:130px 180px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@'.$edge.'-top {content:string(title);font:5px/'.$height.'px Courier}'
            .'@'.$edge.'-bottom {content:string('.$second.');font:5px/'.$height.'px Courier}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith([60, ''])]
    #[TestWith([50, 'Cover'])]
    public function testBothEdgesCanRequireDifferentSideLabelsToHaveText(int $height, string $page): void
    {
        $css = '@page {size:140px 180px;margin:40px 0 40px 20px} @page Cover {size:130px 180px;'
            .'@top-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@top-right {content:string(title);font:10px Courier;text-indent:5%}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(other);font:10px Courier;text-indent:5%}'
            .'@left-top {content:string(title);font:5px/'.$height.'px Courier}'
            .'@left-bottom {content:string(other);font:5px/'.$height.'px Courier}}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw);string-set:title "iiiiii", other "iiiiii"} p {padding-left:5vw}';
        $html = '<style>'.$css.'</style><div></div><p>A</p>';
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        self::assertSame($page, Flow::read(str_replace('5vw', '6px', $html), new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith([6, 'Cover'])]
    #[TestWith([7, ''])]
    #[TestWith([9, ''])]
    public function testTheOtherEdgeCanChangeWhichSideLimitsTheCenter(int $size, string $page): void
    {
        $rules = '@top-left {content:"XXXX";font:10px Courier;text-indent:2.5%}'
            .'@top-center {content:"XXX";font:10px Courier;text-indent:10%}'
            .'@top-right {content:string(title);font:'.$size.'px Courier}'
            .'@bottom-left {content:"XXXXX";font:10px Courier;text-indent:2%}'
            .'@bottom-right {content:string(title);font:10px Courier;text-indent:5%}';
        $section = '<section><div></div><p>i</p><p>i</p><p class="late">AA</p></section>';
        $this->assertOpeningMargins($rules, $page, section: $section);
        $this->assertOpeningMargins($rules, $page, complete: true, section: $section);
    }

    #[TestWith([10])]
    #[TestWith([3])]
    #[TestWith([10, 'letter-spacing:1px'])]
    public function testIncompatibleSplitsOfTwoProportionalLabels(int $size, string $spacing = ''): void
    {
        $left = 'content:string(title, first);font:'.$size.'px Helvetica;';
        $right = 'content:string(title, last);font:'.$size.'px Helvetica;';
        $rules = '@top-left {'.$left.'text-indent:2%} @top-right {'.$right.'text-indent:5%}'
            .'@bottom-left {'.$left.'text-indent:5%;'.$spacing.'} @bottom-right {'.$right.'text-indent:2%;'.$spacing.'}';
        $section = '<section><section><div></div><p>i</p><p>i</p><p class="late">A</p></section><p>B</p></section>';
        $this->assertOpeningMargins($rules, '', section: $section);
        $this->assertOpeningMargins($rules, '', complete: true, section: $section);
    }

    #[TestWith(['X', 'XX', '', ''])]
    #[TestWith(['XX', 'X', 'Cover', 'Cover'])]
    #[TestWith(['XX', 'XX', 'Cover', ''])]
    #[TestWith(['XX', 'XXX', '', ''])]
    public function testBothEdgesCanRequireTheSameTitleAtAWidthLimit(
        string $top, string $bottom, string $page, string $complete,
    ): void {
        $rules = '@top-left {content:string(title);font:5px Courier;text-indent:2%;min-width:50px}'
            .'@top-right {content:"'.$top.'" string(title);font:5px Courier;text-indent:5%}'
            .'@bottom-left {content:string(title);font:5px Courier;text-indent:2%;max-width:50px}'
            .'@bottom-right {content:"'.$bottom.'" string(title);font:5px Courier;text-indent:5%}';
        $this->assertOpeningMargins($rules, $page);
        $this->assertOpeningMargins($rules, $complete, complete: true);
    }

    private function assertOpeningMargins(
        string $rules, string $page, bool $complete = false,
        string $section = '<section><div></div><p>i</p><p>i</p><p class="late">A</p></section>',
        string $title = 'content()',
    ): void {
        $css = '@page {size:120px 180px;margin:40px 0} @page Cover {size:110px 180px;'.$rules.'}'
            .'div {page:Cover;border-top:solid calc(12px - 10vw)} section {string-set:title '.$title.'}'
            .'p {break-before:page}'.($complete ? '' : ' .late {padding-left:5vw}');
        $html = '<style>'.$css.'</style>'.$section;
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), Pdf::html($html)->output());
        } elseif ($complete) {
            self::assertSame(Pdf::html(str_replace('calc(12px - 10vw)', '1px', $html))->output(), Pdf::html($html)->output());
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
}
