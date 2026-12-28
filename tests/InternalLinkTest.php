<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\InternalLink;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\LayoutTarget;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfLinks;
use PocketArc\Galley\PdfWriter;

final class InternalLinkTest extends TestCase
{
    private const string PAGE = '@page{size:120px 60px;margin:0}';

    private static function render(string $body, string $css = ''): string
    {
        return Pdf::html('<style>'.self::PAGE.$css.'</style>'.$body, internalLinks: true)->output();
    }

    private static function pageIds(string $pdf): array
    {
        preg_match_all('~(\d+) 0 obj\n<< /Type /Page ~', $pdf, $pages);

        return $pages[1];
    }

    public function testOnlyRequestedInternalLinksAddAnnotations(): void
    {
        $html = '<p><a href="#fees">Fees</a></p><h2 id="fees">Fees</h2>';
        $default = Pdf::html($html)->output();
        self::assertSame($default, Pdf::html($html, internalLinks: false)->output());
        self::assertStringNotContainsString('/Annots', $default);
        self::assertStringNotContainsString('/Link', $default);
        $linked = Pdf::html($html, internalLinks: true)->output();
        self::assertStringContainsString('/Annots [', $linked);
        self::assertStringContainsString('/Subtype /Link', $linked);
        self::assertStringNotContainsString('/URI', $linked);
    }

    public function testEachLinkPointsToTheCorrectPhysicalPage(): void
    {
        $pdf = self::render('A <a href="#t">f<b>e</b>es</a> Z<h2 id="t">Fees</h2>',
            'h2{break-before:right}@page{counter-reset:page 1}');
        $pages = self::pageIds($pdf);
        self::assertCount(3, $pages);
        self::assertStringContainsString("/Subtype /Link /P {$pages[0]} 0 R"
            .' /Rect [14.400000 30.000000 43.200000 45.000000] /Border [0 0 0]'
            ." /Dest [{$pages[2]} 0 R /XYZ 0.000000 45.000000 null] /Contents <66656573> /StructParent 3", $pdf);
        self::assertSame(1, preg_match('~(\d+) 0 obj\n<< /Type /StructElem /S /Link /P (\d+) 0 R~', $pdf, $ids));
        self::assertStringContainsString("/Nums [0 [{$ids[2]} 0 R {$ids[1]} 0 R {$ids[2]} 0 R] 1 []", $pdf);
        self::assertStringContainsString("] 3 {$ids[1]} 0 R]", $pdf);
        self::assertSame(1, preg_match('~/Annots \[(\d+) 0 R\]~', $pdf, $annotation));
        self::assertStringContainsString("/Type /OBJR /Pg {$pages[0]} 0 R /Obj {$annotation[1]} 0 R", $pdf);
    }

    public function testWrappedLinksShareOneTagAcrossPages(): void
    {
        $pdf = self::render('<a href="#t">ABCDEF</a><p id=t>X</p>',
            '@page{size:30px 20px}body{overflow-wrap:anywhere}');
        $pages = self::pageIds($pdf);
        self::assertCount(3, $pages);
        self::assertSame(1, substr_count($pdf, '/S /Link '));
        self::assertSame(2, substr_count($pdf, '/Type /OBJR'));
        self::assertSame(2, substr_count($pdf, '/Annots ['));
        self::assertSame(2, substr_count($pdf, '/Rect [0.000000 0.000000 21.600000 15.000000]'));
        self::assertSame(2, substr_count($pdf, "/Dest [{$pages[2]} 0 R /XYZ"));
        self::assertSame(1, preg_match('~(\d+) 0 obj\n<414243444546>~', $pdf, $label));
        self::assertSame(2, substr_count($pdf, "/Contents {$label[1]} 0 R /StructParent"));
        foreach ([$pages[0], $pages[1]] as $page) {
            self::assertStringContainsString("/Type /MCR /Pg {$page} 0 R /MCID 0", $pdf);
            self::assertStringContainsString("/Type /OBJR /Pg {$page} 0 R", $pdf);
        }
    }

    public function testTheLinkRectangleFollowsFontChangesAndSpacing(): void
    {
        $pdf = self::render('X<a href="#t">A<b>B</b></a>Z<p id=t>X</p>',
            'body{letter-spacing:2px}b{font-size:20px}');
        self::assertStringContainsString('/Rect [8.700000 26.250000 26.400000 45.000000]', $pdf);
    }

    public function testLinksRespectTheVisiblePartOfTheLine(): void
    {
        $paper = new Paper(120, 60, 0);
        $links = new PdfLinks();
        $target = new LayoutTarget('id:t');
        $links->destination($target, $paper, 1);
        $line = new TextLine('ABC', 0, 14, 16, baselineOffsetPx: 14, belowBaselinePx: 6, linkChanges: [new InternalLink($target->key)]);
        $objects = [1 => '<< /Type /Page >>', 2 => ''];
        $parents = $fragments = $tree = [];
        foreach ([new Clip(4, 2, 20, 18), new Clip(30, 2, 50, 18)] as $clip) {
            $links->tags($line->at(0, 14, clip: $clip), $paper, 1, 2, $objects, $parents, $fragments);
        }
        $links->write($objects, $tree);
        $pdf = implode("\n", $objects);
        self::assertSame(1, substr_count($pdf, '/Subtype /Link'));
        self::assertStringContainsString('/Rect [3.000000 31.500000 15.000000 43.500000]', $pdf);
        self::assertSame('2 0 R', $parents[1]);
    }

    #[TestWith(['#missing'])]
    #[TestWith(['#hidden'])]
    #[TestWith(['#none'])]
    #[TestWith(['#'])]
    #[TestWith([''])]
    #[TestWith(['#%ZZ'])]
    #[TestWith(['/guide#t'])]
    #[TestWith(['https://example.org/#t'])]
    #[TestWith(['mailto:sales@example.org'])]
    public function testOnlyVisibleLocalDestinationsAreActive(string $href): void
    {
        $html = '<a href="'.$href.'">Text</a><p hidden id=hidden>A</p>'
            .'<div style="display:none"><p id=none>B</p></div><p id=t>X</p><a href="#t" hidden>Y</a>';
        $pdf = Pdf::html($html, internalLinks: true)->output();
        self::assertSame(Pdf::html($html)->output(), $pdf);
        self::assertStringNotContainsString('/Annots', $pdf);
        self::assertStringNotContainsString('/URI', $pdf);
    }

    #[TestWith(['#%74', '<a name="%74">A</a><p id=t>B</p><p id="%74">C</p>', '15.000000'])]
    #[TestWith(['#%74', '<p id=t>B</p>', '30.000000'])]
    #[TestWith([' #t ', '<a name=t>A</a><p id=t>B</p><p id=t>C</p>', '30.000000'])]
    #[TestWith(['#t', '<a name=t></a>', '45.000000'])]
    public function testLinkDestinationsFollowFragmentLookupRules(string $href, string $targets, string $y): void
    {
        $pdf = self::render('<a href="'.$href.'">X</a>'.$targets);
        self::assertStringContainsString("/XYZ 0.000000 {$y} null]", $pdf);
    }

    public function testAdjacentLinksKeepSeparateTagsAndLanguageSpans(): void
    {
        $pdf = self::render('<span lang="fr">A<a href="#t">B</a><a href="#t" lang="es">C</a>D</span><p id=t>X</p>',
            'a{color:inherit}');
        self::assertSame(2, substr_count($pdf, '/S /Link '));
        self::assertSame(2, substr_count($pdf, '/Subtype /Link '));
        self::assertSame(substr_count($pdf, ' BDC') + substr_count($pdf, ' BMC'), substr_count($pdf, 'EMC'));
        self::assertStringContainsString("/Link << /MCID 1 >> BDC\n/Span << /Lang (fr) >> BDC\n<42> Tj\nEMC\nEMC\n"
            ."/Link << /MCID 2 >> BDC\n/Span << /Lang (es) >> BDC\n<43> Tj\nEMC\nEMC\n"
            ."/Span << /MCID 3 >> BDC\n/Span << /Lang (fr) >> BDC\n<44> Tj", $pdf);
    }

    public function testGeneratedPageNumbersStayInsideTheLink(): void
    {
        $pdf = self::render('<nav><a href="#t">A</a></nav><p id=t>X</p>',
            'a::after{content:leader(dotted) target-counter(attr(href),page)}p{break-before:page}');
        self::assertStringContainsString('/Rect [0.000000 30.000000 90.000000 45.000000]', $pdf);
        self::assertStringContainsString('/Contents <'.bin2hex('A..........2').'>', $pdf);
    }

    #[TestWith(['rotate-left', '90.000000 45.000000'])]
    #[TestWith(['rotate-right', '0.000000 30.000000'])]
    public function testRotatedDestinationsUseUnrotatedCoordinates(string $orientation, string $coordinates): void
    {
        $pdf = self::render('<a href="#t">A</a><p id=t>X</p>', 'p{page:N}@page N{page-orientation:'.$orientation.'}');
        $pages = self::pageIds($pdf);
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ {$coordinates} null]", $pdf);
    }

    public function testThePdfArrayLimitAppliesToLinks(): void
    {
        $paper = new Paper();
        $links = new PdfLinks();
        $line = new TextLine('A', 0, 14, 16, baselineOffsetPx: 14, belowBaselinePx: 6,
            linkChanges: [new InternalLink('id:t')]);
        $objects = [1 => '<< /Type /Page >>', 2 => ''];
        $parents = array_fill(0, PdfWriter::MAX_ARRAY_ITEMS - 1, '2 0 R');
        $fragments = [];
        $links->tags($line, $paper, 1, 2, $objects, $parents, $fragments);
        self::assertCount(PdfWriter::MAX_ARRAY_ITEMS, $parents);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A PDF array of link annotations or tagged text fragments cannot exceed 8,191 entries.');
        $links->tags($line, $paper, 1, 2, $objects, $parents, $fragments);
    }

    public function testInlineTargetsUseTheLineTheyWrapOnto(): void
    {
        $pdf = self::render('<a href="#t">X</a><br>ABC <span id=t>DEF</span>', '@page{size:48px 20px}');
        $pages = self::pageIds($pdf);
        self::assertCount(3, $pages);
        self::assertStringContainsString("/Dest [{$pages[2]} 0 R /XYZ 0.000000 15.000000 null]", $pdf);
    }

    public function testLinksPreserveTheSourceTextAndRespectSoftHyphens(): void
    {
        $pdf = self::render('<a href="#t">aß&shy;def</a><p id=t>X</p>',
            '@page{size:48px 20px}a{text-transform:uppercase}');
        self::assertSame(2, substr_count($pdf, '/Subtype /Link '));
        self::assertStringContainsString('/Rect [0.000000 0.000000 28.800000 15.000000]', $pdf);
        self::assertStringContainsString('<61df646566>', $pdf);
        self::assertStringContainsString('/ActualText', $pdf);
    }
}
