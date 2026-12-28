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
    public function testTheOpeningPageSurvivesPaginationRetry(): void
    {
        $html = '<style>@page{size:96px 40px;margin:0}@page Notes{size:10px 20px}</style>'
            .'A<p style="break-after:avoid">H</p>B<br>C<div style="page:Notes">'.str_repeat('Z', 8189).'</div>';
        $pdf = Pdf::html($html, initialView: new InitialView(page: 8191));
        self::assertCount(8191, $pdf->papers);
        self::assertOpeningPage($pdf->output(), 8191);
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

    private static function afterCatalog(string $bytes): string
    {
        return explode("\nxref\n", explode("endobj\n", $bytes, 2)[1], 2)[0];
    }

    private static function assertOpeningPage(string $bytes, int $page): void
    {
        preg_match_all('~^(\d+) 0 obj\n<< /Type /Page /Parent~m', $bytes, $pages);
        $object = $pages[1][$page - 1];
        $catalog = explode('endobj', $bytes, 2)[0];
        self::assertSame(1, substr_count($catalog, '/OpenAction'));
        self::assertStringContainsString("/OpenAction [{$object} 0 R /Fit]", $catalog);
    }
}
