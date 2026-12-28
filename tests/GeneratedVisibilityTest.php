<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class GeneratedVisibilityTest extends PaginationTestCase
{
    private const string HIDDEN = 'display:block;content-visibility:hidden;content:"Hidden"';
    private const string SHEET = '@page {size:180px 120px;margin:10px}';

    public function testHiddenLabelsKeepTheirBordersAndFallbackHeight(): void
    {
        $rule = 'p::before {'.self::HIDDEN.';contain-intrinsic-size:none 24px;border-bottom:2px solid red}';
        $pages = $this->pages('<p>Orders</p>', $rule, self::SHEET);
        self::assertSame([[['Orders', 10, 50]]], $this->lines($pages));
        self::assertEquals(new Rectangle('ff0000', 10, 34, 160, 2), $pages[0][0]);
    }

    public function testHiddenLabelsKeepTheirOwnPageBreaks(): void
    {
        $css = 'p::after {'.self::HIDDEN.';height:8px;break-before:page;break-after:page}';
        $this->assertPdfPages($css, '<p>Orders</p>Fees', ['Orders', '', 'Fees']);
    }

    #[TestWith(['none'])]
    #[TestWith(['normal'])]
    #[TestWith(['attr(data-code raw-string)'])]
    #[TestWith(['attr(title, attr(data-code raw-string))'])]
    public function testAbsentLabelsReserveNoSpaceAndDoNotIncrementCounters(string $content): void
    {
        $css = 'body {counter-reset:n} p::before {'.self::HIDDEN.';content:'.$content.';counter-increment:n;'
            .'contain-intrinsic-height:24px} p::after {content:counter(n)}';
        $pages = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertSame([[['A0', 10, 24]]], $this->lines($pages));
    }

    public function testHiddenLabelsUpdateCountersWithoutChangingQuoteDepth(): void
    {
        $css = 'body {counter-reset:n;quotes:"[" "]" "(" ")"} p::before {'.self::HIDDEN.';content:open-quote;'
            .'counter-increment:n} p::after {content:counter(n)}';
        $this->assertPdfPages($css, '<p><q>A</q></p><p><q>B</q></p>', ['[A]1[B]2']);
    }

    public function testHiddenListItemsKeepTheirNumbersWithoutVisibleMarkers(): void
    {
        $css = 'ol::before {display:list-item;content:"Hidden";content-visibility:hidden}'
            .'ol::before::marker {content:"X"} ol::after {display:list-item;content:"C"}';
        $this->assertPdfPages($css, '<ol><li>B</li></ol>', ['2.B3.C']);
        $this->assertPdfPages($css, '<ol reversed><li>B</li></ol>', ['2.B1.C']);
    }

    public function testBookmarksAndRunningTitlesExcludeHiddenLabels(): void
    {
        $css = '@page {@top-left {content:string(t)}} h2 {bookmark-label:content(before) content() content(after);'
            .'string-set:t "Top " content(before) content() content(after)} h2::before,h2::after {'.self::HIDDEN.'}';
        $body = '<h2>Orders</h2>';
        $this->assertPdfPages($css, $body, ['OrdersTop Orders']);
        $pdf = Pdf::html('<style>'.$css.'</style>'.$body)->output();
        self::assertStringContainsString('/Title <'.bin2hex('Orders').'>', $pdf);
        self::assertStringNotContainsString(bin2hex('Hidden'), $pdf);
    }

    public function testCrossReferencesExcludeHiddenLabelText(): void
    {
        $css = 'p::before,p::after {'.self::HIDDEN.'} nav::before {content:"[" target-text("#x",before)'
            .' target-text("#x",after) target-text("#x",first-letter) "]"}';
        $this->assertPdfPages($css, '<nav></nav><p id=x>Orders</p>', ['[O]Orders']);
        $this->assertPdfPages($css, '<p id=x>Orders</p><nav></nav>', ['Orders[O]']);
    }

    public function testGalleySkipsPageNumberAndInitialLookupsForHiddenLabels(): void
    {
        $css = 'p::before {display:list-item;content-visibility:hidden;content:target-counter("#x",page)}'
            .'p::before::marker {content:target-text("#x",first-letter)}';
        $document = Markup::parse('<style>'.$css.'</style><p>A</p><div id=x>B</div>');
        self::assertFalse((new Stylesheet($document, new Paper()))->hasLayoutTargets());
    }

    public function testHiddenLabelsDoNotCreateReferenceCycles(): void
    {
        $css = 'p::before {'.self::HIDDEN.';content:target-text("#x",after)} p::after {content:target-text("#x",before) "B"}';
        $this->assertPdfPages($css, '<p id=x>A</p>', ['AB']);
    }

    #[TestWith(['block'])]
    #[TestWith(['flow-root'])]
    #[TestWith(['inherit'])]
    #[TestWith(['var(--box,block)'])]
    #[TestWith(['list-item'])]
    #[TestWith(['flow-root list-item'])]
    public function testContentVisibilityAppliesAccordingToTheWinningDisplayDeclaration(string $display): void
    {
        $css = 'p::before,span {content-visibility:hidden;contain-intrinsic-block-size:10px}'
            .'p::before {content:"X"} span,p::before {display:'.$display.'!important;display:inline}';
        $pages = $this->pages('<p><span>Hidden</span>A</p>', $css, self::SHEET);
        self::assertSame([[['A', 10, 44]]], $this->lines($pages));
    }

    #[TestWith(['p::before {display:block;content-visibility:hidden;display:inline}'])]
    #[TestWith(['p::after {contain-intrinsic-size:12px}'])]
    #[TestWith(['span {display:block;contain-intrinsic-height:1px;display:inline}'])]
    #[TestWith(['li::marker {content-visibility:auto}'])]
    #[TestWith(['ol::before::marker {contain-intrinsic-height:1px}'])]
    public function testBlockPropertiesAreInvalidForInlineLabelsAndMarkers(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p><ol><li>B</li></ol>');
    }

    #[TestWith(['content-visibility:hidden', 'B'])]
    #[TestWith(['content-visibility:var(--v)', 'B'])]
    #[TestWith(['content-visibility:hidden;content-visibility:initial', 'AB'])]
    #[TestWith(['content-visibility:hidden;content-visibility:unset', 'AB'])]
    #[TestWith(['content-visibility:hidden;content-visibility:revert', 'AB'])]
    #[TestWith(['content-visibility:hidden!important;content-visibility:visible', 'B'])]
    #[TestWith(['content-visibility:hidden;content-visibility:var(--missing)', 'AB'])]
    public function testGalleyAppliesTheWinningContentVisibilityDeclarationToTheLabel(string $style, string $text): void
    {
        $css = 'p {--v:hidden} p::before {display:block;content:"A";'.$style.'}';
        $this->assertPdfPages($css, '<p>B</p>', [$text]);
    }

    public function testGalleyUsesTheOriginalFontForAnInheritedFallbackHeight(): void
    {
        $css = 'section {font-size:12px;contain-intrinsic-size:1px calc(2em + 2px)} p {contain-intrinsic-size:inherit;'
            .'font-size:16px} p::before {'.self::HIDDEN.';font-size:24px;contain-intrinsic-height:inherit}';
        $pages = $this->pages('<section><p>Orders</p></section>', $css, self::SHEET);
        self::assertSame([[['Orders', 10, 50]]], $this->lines($pages));
    }

    #[TestWith(['height:0', 0])]
    #[TestWith(['height:10px', 10])]
    #[TestWith(['min-height:28px', 28])]
    #[TestWith(['max-height:12px', 12])]
    #[TestWith(['height:50%', 24])]
    #[TestWith(['contain-intrinsic-height:10vh', 10])]
    #[TestWith(['--size:none auto 16px;contain-intrinsic-size:var(--size)', 16])]
    public function testHeightLimitsApplyToGeneratedLabels(string $rule, int $height): void
    {
        $css = 'p::before {'.self::HIDDEN.';contain-intrinsic-size:24px;'.$rule.'}';
        $pages = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertSame([[['A', 10, 24 + $height]]], $this->lines($pages));
    }

    #[TestWith(['p {content-visibility:auto} p::before {content-visibility:inherit}'])]
    #[TestWith(['p::before {content-visibility:auto}'])]
    public function testGalleyClipsTheLabelAndPrintsItsTextWithAutomaticVisibility(string $rules): void
    {
        $css = 'p::before {display:block;content:"ABCDEFGHIJ";white-space:nowrap;width:60px;'
            .'text-overflow:"..";contain-intrinsic-size:60px}'.$rules;
        [[$label, $line]] = $this->pages('<p>Orders</p>', $css, self::SHEET);
        self::assertSame('ABCDEFGHIJ', $label->text);
        self::assertEquals(new Clip(10, 10, 70, 30), $label->clip);
        self::assertSame(4, $label->ellipsis->offset);
        self::assertSame(44, $line->baselinePx);
    }

    public function testAutomaticVisibilityScopesQuotesToTheMarker(): void
    {
        $css = 'ol {quotes:"[" "]"} ol::before {display:list-item;content-visibility:auto;content:"A" close-quote}'
            .'ol::before::marker {content:open-quote}';
        $this->assertPdfPages($css, '<ol>B</ol>', ['[AB']);
    }

    public function testGalleyOmitsTextAndLinksFromHiddenBlockSpans(): void
    {
        $html = '<style>span {display:block;content-visibility:hidden;contain-intrinsic-height:24px}</style>'
            .'<h2><span><a href="#x">Hidden</a></span>Fees</h2><p id=x>Total</p>';
        $pdf = Pdf::html($html, internalLinks: true)->output();
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertStringNotContainsString(bin2hex('Hidden'), $pdf);
        self::assertStringContainsString('/Title <'.bin2hex('Fees').'>', $pdf);
    }

    public function testAHiddenBlockSpanKeepsItsOwnCounter(): void
    {
        $css = 'body {counter-reset:n} strong {display:flow-root;content-visibility:hidden;counter-increment:n}'
            .'strong::before {content:"X";counter-increment:n} p::after {content:counter(n)}';
        $this->assertPdfPages($css, '<p><strong>Hidden</strong>A</p>', ['A1']);
    }

    #[TestWith(['contain-intrinsic-height:16px', 180])]
    #[TestWith(['contain-intrinsic-height:none', 120])]
    #[TestWith(['contain-intrinsic-height:16px;max-height:0', 120])]
    public function testTheLabelCanSelectTheFirstSheet(string $rule, int $width): void
    {
        $css = '@page {size:120px 80px;margin:0} @page Cover {size:180px 80px}'
            .'p::before {'.self::HIDDEN.';page:Cover;'.$rule.'}';
        $pdf = Pdf::html('<style>'.$css.'</style><p>Total</p>');
        self::assertSame($width, $pdf->paper->widthPx);
    }

    public function testBlockLeadersAreInvalidForHiddenLabels(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>p::after {'.self::HIDDEN.';content:leader(dotted) "A"}</style><p>B</p>');
    }

    #[TestWith(['before', 'hidden'])]
    #[TestWith(['after', 'hidden'])]
    #[TestWith(['before', 'auto'])]
    #[TestWith(['after', 'visible'])]
    public function testGeneratedBlocksAndBlockSpansProduceTheSamePdf(string $side, string $value): void
    {
        $rule = 'display:block;content-visibility:'.$value
            .';contain-intrinsic-size:none 24px;border:2px solid red;padding:4px';
        $span = '<span>Orders</span>';
        $html = '<style>p::'.$side.' {content:"Orders";'.$rule.'}</style><p>Fees</p>';
        $reference = '<style>span {'.$rule.'}</style><p>'.($side === 'before' ? $span.'Fees' : 'Fees'.$span).'</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testContentVisibilityAppliesIndependentlyToBeforeAndAfter(): void
    {
        $css = 'p::before,p::after {'.self::HIDDEN.'} p::after {content-visibility:visible;content:"B"}';
        $this->assertPdfPages($css, '<p>A</p>', ['AB']);
    }

    #[TestWith(['attr(data-code raw-string)', '<p data-code="">A</p>'])]
    #[TestWith(['attr(title, attr(data-code raw-string))', '<p title="X">A</p>'])]
    #[TestWith(['attr(title, attr(data-code raw-string))', '<p data-code="X">A</p>'])]
    #[TestWith(['attr(data-code)', '<p>A</p>'])]
    #[TestWith(['""', '<p>A</p>'])]
    public function testAnEmptyLabelStillReservesSpace(string $content, string $body): void
    {
        $css = 'p::before {'.self::HIDDEN.';content:'.$content.';contain-intrinsic-height:24px}';
        self::assertSame([[['A', 10, 48]]], $this->lines($this->pages($body, $css, self::SHEET)));
    }

    public function testContentVisibilityCannotRevealAHiddenParent(): void
    {
        $css = 'p {content-visibility:hidden} p::before {display:block;content:"A";content-visibility:visible}';
        $this->assertPdfPages($css, '<p>Orders</p>Fees', ['Fees']);
    }

    public function testAPrintRuleCanRevealTheLabel(): void
    {
        $css = 'p::before {'.self::HIDDEN.';content:"Orders"} @media print {p::before {content-visibility:visible}}';
        $this->assertPdfPages($css, '<p>Fees</p>', ['OrdersFees']);
    }
}
