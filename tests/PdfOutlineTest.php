<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PdfOutlineTest extends TestCase
{
    public function testBookmarksLinkParentsSiblingsAndStructureElementsAcrossSkippedLevels(): void
    {
        $html = '<h1>A</h1><h3>B</h3><h5>C</h5><h4>D</h4><h2>E</h2><h1>F</h1><h6>G</h6>';
        [$objects, $root, $items] = self::outline(Pdf::html($html));
        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_values($items));
        [$a, $b, $c, $d, $e, $f, $g] = array_keys($items);
        self::assertStringContainsString("/Type /Outlines /First {$a} 0 R /Last {$f} 0 R /Count 7 ", $objects[$root]);
        self::assertStringContainsString("/First {$b} 0 R /Last {$e} 0 R /Count 4 ", $objects[$a]);
        self::assertStringContainsString("/First {$c} 0 R /Last {$d} 0 R /Count 2 ", $objects[$b]);
        self::assertStringContainsString("/First {$g} 0 R /Last {$g} 0 R /Count 1 ", $objects[$f]);
        foreach ([$c, $d, $e, $g] as $leaf) {
            self::assertStringNotContainsString('/Count ', $objects[$leaf]);
            self::assertStringNotContainsString('/First ', $objects[$leaf]);
            self::assertStringNotContainsString('/Last ', $objects[$leaf]);
        }

        $links = [
            [$a, $root, null, $f, 'H1'],
            [$b, $a, null, $e, 'H3'],
            [$c, $b, null, $d, 'H5'],
            [$d, $b, $c, null, 'H4'],
            [$e, $a, $b, null, 'H2'],
            [$f, $root, $a, null, 'H1'],
            [$g, $f, null, null, 'H6'],
        ];
        foreach ($links as $mcid => [$id, $parent, $previous, $next, $role]) {
            $item = $objects[$id];
            self::assertStringContainsString("/Parent {$parent} 0 R", $item);
            self::assertSame($previous, self::reference($item, 'Prev'));
            self::assertSame($next, self::reference($item, 'Next'));
            $element = $objects[self::reference($item, 'SE')];
            self::assertStringContainsString("/S /{$role} ", $element);
            self::assertStringContainsString("/MCID {$mcid} ", $element);
        }
    }

    public function testOneDestinationPerHeadingAtTheTopOfItsFirstLine(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/headings-print.html');
        self::assertIsString($html);
        [$objects, , $items] = self::outline(Pdf::html($html));
        self::assertSame(['Stock', 'Books and office supplies'], array_values($items));
        [$stock, $books] = array_keys($items);
        self::assertSame(1, preg_match('~/Kids \[(\d+) 0 R \d+ 0 R\]~', $objects[2], $pages));
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 16.50 45.00 null]", $objects[$stock]);
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 16.50 26.25 null]", $objects[$books]);
        self::assertSame(2, substr_count($objects[self::reference($objects[$books], 'SE')], '/Type /MCR '));
    }

    public function testBookmarksScrollToTheFirstVisibleLineOnAWidePage(): void
    {
        $html = '<style>@page {size:4000px 900px; margin:20px} h1 {text-align:right}</style><h1>End<br>Second line</h1>';
        $pdf = Pdf::html($html);
        [$objects, , $items] = self::outline($pdf);
        self::assertStringContainsString('2963.40 649.50 Tm', $pdf->output());
        self::assertStringContainsString('/XYZ 2963.40 660.00 null]', $objects[array_key_first($items)]);
    }

    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    public function testBookmarksSkipExtraSpaceAboveTextInTallLines(Font $font): void
    {
        $html = '<style>@page {size:900px 4000px; margin:20px} html {line-height:3600px}</style><h1>End</h1>';
        $pdf = Pdf::html($html, font: $font);
        [$objects, , $items] = self::outline($pdf);
        self::assertStringContainsString('15.00 1632.00 Tm', $pdf->output());
        self::assertStringContainsString('/XYZ 15.00 1642.50 null]', $objects[array_key_first($items)]);
    }

    public function testTightLinesKeepTheBookmarkWithinThePage(): void
    {
        $html = '<style>html {line-height:1px}</style><h1>Start</h1>';
        [$objects, , $items] = self::outline(Pdf::html($html, new Paper(120, 80, 0)));
        self::assertStringContainsString('/XYZ 0 60.00 null]', $objects[array_key_first($items)]);
    }

    public function testRepeatedTitlesHaveDistinctDestinationsOnDifferentNamedSheets(): void
    {
        $html = '<style>html {line-height:32px} @page {size:200px 120px; margin:10px}'
            .'@page Next {size:200px 180px; padding:6px; border:2px solid}'
            .'h2 {page:Next; padding-top:12px}</style><h2 hidden>Draft</h2><h1>Stock</h1><h2>Stock</h2>';
        [$objects, , $items] = self::outline(Pdf::html($html));
        self::assertSame(['Stock', 'Stock'], array_values($items));
        [$first, $second] = array_keys($items);
        self::assertSame(1, preg_match('~/Kids \[(\d+) 0 R (\d+) 0 R\]~', $objects[2], $pages));
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 7.50 78.00 null]", $objects[$first]);
        self::assertStringContainsString("/Dest [{$pages[2]} 0 R /XYZ 13.50 108.00 null]", $objects[$second]);
        self::assertNotSame(self::reference($objects[$first], 'SE'), self::reference($objects[$second], 'SE'));
    }

    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    public function testWrappingAndTransformationsPreserveTheSourceWords(Font $font): void
    {
        $html = '<title>Details</title><h4 style="text-transform:uppercase;white-space:pre-line">'
            .'<br>Book<span>shop</span>  <span hidden>Draft</span>reCeipt<br><br>Order'."\n".'17 &amp; (A)\B<br></h4>'
            .'<h3>0</h3>';
        $pdf = Pdf::html($html, new Paper(38, 20, 0), $font);
        self::assertGreaterThan(3, count($pdf->papers));
        [$objects, $root, $items] = self::outline($pdf);
        self::assertSame(['Bookshop reCeipt Order 17 & (A)\B', '0'], array_values($items));
        self::assertSame(1, preg_match('~/Kids \[\d+ 0 R (\d+) 0 R ~', $objects[2], $pages));
        foreach ($items as $id => $label) {
            self::assertSame($root, self::reference($objects[$id], 'Parent'));
        }
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 0 15.00 null]", $objects[array_key_first($items)]);
    }

    #[TestWith(['<p>Text</p>'])]
    #[TestWith(['<h1 hidden>Secret</h1><h2 style="display:none">Draft</h2>'])]
    #[TestWith(['<h3> </h3><h4><br></h4><h5><span hidden>Draft</span></h5>'])]
    #[TestWith(['<title>Stock</title><header>Stock</header><p>Orders</p>'])]
    public function testDocumentsWithoutVisibleHeadingTextHaveNoOutline(string $html): void
    {
        self::assertStringNotContainsString('/Outlines', Pdf::html($html)->output());
    }

    #[TestWith(['<br>', false])]
    #[TestWith(['A', true])]
    #[TestWith([' A', true])]
    #[TestWith(['<br>A', true])]
    public function testOnlyOverlongLabelsAreShortenedAndAllTextStillPrints(string $suffix, bool $shortened): void
    {
        $title = str_repeat('a', 65535);
        $pdf = Pdf::html('<style>html {font-size:1px}</style><h1>'.$title.$suffix.'</h1>', new Paper(19200, 100, 0));
        [, , $items] = self::outline($pdf);
        self::assertSame([$shortened ? str_repeat('a', 65532).'...' : $title], array_values($items));
        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf->output(), $lines);
        self::assertSame($title.($shortened ? 'A' : ''), str_replace(' ', '', hex2bin(implode('', $lines[1]))));
    }

    private static function outline(Pdf $pdf): array
    {
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf->output(), $matches);
        $objects = array_combine($matches[1], $matches[2]);
        $root = self::reference($objects[1], 'Outlines');
        self::assertNotNull($root);
        $items = [];
        foreach ($objects as $id => $object) {
            if (preg_match('~/Title <([a-f0-9]+)> /Parent ~', $object, $label)) {
                $items[$id] = hex2bin($label[1]);
            }
        }

        return [$objects, $root, $items];
    }

    private static function reference(string $object, string $key): ?int
    {
        return preg_match('~/'.$key.' (\d+) 0 R~', $object, $match) ? intval($match[1]) : null;
    }
}
