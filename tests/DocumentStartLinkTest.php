<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class DocumentStartLinkTest extends TestCase
{
    private static function render(string $body, string $css = ''): string
    {
        $html = '<title>Notes</title><style>@page{size:120px 60px;margin:5px;counter-set:page 1}'
            .'p{break-before:page}'.$css.'</style>Cover'.$body;

        return Pdf::html($html, internalLinks: true)->output();
    }

    private static function pages(string $pdf): array
    {
        preg_match_all('~(\d+) 0 obj\n<< /Type /Page ~', $pdf, $pages);

        return $pages[1];
    }

    #[TestWith(['#'])]
    #[TestWith([' # '])]
    #[TestWith(['#top'])]
    #[TestWith(['#ToP'])]
    #[TestWith(['#%74op'])]
    #[TestWith(['#T%4Fp'])]
    #[TestWith(['&#9;#to&#10;p&#13;'])]
    public function testTheLinkGoesToTheTopOfTheFirstPhysicalSheet(string $href): void
    {
        $pdf = self::render('<p><a href="'.$href.'">Top</a></p>', 'p{break-before:right}');
        $pages = self::pages($pdf);
        self::assertCount(3, $pages);
        self::assertStringContainsString("/Subtype /Link /P {$pages[2]} 0 R", $pdf);
        self::assertStringContainsString("/Dest [{$pages[0]} 0 R /XYZ 0.000000 45.000000 null]", $pdf);
    }

    #[TestWith(['upright', '0.000000 53.625000'])]
    #[TestWith(['rotate-left', '97.875000 53.625000'])]
    #[TestWith(['rotate-right', '0.000000 0.000000'])]
    public function testTheDestinationUsesTheFirstSheetsRotation(string $rotation, string $position): void
    {
        $css = '@page :first{size:130.5px 71.5px;page-orientation:'.$rotation.'}';
        $pdf = self::render('<p><a href="#">Top</a></p>', $css);
        $pages = self::pages($pdf);
        self::assertStringContainsString("/Dest [{$pages[0]} 0 R /XYZ {$position} null]", $pdf);
    }

    #[TestWith(['#top', '<p id=top>Part</p>'])]
    #[TestWith(['#top', '<p><a name=top>Part</a></p>'])]
    #[TestWith(['#TOP', '<p id=TOP>Part</p>'])]
    #[TestWith(['#%74op', '<p id=top>Part</p>'])]
    #[TestWith(['#%74op', '<p id="%74op">Part</p>'])]
    public function testAnElementTakesPrecedenceOverTheTopFallback(string $href, string $target): void
    {
        $pdf = self::render($target.'<p><a href="'.$href.'">Top</a></p>');
        $pages = self::pages($pdf);
        self::assertCount(3, $pages);
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 0.000000 41.250000 null]", $pdf);
    }

    #[TestWith(['<div hidden id=top>Part</div>'])]
    #[TestWith(['<div style="display:none"><a name=top>Part</a></div>'])]
    public function testHiddenTargetsDoNotRedirectToTheFirstSheet(string $target): void
    {
        $pdf = self::render($target.'<p><a href="#top">Top</a></p>');
        self::assertStringNotContainsString('/Annots', $pdf);
    }

    #[TestWith([''])]
    #[TestWith([' &#9; '])]
    #[TestWith(['#%2574op'])]
    #[TestWith(['#top%20'])]
    #[TestWith(['##top'])]
    #[TestWith(['#tops'])]
    #[TestWith(['/file#top'])]
    #[TestWith(['https://example.org/#'])]
    public function testOnlyAnEmptyFragmentOrTheWordTopActivatesTheFallback(string $href): void
    {
        self::assertStringNotContainsString('/Annots', self::render('<p><a href="'.$href.'">Top</a></p>'));
    }

    #[TestWith(['#'])]
    #[TestWith(['#top'])]
    public function testTheDocumentStartHasNoElementTextOrPageCounter(string $href): void
    {
        $body = '<p><a href="'.$href.'">Top</a></p>';
        $css = 'a::after{content:target-text(attr(href)) target-counter(attr(href),page)}';
        self::assertSame(self::render($body), self::render($body, $css));
    }

    public function testLinksToTheTopKeepTheirAccessibleNames(): void
    {
        $body = '<p><a href="#" aria-label="Top of notes">Top</a></p>';
        $pdf = self::render($body);
        self::assertSame(1, preg_match('~/Alt (\d+) 0 R~', $pdf, $alt));
        self::assertStringContainsString($alt[1]." 0 obj\n<".bin2hex('Top of notes').'>', $pdf);
        self::assertStringNotContainsString('/Annots', Pdf::html($body)->output());
    }
}
