<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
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

    #[TestWith(['<span>Big</span> title'])]
    #[TestWith(['A <span>big</span> title'])]
    public function testBookmarksShowTheLargestWordOnTheFirstLine(string $title): void
    {
        $html = '<style>@page {size:200px 120px; margin:10px} span {font-size:40px}</style>'
            .'<h1>'.$title.'<br><span style="font-size:48px">Next</span></h1>';
        $pdf = Pdf::html($html);
        [$objects, , $items] = self::outline($pdf);
        self::assertStringContainsString('7.50 56.25 Tm', $pdf->output());
        self::assertStringContainsString('/XYZ 7.50 82.50 null]', $objects[array_key_first($items)]);
    }

    #[TestWith(['<sup>A</sup>B'])]
    #[TestWith(['<span style="font-size:32px">A</span>B<span style="vertical-align:20px">C</span>'])]
    #[TestWith(['<span style="font-size:32px;vertical-align:-20px">A</span>B'])]
    public function testBookmarksUseTheHighestTextAtItsOwnFontSize(string $title): void
    {
        $html = '<style>@page {size:200px 120px; margin:10px}</style><h1>'.$title.'</h1>';
        [$objects, , $items] = self::outline(Pdf::html($html));
        self::assertStringContainsString('/XYZ 7.50 82.50 null]', $objects[array_key_first($items)]);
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

    public function testPreservedSpacesOnTheirOwnLineStillSeparateWordsInTheLabel(): void
    {
        $html = '<h1 style="white-space:break-spaces;font-size:20px;width:2ch">AB  CD</h1>';
        [, , $items] = self::outline(Pdf::html($html));
        self::assertSame(['AB  CD'], array_values($items));
    }

    public function testBookmarkSkipsPreservedWhitespaceOnAnEarlierSheet(): void
    {
        $html = '<h1 style="white-space:pre">   &#9;&#10;Title</h1>';
        $pdf = Pdf::html($html, new Paper(120, 20, 0));
        [$objects, , $items] = self::outline($pdf);
        self::assertSame(['Title'], array_values($items));
        self::assertSame(1, preg_match('~/Kids \[\d+ 0 R (\d+) 0 R\]~', $objects[2], $pages));
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 0 15.00 null]", $objects[array_key_first($items)]);
    }

    #[TestWith(['<h1 style="white-space:pre">   &#9;</h1>'])]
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

    public function testHeadingWithACustomBookmarkLabelRejectsNestedBlocks(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use only text and inline elements inside a heading.');
        Pdf::html('<h1 style="bookmark-label:\'Test\'">A<div>B</div>C</h1>');
    }

    #[TestWith(['<p style="bookmark-level:1">A<search>B</search>C</p>'])]
    #[TestWith(['<p style="bookmark-level:1"><search>B</search>C</p>'])]
    #[TestWith(['<p style="bookmark-level:1; bookmark-label:&quot;Test&quot;"><search>B</search></p>'])]
    #[TestWith(['<p style="bookmark-level:1"><span>A<SEARCH>B</SEARCH></span></p>'])]
    #[TestWith(['<p style="bookmark-level:1">A<div>B</div>C</p>'])]
    #[TestWith(['<style>@page {size:144px 60px;margin:0} @page:first {size:96px 20px}'
        .'p {bookmark-level:1;bookmark-label:"Test"}</style><p>A<search>B</search>C</p>'])]
    public function testBlockElementsCannotSplitABookmarkedParagraph(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No paragraph is open at </p>.');
        Pdf::html($html);
    }

    public function testParagraphBookmarkSkipsBlankLinesAndExtraLineSpacing(): void
    {
        $html = '<style>@page {size:900px 4000px; margin:20px} html {line-height:3600px}'
            .'p {bookmark-level:1; bookmark-label:"Total"}</style><p><br>42</p>';
        $pdf = Pdf::html($html);
        [$objects, , $items] = self::outline($pdf);
        self::assertSame(['Total'], array_values($items));
        self::assertSame(1, preg_match('~/Kids \[\d+ 0 R (\d+) 0 R\]~', $objects[2], $pages));
        self::assertStringContainsString("/Dest [{$pages[1]} 0 R /XYZ 15.00 1642.50 null]", $objects[array_key_first($items)]);
    }

    public function testSeparateParagraphsKeepTheirOwnDestinationsWithOmittedEndTags(): void
    {
        $html = '<style>p {bookmark-level:1; bookmark-label:"Test"}</style>'
            .'<p>A<search>B</search>C<p>D</p>';
        [$objects, , $items] = self::outline(Pdf::html($html));
        self::assertSame(['Test', 'Test'], array_values($items));
        [$first, $second] = array_keys($items);
        self::assertStringContainsString('/XYZ 36.00 756.00 null]', $objects[$first]);
        self::assertStringContainsString('/XYZ 36.00 711.00 null]', $objects[$second]);
        self::assertStringContainsString('/MCID 0 ', $objects[self::reference($objects[$first], 'SE')]);
        self::assertStringContainsString('/MCID 3 ', $objects[self::reference($objects[$second], 'SE')]);
    }

    public function testSearchClosesTheParagraphBeforeTheFirstPageRewraps(): void
    {
        $css = '<style>@page {size:144px 60px;margin:0} @page:first {size:96px 20px}'
            .'p {bookmark-level:1} p + search {color:navy}</style>';
        $html = '<p>A<search>B</search>C<p>D<SEARCH>E</SEARCH>F';
        $pdf = Pdf::html($css.$html);
        self::assertSame([96, 144, 144], array_column($pdf->papers, 'widthPx'));
        self::assertSame(Pdf::html($css.'<p>A</p><search>B</search>C<p>D</p><SEARCH>E</SEARCH>F')->output(),
            $pdf->output());
        [$objects, , $items] = self::outline($pdf);
        self::assertSame(['A', 'D'], array_values($items));
        self::assertStringContainsString('/XYZ 0 15.00 null]', $objects[array_key_first($items)]);
    }

    public function testEachClosedBranchCountsOnlyTheDescendantsItWouldReveal(): void
    {
        $html = '<style>h1,h3 {bookmark-state:closed} h4 {bookmark-level:2147483647}</style>'
            .'<h1>A</h1><h2>B</h2><h3>C</h3><h4>D</h4><h4>E</h4><h2>F</h2><h1>G</h1>';
        [$objects, $root, $items] = self::outline(Pdf::html($html));
        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_values($items));
        [$a, $b, $c, $d, $e, $f, $g] = array_keys($items);
        self::assertStringContainsString('/Count 2 ', $objects[$root]);
        self::assertStringContainsString('/Count -3 ', $objects[$a]);
        self::assertStringContainsString('/Count 1 ', $objects[$b]);
        self::assertStringContainsString('/Count -2 ', $objects[$c]);
        foreach ([$d, $e, $f, $g] as $leaf) {
            self::assertStringNotContainsString('/Count ', $objects[$leaf]);
        }
    }

    public function testBookmarkLevelsDoNotChangePrintedTextOrStructureRoles(): void
    {
        $html = '<h1>Orders</h1><h2>North</h2><h3>Detail</h3><p class=total>Total 17</p>';
        $css = '<style>h2 {bookmark-level:none} h3 {bookmark-level:+002}'
            .'p.total {bookmark-level:2; bookmark-label:"Total"}</style>';
        $plain = Pdf::html($html);
        $styled = Pdf::html($css.$html);
        [$objects, , $items] = self::outline($styled);
        self::assertSame(['Orders', 'Detail', 'Total'], array_values($items));
        [$orders, $detail, $total] = array_keys($items);
        self::assertSame($orders, self::reference($objects[$detail], 'Parent'));
        self::assertSame($orders, self::reference($objects[$total], 'Parent'));
        self::assertStringContainsString('/S /H3 ', $objects[self::reference($objects[$detail], 'SE')]);
        self::assertStringContainsString('/S /P ', $objects[self::reference($objects[$total], 'SE')]);
        self::assertStringContainsString('/S /H2 ', $styled->output());
        self::assertSame(1, preg_match('~^stream\n(.*?)endstream$~ms', $plain->output(), $before));
        self::assertSame(1, preg_match('~^stream\n(.*?)endstream$~ms', $styled->output(), $after));
        self::assertSame($before, $after);
    }

    public function testCascadeCanRestoreTheSourceLabelAndOverrideInlineStyles(): void
    {
        $html = <<<'HTML'
            <style>
              h1 {bookmark-state:closed; bookmark-label:"First"}
              h1.title {bookmark-state:OPEN; bookmark-label:CONTENT( /**/ TeXt )}
              h2 {bookmark-level:none}
              #note {bookmark-level:4 !important; bookmark-label:"Summary" !important}
              @media screen {#note {bookmark-level:none !important}}
              @media print {p.total {bookmark-level:5; bookmark-label:"Total"; bookmark-label:content()}}
            </style>
            <h1 class=title style="text-transform:uppercase">Books</h1>
            <h2 id=note style="bookmark-level:1; bookmark-label:'Other'">Notes</h2>
            <p class=total>Total 42</p>
            HTML;
        [$objects, , $items] = self::outline(Pdf::html($html));
        self::assertSame(['Books', 'Summary', 'Total 42'], array_values($items));
        [$books, $summary, $total] = array_keys($items);
        self::assertStringContainsString('/Count 2 ', $objects[$books]);
        self::assertSame($books, self::reference($objects[$summary], 'Parent'));
        self::assertSame($summary, self::reference($objects[$total], 'Parent'));
    }

    public function testDeclaringTheLabelOrStateAloneDoesNotCreateABookmark(): void
    {
        $html = '<style>h1 {bookmark-level:NoNe !important} p {bookmark-label:"Total"; bookmark-state:open}</style>'
            .'<h1 style="bookmark-level:1">Orders</h1><p>17</p><h2 hidden>Draft</h2>';
        self::assertStringNotContainsString('/Outlines', Pdf::html($html)->output());
    }

    public function testLabelStringsKeepTheirCaseAndPunctuationAcrossPageBreaks(): void
    {
        $html = <<<'HTML'
            <style>
              @page { @bottom-center {content:"X"} }
              h1[title="Bill"] {bookmark-label:"ID: \41 1; {x} !important /* */"}
              p {bookmark-level:2}
            </style>
            <h1 title=Bill>Order 17 paid in full</h1>
            <p style="bookmark-label: 'A &amp; B\A Total: 17'">Details</p>
            <p style='bookmark-label:"\"Hi\" \\ (P)"'>Notes</p>
            <p style='bookmark-label:""'>End</p>
            HTML;
        $pdf = Pdf::html($html, new Paper(100, 60, 20));
        self::assertGreaterThan(4, count($pdf->papers));
        [, , $items] = self::outline($pdf);
        self::assertSame(['ID: A1; {x} !important /* */', 'A & B Total: 17', '"Hi" \ (P)', ''], array_values($items));
    }

    #[TestWith(['bookmark-level:0'])]
    #[TestWith(['bookmark-level:-1'])]
    #[TestWith(['bookmark-level:+ 1'])]
    #[TestWith(['bookmark-level:1/**/2'])]
    #[TestWith(['bookmark-level:1.5'])]
    #[TestWith(['bookmark-level:1e2'])]
    #[TestWith(['bookmark-level:2147483648'])]
    #[TestWith(['bookmark-level:999999999999999999999999'])]
    #[TestWith(['bookmark-state:close'])]
    #[TestWith(['bookmark-label:none'])]
    #[TestWith(['bookmark-label:content (text)'])]
    #[TestWith(['bookmark-label:content(marker)'])]
    #[TestWith(['bookmark-label:"A" invalid "B"'])]
    #[TestWith(['bookmark-label:"\2026"'])]
    public function testUnsupportedDeclarationsAreRejectedEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">h1 {'.$css.'}</style><h1>Text</h1>');
    }

    #[TestWith(['<style>@page {bookmark-level:1}</style>'])]
    #[TestWith(['<style>@page {@top-left {bookmark-label:"X"}}</style>'])]
    #[TestWith(['<style>html {bookmark-level:1}</style>'])]
    #[TestWith(['<div style="bookmark-state:closed">Text</div>'])]
    #[TestWith(['<h1><span style="bookmark-label:content()">Text</span></h1>'])]
    #[TestWith(['<p style="color:&quot;red&quot;">Text</p>'])]
    public function testUnsupportedTargetsAndOtherQuotedPropertiesStillFail(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }

    private static function outline(Pdf $pdf): array
    {
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf->output(), $matches);
        $objects = array_combine($matches[1], $matches[2]);
        $root = self::reference($objects[1], 'Outlines');
        self::assertNotNull($root);
        $items = [];
        foreach ($objects as $id => $object) {
            if (preg_match('~/Title <([a-f0-9]*)> /Parent ~', $object, $label)) {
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
