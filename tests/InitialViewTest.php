<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\InitialView;
use PocketArc\Galley\NavigationPanel;
use PocketArc\Galley\PageFit;
use PocketArc\Galley\PageLayout;
use PocketArc\Galley\Pdf;

final class InitialViewTest extends TestCase
{
    private const string GUIDE = '<html lang="en"><title>Guide</title><h1>Cover</h1>'
        .'<a href="#fees">Fees</a><h2 id="fees" style="break-before:page">Fees</h2>';

    public function testAnEmptyViewPreservesTheOriginalPdf(): void
    {
        $plain = Pdf::html(self::GUIDE)->output();
        self::assertSame($plain, Pdf::html(self::GUIDE, initialView: new InitialView())->output());
        self::assertStringNotContainsString('/OpenAction', $plain);
        self::assertStringNotContainsString('/PageLayout', $plain);
        self::assertStringNotContainsString('/PageMode', $plain);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    public function testTheOpeningPageCountsBlankSheetsAndIgnoresPageLabels(int $page): void
    {
        $html = '<style>@page{counter-reset:page 1;@bottom-center{content:counter(page)}}'
            .'h2{break-before:right}</style><h1>Cover</h1><h2>Fees</h2>';
        $pdf = Pdf::html($html, initialView: new InitialView(page: $page));
        self::assertCount(3, $pdf->papers);
        $bytes = $pdf->output();
        self::assertStringContainsString('/PageLabels', $bytes);
        self::assertSame(3, substr_count($bytes, '/S /D /St 2'));
        self::assertOpeningPage($bytes, $page);
    }

    #[TestWith([PageLayout::SinglePage, 'SinglePage'])]
    #[TestWith([PageLayout::OneColumn, 'OneColumn'])]
    #[TestWith([PageLayout::TwoColumnLeft, 'TwoColumnLeft'])]
    #[TestWith([PageLayout::TwoColumnRight, 'TwoColumnRight'])]
    public function testPageLayoutsUsePdfNames(PageLayout $layout, string $name): void
    {
        $bytes = Pdf::html(self::GUIDE, initialView: new InitialView(layout: $layout))->output();
        self::assertStringContainsString('/PageLayout /'.$name.' ', $bytes);
        self::assertStringNotContainsString('/OpenAction', $bytes);
        self::assertStringNotContainsString('/PageMode', $bytes);
    }

    #[TestWith([NavigationPanel::Bookmarks, 'UseOutlines'])]
    #[TestWith([NavigationPanel::Thumbnails, 'UseThumbs'])]
    #[TestWith([NavigationPanel::None, 'UseNone'])]
    public function testThePanelDoesNotChangeTheOutline(NavigationPanel $panel, string $name): void
    {
        $bytes = Pdf::html(self::GUIDE, initialView: new InitialView(panel: $panel))->output();
        self::assertStringContainsString('/PageMode /'.$name.' ', $bytes);
        self::assertStringContainsString('/Outlines ', $bytes);
        self::assertStringNotContainsString('/OpenAction', $bytes);
        self::assertStringNotContainsString('/PageLayout', $bytes);
        self::assertSame(self::afterCatalog(Pdf::html(self::GUIDE)->output()), self::afterCatalog($bytes));
    }

    #[TestWith([''])]
    #[TestWith(['<h1 hidden>Cover</h1>'])]
    #[TestWith(['<h2 style="bookmark-level:none">Fees</h2>'])]
    public function testARequestForBookmarksNeedsAnOutline(string $html): void
    {
        $view = new InitialView(panel: NavigationPanel::Bookmarks);
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html, initialView: $view)->output());
    }

    public function testTheInitialViewPreservesLinksTagsAndTitlePreferences(): void
    {
        $view = new InitialView(page: 2, panel: NavigationPanel::Bookmarks, layout: PageLayout::OneColumn);
        $plain = Pdf::html(self::GUIDE, internalLinks: true, namedDestinations: ['fees']);
        $pdf = Pdf::html(self::GUIDE, internalLinks: true, namedDestinations: ['fees'], initialView: $view);
        $bytes = $pdf->output();
        self::assertEquals($plain->papers, $pdf->papers);
        self::assertSame(self::afterCatalog($plain->output()), self::afterCatalog($bytes));
        self::assertOpeningPage($bytes, 2);
        $catalog = explode('endobj', $bytes, 2)[0];
        foreach (['/PageMode /UseOutlines', '/PageLayout /OneColumn', '/Lang (en)', '/DisplayDocTitle true',
            '/Outlines ', '/Dests ', '/MarkInfo << /Marked true >>', '/StructTreeRoot '] as $expected) {
            self::assertStringContainsString($expected, $catalog);
        }
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    #[TestWith([PHP_INT_MIN])]
    public function testTheOpeningPageStartsAtOne(int $page): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The opening page must be at least 1.');
        new InitialView(page: $page);
    }

    #[TestWith([3])]
    #[TestWith([PHP_INT_MAX])]
    public function testTheOpeningPageMustExist(int $page): void
    {
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('The opening page must not exceed the number of sheets in the PDF.');
        Pdf::html(self::GUIDE, initialView: new InitialView(page: $page));
    }

    #[RunInSeparateProcess]
    #[TestWith([null, '/Fit'])]
    #[TestWith([PageFit::PrintableArea, '/FitR 0.000000 0.000000 7.500000 15.000000'])]
    public function testTheOpeningPageSurvivesPaginationRetry(?PageFit $fit, string $expected): void
    {
        $html = '<style>@page{size:96px 40px;margin:0}@page Notes{size:10px 20px}</style>'
            .'A<p style="break-after:avoid">H</p>B<br>C<div style="page:Notes">'.str_repeat('Z', 8189).'</div>';
        $pdf = Pdf::html($html, initialView: new InitialView(page: 8191, fit: $fit));
        self::assertCount(8191, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 8191, $expected);
    }

    public function testAnEmptyDocumentStillHasOneSheet(): void
    {
        $view = new InitialView(page: 1, panel: NavigationPanel::Thumbnails);
        $pdf = Pdf::html('', initialView: $view);
        self::assertCount(1, $pdf->papers);
        self::assertStringContainsString('/PageMode /UseThumbs', $pdf->output());
        self::assertOpeningPage($pdf->output(), 1);
    }

    public function testTheOpeningPageCanBeRotated(): void
    {
        $html = '<style>@page Notes{page-orientation:rotate-left}</style>Cover<p style="page:Notes">Rates</p>';
        $bytes = Pdf::html($html, initialView: new InitialView(page: 2))->output();
        self::assertStringContainsString('/Rotate 270', $bytes);
        self::assertOpeningPage($bytes, 2);
    }

    #[RequiresFunction('gzcompress')]
    public function testTheOpeningPageCanUseACompressedStream(): void
    {
        $html = self::GUIDE.str_repeat('Rates ', 60);
        $plain = Pdf::html($html, compress: true)->output();
        $bytes = Pdf::html($html, compress: true, initialView: new InitialView(page: 2))->output();
        self::assertStringContainsString('/FlateDecode', $bytes);
        self::assertSame(self::afterCatalog($plain), self::afterCatalog($bytes));
        self::assertOpeningPage($bytes, 2);
    }

    #[TestWith(['', 1, '30.000000'])]
    #[TestWith(['page', 2, '45.000000'])]
    #[TestWith(['right', 3, '45.000000'])]
    public function testTheOpeningViewFollowsTheTargetAcrossPageBreaks(string $break, int $page, string $top): void
    {
        $rule = $break === '' ? '' : 'h2 {break-before:'.$break.'}';
        $html = '<style>@page {size:120px 60px;margin:0;counter-reset:page 1}'.$rule.'</style>'
            .'<p>Intro</p><h2 id="fees">Fees</h2>';
        $bytes = Pdf::html($html, initialView: new InitialView(target: 'fees'))->output();
        self::assertOpeningPage($bytes, $page, '/XYZ 0.000000 '.$top.' null');
    }

    public function testTheOpeningTargetDoesNotExportItsNameOrEnableLinks(): void
    {
        $html = '<a href="#private">Go</a><p id="private">Rates</p>';
        $plain = Pdf::html($html)->output();
        $bytes = Pdf::html($html, initialView: new InitialView(target: 'private'))->output();
        self::assertSame(self::afterCatalog($plain), self::afterCatalog($bytes));
        foreach (['/Names', '/Annots', '/URI', '/JavaScript', 'private', bin2hex('private')] as $entry) {
            self::assertStringNotContainsString($entry, $bytes);
        }
        self::assertStringContainsString('/OpenAction [', $bytes);
    }

    #[TestWith(['rotate-left', '90.000000 45.000000'])]
    #[TestWith(['rotate-right', '0.000000 30.000000'])]
    public function testTheOpeningViewMatchesLinksAndNamedDestinationsOnRotatedSheets(string $orientation, string $position): void
    {
        $html = '<style>@page {size:120px 60px;margin:0} p {page:N} @page N {page-orientation:'.$orientation.'}'
            .'a::after {content:leader(dotted) target-counter(attr(href),page)}</style>'
            .'<a href="#t">A</a><p id="t">Fees</p>';
        $bytes = Pdf::html($html, internalLinks: true, namedDestinations: ['t'], initialView: new InitialView(target: 't'))->output();
        self::assertOpeningPage($bytes, 2, '/XYZ '.$position.' null');
        self::assertSame(1, preg_match('~/OpenAction (\[[^\]]+\])~', $bytes, $open));
        self::assertStringContainsString('/Dest '.$open[1], $bytes);
        self::assertSame(1, preg_match('~/Names \[<74> (\d+) 0 R\]~', $bytes, $names));
        self::assertStringContainsString("\n".$names[1]." 0 obj\n".$open[1]."\nendobj", $bytes);
        self::assertStringContainsString('/Contents <'.bin2hex('A..........2').'>', $bytes);
    }

    public function testAnIdTakesPrecedenceOverAnEarlierNamedAnchor(): void
    {
        $html = '<style>@page {size:120px 60px;margin:0}</style>'
            .'<a name="fees">Link</a><p id="fees">First</p><p id="fees">Second</p>';
        $bytes = Pdf::html($html, initialView: new InitialView(target: 'fees'))->output();
        self::assertOpeningPage($bytes, 1, '/XYZ 0.000000 30.000000 null');
    }

    #[TestWith(['0'])]
    #[TestWith(['%41'])]
    #[TestWith(['#fees'])]
    #[TestWith(['top'])]
    #[TestWith(['café'])]
    #[TestWith(['東京'])]
    public function testTheOpeningTargetUsesLiteralNames(string $name): void
    {
        $html = '<style>@page {size:120px 60px;margin:0}</style><p id="A">Title</p><a name="'.$name.'">Fees</a>';
        $bytes = Pdf::html($html, initialView: new InitialView(target: $name))->output();
        self::assertOpeningPage($bytes, 1, '/XYZ 0.000000 30.000000 null');
        self::assertStringNotContainsString('/Dests', $bytes);
    }

    #[TestWith([''])]
    #[TestWith(['<h2 id="Fees">Fees</h2>'])]
    #[TestWith(['<title id="fees">Title</title>'])]
    #[TestWith(['<h2 hidden id="fees">Fees</h2>'])]
    #[TestWith(['<div style="display:none"><p id="fees">Hidden</p></div><p id="fees">Visible</p>'])]
    #[TestWith(['<a name="fees">Link</a><p hidden id="fees">Fees</p>'])]
    public function testAHiddenOrMissingTargetHasNoOpeningPosition(string $html): void
    {
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('The opening target must match an HTML ID or anchor name that has a position in the PDF.');
        Pdf::html($html, initialView: new InitialView(target: 'fees'));
    }

    #[TestWith([''])]
    #[TestWith(["a\0b"])]
    #[TestWith(["\xff"])]
    public function testInvalidOpeningTargetsAreRejected(string $target): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The opening target must be a nonempty UTF-8 string without null bytes.');
        new InitialView(target: $target);
    }

    public function testTheOpeningPageAndTargetAreMutuallyExclusive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose either an opening page or an opening target.');
        new InitialView(page: 1, target: 'fees');
    }

    public function testTheLastLineMovesWithItsLinkTarget(): void
    {
        $html = '<style>@page {size:96px 80px;margin:0} p{widows:2}</style>'
            .'<p><a href="#end">A</a><br>B<br>C<br>D<br><span id="end">E</span></p>';
        $bytes = Pdf::html($html, internalLinks: true, initialView: new InitialView(target: 'end'))->output();
        self::assertOpeningPage($bytes, 2, '/XYZ 0.000000 45.000000 null');
        self::assertSame(1, preg_match('~/OpenAction (\[[^\]]+\])~', $bytes, $open));
        self::assertStringContainsString('/Dest '.$open[1], $bytes);
    }

    public function testTheOpeningViewFollowsWrappedInlineText(): void
    {
        $html = '<style>@page {size:48px 20px;margin:0}</style>ABC <span id="fees">DEF</span>';
        $bytes = Pdf::html($html, initialView: new InitialView(target: 'fees'))->output();
        self::assertOpeningPage($bytes, 2, '/XYZ 0.000000 15.000000 null');
    }

    #[RunInSeparateProcess]
    #[TestWith([null, 'null'])]
    #[TestWith([125, '1.25'])]
    public function testTheOpeningTargetSurvivesPaginationRetry(?int $zoomPercent, string $factor): void
    {
        $html = '<style>@page {size:96px 40px;margin:0} @page Notes {size:10px 20px}</style>'
            .'A<p style="break-after:avoid">H</p>B<br>C<div style="page:Notes">'.str_repeat('Z', 8188)
            .'<span id="last">Z</span></div>';
        $pdf = Pdf::html($html, initialView: new InitialView(target: 'last', zoomPercent: $zoomPercent));
        self::assertCount(8191, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 8191, '/XYZ 0.000000 15.000000 '.$factor);
    }

    public function testAnOpeningTargetCanShareTheViewWithAPanelAndLayout(): void
    {
        $view = new InitialView(panel: NavigationPanel::Bookmarks, layout: PageLayout::OneColumn, target: 'fees');
        $bytes = Pdf::html(self::GUIDE, initialView: $view)->output();
        self::assertStringContainsString('/PageMode /UseOutlines /PageLayout /OneColumn', $bytes);
        self::assertOpeningPage($bytes, 2, '/XYZ 0.000000 756.000000 null');
    }

    public function testAnUnpublishedTargetDoesNotNeedPdfStringEncoding(): void
    {
        $name = str_repeat('x', 65536);
        $pdf = Pdf::html('<p id="'.$name.'">Fees</p>', initialView: new InitialView(target: $name));
        self::assertStringNotContainsString('/Dests', $pdf->output());
        self::assertOpeningPage($pdf->output(), 1, '/XYZ 0.000000 756.000000 null');
    }

    #[RequiresFunction('gzcompress')]
    public function testOpeningAtATargetKeepsTheCompressedPageContent(): void
    {
        $html = self::GUIDE.str_repeat('Rates ', 60);
        $plain = Pdf::html($html, compress: true)->output();
        $bytes = Pdf::html($html, compress: true, initialView: new InitialView(target: 'fees'))->output();
        self::assertStringContainsString('/FlateDecode', $bytes);
        self::assertSame(self::afterCatalog($plain), self::afterCatalog($bytes));
        self::assertOpeningPage($bytes, 2, '/XYZ 0.000000 756.000000 null');
    }

    public function testTheOpeningViewUsesTheFirstFragmentOfALongBlock(): void
    {
        $html = '<style>@page {size:48px 20px;margin:0}</style><p id="fees">123456789ABC</p>';
        $pdf = Pdf::html($html, initialView: new InitialView(target: 'fees'));
        self::assertCount(3, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 1, '/XYZ 0.000000 15.000000 null');
    }

    #[TestWith([8, '0.08'])]
    #[TestWith([99, '0.99'])]
    #[TestWith([100, '1.00'])]
    #[TestWith([125, '1.25'])]
    #[TestWith([3200, '32.00'])]
    public function testZoomAloneOpensTheFirstSheet(int $percent, string $factor): void
    {
        $view = new InitialView(zoomPercent: $percent);
        $bytes = Pdf::html('', initialView: $view)->output();
        self::assertOpeningPage($bytes, 1, '/XYZ 0.000000 792.000000 '.$factor);
        self::assertSame($bytes, Pdf::html('', initialView: new InitialView(page: 1, zoomPercent: $percent))->output());
    }

    #[TestWith([2])]
    #[TestWith([3])]
    public function testZoomUsesTheSelectedSheetAfterABlankPage(int $page): void
    {
        $html = '<style>@page{size:120px 60px;margin:0;counter-reset:page 1} h2{break-before:right}</style>'
            .'<p>Guide</p><h2>Fees</h2>';
        $pdf = Pdf::html($html, initialView: new InitialView(page: $page, zoomPercent: 150));
        self::assertCount(3, $pdf->papers);
        self::assertOpeningPage($pdf->output(), $page, '/XYZ 0.000000 45.000000 1.50');
    }

    #[TestWith(['upright', '0.000000 45.000000'])]
    #[TestWith(['rotate-left', '90.000000 45.000000'])]
    #[TestWith(['rotate-right', '0.000000 0.000000'])]
    public function testOpeningZoomUsesTheDisplayedTopLeftCorner(string $orientation, string $position): void
    {
        $html = '<style>@page N {size:120px 60px;margin:0;page-orientation:'.$orientation.'}</style>'
            .'Cover<p style="page:N">Fees</p>';
        $bytes = Pdf::html($html, initialView: new InitialView(page: 2, zoomPercent: 104))->output();
        self::assertOpeningPage($bytes, 2, '/XYZ '.$position.' 1.04');
    }

    #[TestWith(['rotate-left', '90.000000 45.000000'])]
    #[TestWith(['rotate-right', '0.000000 30.000000'])]
    public function testZoomFollowsARotatedTarget(string $orientation, string $position): void
    {
        $html = '<style>@page N{size:120px 60px;margin:0;page-orientation:'.$orientation.'}</style>'
            .'Cover<p style="page:N" id="fees">Fees</p>';
        $bytes = Pdf::html($html, initialView: new InitialView(target: 'fees', zoomPercent: 125))->output();
        self::assertOpeningPage($bytes, 2, '/XYZ '.$position.' 1.25');
        self::assertStringNotContainsString('/Names', $bytes);
    }

    public function testOpeningZoomPreservesLinksAndNamedDestinations(): void
    {
        $args = ['internalLinks' => true, 'namedDestinations' => ['fees']];
        $plain = Pdf::html(self::GUIDE, ...$args)->output();
        $view = new InitialView(target: 'fees', zoomPercent: 175);
        $bytes = Pdf::html(self::GUIDE, ...$args, initialView: $view)->output();
        self::assertOpeningPage($bytes, 2, '/XYZ 0.000000 756.000000 1.75');
        self::assertStringContainsString('/XYZ 0.000000 756.000000 null]', $bytes);
        self::assertSame(self::afterCatalog($plain), self::afterCatalog($bytes));
    }

    #[TestWith([PHP_INT_MIN])]
    #[TestWith([-1])]
    #[TestWith([0])]
    #[TestWith([7])]
    #[TestWith([3201])]
    #[TestWith([PHP_INT_MAX])]
    public function testZoomOutsideTheSupportedRangeIsRejected(int $percent): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The opening zoom must be between 8% and 3200%.');
        new InitialView(zoomPercent: $percent);
    }

    public function testZoomStillRequiresAnExistingPage(): void
    {
        $this->expectException(OutOfBoundsException::class);
        Pdf::html(self::GUIDE, initialView: new InitialView(page: 3, zoomPercent: 125));
    }

    public function testZoomStillRequiresAVisibleTarget(): void
    {
        $this->expectException(OutOfBoundsException::class);
        Pdf::html('<p hidden id="fees">Fees</p>', initialView: new InitialView(target: 'fees', zoomPercent: 125));
    }

    public function testZoomWorksWithThePanelAndLayout(): void
    {
        $view = new InitialView(panel: NavigationPanel::Bookmarks, layout: PageLayout::TwoColumnRight, zoomPercent: 85);
        $bytes = Pdf::html(self::GUIDE, initialView: $view)->output();
        self::assertStringContainsString('/PageMode /UseOutlines /PageLayout /TwoColumnRight', $bytes);
        self::assertOpeningPage($bytes, 1, '/XYZ 0.000000 792.000000 0.85');
    }

    #[RequiresFunction('gzcompress')]
    public function testZoomOnlyChangesTheCatalogInACompressedPdf(): void
    {
        $html = self::GUIDE.str_repeat('Fees ', 60);
        $plain = Pdf::html($html, compress: true);
        $pdf = Pdf::html($html, compress: true, initialView: new InitialView(page: 2, zoomPercent: 110));
        self::assertEquals($plain->papers, $pdf->papers);
        self::assertStringContainsString('/FlateDecode', $pdf->output());
        self::assertSame(self::afterCatalog($plain->output()), self::afterCatalog($pdf->output()));
        self::assertOpeningPage($pdf->output(), 2, '/XYZ 0.000000 792.000000 1.10');
    }

    public function testZoomUsesTheTrimCornerWithBleedAndMarks(): void
    {
        $html = '<style>@page{size:120px 60px;margin:0;bleed:4px;marks:crop}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(zoomPercent: 105))->output();
        self::assertStringContainsString('/MediaBox [-21.00 -21.00 111.00 66.00]', $bytes);
        self::assertOpeningPage($bytes, 1, '/XYZ 0.000000 45.000000 1.05');
    }

    public function testOpeningZoomFollowsTheFirstFragmentOfAWrappedTarget(): void
    {
        $html = '<style>@page{size:48px 20px;margin:0}</style>ABC <span id="fees">DEFGHIJK</span>';
        $pdf = Pdf::html($html, initialView: new InitialView(target: 'fees', zoomPercent: 200));
        self::assertCount(3, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 2, '/XYZ 0.000000 15.000000 2.00');
    }

    public function testZoomPreservesFractionalPageDimensions(): void
    {
        $html = '<style>@page{size:A4}</style>Fees';
        $pdf = Pdf::html($html, initialView: new InitialView(zoomPercent: 101));
        self::assertOpeningPage($pdf->output(), 1, '/XYZ 0.000000 841.889764 1.01');
    }

    #[TestWith([PageFit::Sheet, '/Fit'])]
    #[TestWith([PageFit::Width, '/FitH 792.000000'])]
    #[TestWith([PageFit::Height, '/FitV 0.000000'])]
    #[TestWith([PageFit::Trim, '/FitR 0 0 612.000000 792.000000'])]
    #[TestWith([PageFit::PrintableArea, '/FitR 36.000000 36.000000 576.000000 756.000000'])]
    public function testFitAloneUsesTheFirstSheet(PageFit $fit, string $expected): void
    {
        $bytes = Pdf::html('', initialView: new InitialView(fit: $fit))->output();
        self::assertOpeningPage($bytes, 1, $expected);
        self::assertSame($bytes, Pdf::html('', initialView: new InitialView(page: 1, fit: $fit))->output());
    }

    public function testFittingTheWholeSheetPreservesTheOriginalPageView(): void
    {
        $plain = Pdf::html(self::GUIDE, initialView: new InitialView(page: 2))->output();
        $view = new InitialView(page: 2, fit: PageFit::Sheet);
        self::assertSame($plain, Pdf::html(self::GUIDE, initialView: $view)->output());
    }

    #[TestWith([PageFit::Width, '/FitH 66.000000'])]
    #[TestWith([PageFit::Height, '/FitV -21.000000'])]
    #[TestWith([PageFit::Trim, '/FitR 0 0 90.000000 45.000000'])]
    public function testWidthAndHeightIncludeBleedAndMarks(PageFit $fit, string $expected): void
    {
        $html = '<style>@page{size:120px 60px;margin:0;marks:crop;bleed:4px}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: $fit))->output();
        self::assertStringContainsString('/MediaBox [-21.00 -21.00 111.00 66.00]', $bytes);
        self::assertOpeningPage($bytes, 1, $expected);
    }

    public function testTrimUsesTheExactSheetDimensions(): void
    {
        $html = '<style>@page{size:A4;margin:0;marks:crop}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: PageFit::Trim))->output();
        self::assertOpeningPage($bytes, 1, '/FitR 0 0 595.275591 841.889764');
    }

    public function testThePrintableAreaExcludesMarginsBordersAndPadding(): void
    {
        $html = '<style>@page{size:150px 90px;margin:6px 7px 8px 9px;padding:2px 4px 6px 8px;border:2px solid}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: PageFit::PrintableArea))->output();
        self::assertOpeningPage($bytes, 1, '/FitR 14.250000 12.000000 102.750000 60.000000');
    }

    #[TestWith(['upright'])]
    #[TestWith(['rotate-left'])]
    #[TestWith(['rotate-right'])]
    public function testFitUsesUnrotatedCoordinates(string $orientation): void
    {
        $html = '<style>@page {size:120px 60px;margin:0}@page N{size:160px 80px;margin:5px 6px 7px 8px;'
            .'page-orientation:'.$orientation.'}</style>A<p style="page:N">B</p>';
        $view = new InitialView(page: 2, fit: PageFit::PrintableArea);
        self::assertOpeningPage(Pdf::html($html, initialView: $view)->output(), 2, '/FitR 6.000000 5.250000 115.500000 56.250000');
    }

    public function testThePrintableAreaStaysWithinFractionalTrimEdges(): void
    {
        $html = '<style>@page{size:100.25pt 200.125pt;margin:0}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: PageFit::PrintableArea))->output();
        self::assertOpeningPage($bytes, 1, '/FitR 0.000000 0.000000 100.250000 200.125000');
    }

    public function testThePrintableAreaStartsAtThePhysicalTopEdge(): void
    {
        $html = '<style>@page{size:100.7pt 200.5pt;margin:4px 5px 6px 7px}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: PageFit::PrintableArea))->output();
        self::assertOpeningPage($bytes, 1, '/FitR 5.250000 4.750000 96.750000 197.500000');
    }

    public function testTheOpeningFitUsesTheInsertedBlankSheet(): void
    {
        $html = '<style>@page{size:120px 60px;margin:0}@page :blank{size:192px 144px;margin:12px}'
            .'h2{break-before:right}</style>A<h2>Fees</h2>';
        $pdf = Pdf::html($html, initialView: new InitialView(page: 2, fit: PageFit::PrintableArea));
        self::assertCount(3, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 2, '/FitR 9.000000 9.000000 135.000000 99.000000');
    }

    public function testTheOpeningFitRequiresAnExistingSheet(): void
    {
        $this->expectException(OutOfBoundsException::class);
        Pdf::html(self::GUIDE, initialView: new InitialView(page: 3, fit: PageFit::Width));
    }

    public function testFitAndZoomAreMutuallyExclusive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set either an opening fit or a zoom percentage.');
        new InitialView(zoomPercent: 125, fit: PageFit::Trim);
    }

    public function testAnOpeningFitCannotUseAnElementTarget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Fit cannot be combined with target.');
        new InitialView(target: 'fees', fit: PageFit::Height);
    }

    public function testFitKeepsThePanelLayoutAndLinks(): void
    {
        $args = ['internalLinks' => true, 'namedDestinations' => ['fees']];
        $plain = Pdf::html(self::GUIDE, ...$args);
        foreach (PageFit::cases() as $fit) {
            $view = new InitialView(page: 2, panel: NavigationPanel::Bookmarks, layout: PageLayout::OneColumn, fit: $fit);
            $pdf = Pdf::html(self::GUIDE, ...$args, initialView: $view);
            self::assertStringContainsString('/PageMode /UseOutlines /PageLayout /OneColumn', $pdf->output());
            self::assertSame(self::afterCatalog($plain->output()), self::afterCatalog($pdf->output()));
            self::assertEquals($plain->papers, $pdf->papers);
        }
    }

    #[RequiresFunction('gzcompress')]
    public function testFitPreservesCompressedPageContent(): void
    {
        $html = self::GUIDE.str_repeat('Rates ', 60);
        $plain = Pdf::html($html, compress: true)->output();
        $view = new InitialView(page: 2, fit: PageFit::Width);
        $bytes = Pdf::html($html, compress: true, initialView: $view)->output();
        self::assertStringContainsString('/FlateDecode', $bytes);
        self::assertSame(self::afterCatalog($plain), self::afterCatalog($bytes));
        self::assertOpeningPage($bytes, 2, '/FitH 792.000000');
    }

    public function testNegativeBleedCannotEnlargeTheOpeningView(): void
    {
        $html = '<style>@page{size:120px 60px;margin:0;bleed:-4px}</style>Fees';
        $bytes = Pdf::html($html, initialView: new InitialView(fit: PageFit::Width))->output();
        self::assertOpeningPage($bytes, 1, '/FitH 45.000000');
    }

    private static function afterCatalog(string $bytes): string
    {
        return explode("\nxref\n", explode("endobj\n", $bytes, 2)[1], 2)[0];
    }

    private static function assertOpeningPage(string $bytes, int $page, string $view = '/Fit'): void
    {
        preg_match_all('~^(\d+) 0 obj\n<< /Type /Page /Parent~m', $bytes, $pages);
        $object = $pages[1][$page - 1];
        $catalog = explode('endobj', $bytes, 2)[0];
        self::assertSame(1, substr_count($catalog, '/OpenAction'));
        self::assertStringContainsString("/OpenAction [{$object} 0 R {$view}]", $catalog);
    }
}
