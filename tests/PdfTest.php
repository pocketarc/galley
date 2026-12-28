<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\PageLimitExceeded;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PdfTest extends TestCase
{
    public function testDefaultPaperIsUsLetterAndOutputIsDeterministic(): void
    {
        $pdf = Pdf::html('<p>Galley</p>')->output();

        self::assertStringStartsWith("%PDF-1.4\n", $pdf);
        self::assertStringContainsString('/MediaBox [0 0 612.00 792.00]', $pdf);
        self::assertSame($pdf, Pdf::html('<p>Galley</p>')->output());
    }

    public function testTextIsHexEncodedAndPositionedInPointsFromTheBottomLeft(): void
    {
        $text = 'A (B) \\ C';
        $pdf = Pdf::html($text, new Paper(widthPx: 192, heightPx: 96, marginPx: 12))->output();

        self::assertStringContainsString('/MediaBox [0 0 144.00 72.00]', $pdf);
        self::assertStringContainsString('/F1 12.00 Tf 1 0 0 1 9.00 52.50 Tm <'.bin2hex($text).'> Tj', $pdf);
    }

    public function testProportionalTextUsesTheSelectedPdfFontAndWrapsByGlyphWidth(): void
    {
        $html = '<p>iiiiii WWW<br>ii ii</p>';
        $paper = new Paper(31, 40, 0);
        $pdf = Pdf::html($html, $paper, Font::TimesRoman)->output();
        self::assertStringContainsString('/BaseFont /Times-Roman /Encoding /WinAnsiEncoding', $pdf);
        self::assertStringContainsString('/Type /Pages /Count 2 ', $pdf);
        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf, $lines);
        self::assertSame(['iiiiii ', 'WW', 'W ', 'ii ii'], array_map('hex2bin', $lines[1]));
        self::assertSame(1, substr_count($pdf, '/S /P '));
        self::assertStringContainsString('/BaseFont /Courier ', Pdf::html($html, $paper)->output());
        self::assertSame(Pdf::html($html, $paper, Font::Courier)->output(), Pdf::html($html, $paper)->output());
    }

    public function testLongLinesUseSeparatePdfStringsWithoutResettingTheTextPosition(): void
    {
        $style = '<style>:root { font-size: 1px } @page { size: 19200px 100px; margin: 0 }</style>';
        foreach ([65535 => [65535], 65536 => [65535, 1], 66000 => [65535, 465]] as $length => $sizes) {
            $text = str_repeat('i', 65534).'A'.str_repeat('l', $length - 65535);
            $pdf = Pdf::html($style.$text, font: Font::TimesRoman)->output();
            self::assertSame(1, substr_count($pdf, ' Tm '));
            self::assertSame(1, substr_count($pdf, '/S /P '));
            preg_match_all('~<([a-f0-9]*)> Tj~', $pdf, $matches);
            $strings = array_map('hex2bin', $matches[1]);
            self::assertSame($sizes, array_map('strlen', $strings));
            self::assertSame($text, implode('', $strings));
            self::assertStringContainsString(implode("\n", $matches[0]), $pdf);
        }
    }

    public function testSpaceAfterALongLineCountsTowardsThePdfStringLimit(): void
    {
        $style = '<style>:root { font-size: 1px } @page { size: 19200px 100px; margin: 0 }</style>';
        $text = str_repeat('i', 65535);
        $pdf = Pdf::html($style.$text.'<br>Next', font: Font::TimesRoman)->output();
        preg_match_all('~<([a-f0-9]*)> Tj~', $pdf, $matches);
        self::assertSame([65535, 1, 4], array_map('strlen', array_map('hex2bin', $matches[1])));
        self::assertSame($text.' Next', hex2bin(implode('', $matches[1])));
        self::assertSame(2, substr_count($pdf, ' Tm '));
    }

    public function testTimesRomanFitsExactWidthsAndUsesWinAnsiPunctuation(): void
    {
        $html = '<p style="width: 16px">00 000</p><div style="width: 10px">ii</div>'
            .'<p style="width: 9px">&apos;&apos;&apos;</p>';
        $pdf = Pdf::html($html, font: Font::TimesRoman)->output();
        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf, $lines);
        self::assertSame(['00 ', '00', '0', 'ii', "'''"], array_map('hex2bin', $lines[1]));
    }

    public function testAnOversizedGlyphCannotOverflowANarrowBlock(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="width: 15px">iiW</p>', font: Font::TimesRoman);
    }

    public function testCrossReferenceOffsetsPointToTheObjectsInAMultipageDocument(): void
    {
        $pdf = Pdf::html('<title>0</title>First<div style="break-before:page">Second</div>')->output();

        self::assertStringContainsString('/Title <30>', $pdf);
        self::assertStringContainsString('/Type /Pages /Count 2 ', $pdf);
        self::assertSame(2, substr_count($pdf, '/Type /Page '));
        $offset = strpos($pdf, "xref\n");
        self::assertNotFalse($offset);
        self::assertStringEndsWith("startxref\n{$offset}\n%%EOF\n", $pdf);
        preg_match_all('/^\d+ 0 obj$/m', $pdf, $objects, PREG_OFFSET_CAPTURE);
        $size = count($objects[0]) + 1;
        $table = "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($objects[0] as $index => [$header, $position]) {
            self::assertSame(($index + 1).' 0 obj', $header);
            $table .= sprintf("%010d 00000 n \n", $position);
        }
        self::assertStringContainsString($table.'trailer', $pdf);
    }

    public function testValidationDistinguishesMarkupFromTextAndAttributeValues(): void
    {
        $html = '<!DOCTYPE html><title><tr> is text here</title><!-- <td hidden> -->'
            .'<P title="one > two <tr>" id=sample class="intro">2 < 3 &amp; &lt;td&gt;<br/>OK</P>';
        $pdf = Pdf::html($html)->output();

        self::assertStringContainsString('<'.bin2hex('2 < 3 & <td> ').'> Tj', $pdf);
        self::assertStringContainsString('<'.bin2hex('OK').'> Tj', $pdf);
    }

    public function testTheDocumentLanguageIsOptionalAndComesFromTheHtmlElement(): void
    {
        $pdf = Pdf::html('<HTML LANG="en&#45;GB"><body><p>Hello</p></body></HTML>')->output();

        self::assertMatchesRegularExpression('~/Type /Catalog [^\n]*?/Lang \(en-GB\)~', $pdf);
        self::assertStringNotContainsString('/Lang', Pdf::html('<html lang=""><p>Hello</p>')->output());
        self::assertStringNotContainsString('/Lang', Pdf::html('Hello')->output());
        foreach (['i-klingon', 'X-example', 'es-419'] as $tag) {
            self::assertStringContainsString('/Lang ('.$tag.')', Pdf::html('<html lang="'.$tag.'">Text</html>')->output());
        }
    }

    public function testTheDocumentTitleGoesInTheInfoDictionaryAndNotOnThePage(): void
    {
        $html = "<html lang=en><title>  Sales &amp;\n  costs (Q1) \\ &lt;Q2&gt; </title>"
            .'<title>Other title</title><p>Revenue report</p></html>';
        $pdf = Pdf::html($html)->output();
        $title = bin2hex('Sales & costs (Q1) \\ <Q2>');

        self::assertMatchesRegularExpression('~/Type /Catalog [^\n]*/ViewerPreferences << /DisplayDocTitle true >>~', $pdf);
        self::assertStringContainsString('/Lang (en)', $pdf);
        self::assertSame(1, preg_match('~trailer\n<< [^\n]*/Info (\d+) 0 R~', $pdf, $info));
        self::assertStringContainsString("\n{$info[1]} 0 obj\n<< /Title <{$title}> >>\nendobj", $pdf);
        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf, $lines);
        self::assertSame([bin2hex('Revenue report')], $lines[1]);
    }

    public function testUnicodeTitlesUseUtf16BigEndianWithAByteOrderMark(): void
    {
        $pdf = Pdf::html('<title>Caf&eacute; &#x1f331;</title><p>Report</p>')->output();

        self::assertStringContainsString('/Title <feff00430061006600e90020d83cdf31>', $pdf);
    }

    public function testAsciiTitleLimitCountsBytesBeforeHexEncoding(): void
    {
        $title = str_repeat('a', 65535);
        $pdf = Pdf::html('<title>'.$title.'</title>Text')->output();
        self::assertStringContainsString('/Title <'.bin2hex($title).'>', $pdf);

        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<title>'.$title.'b</title>Text');
    }

    public function testUnicodeTitleLimitIncludesTheByteOrderMarkAndSurrogatePairs(): void
    {
        $title = str_repeat('a', 32764).'🌱';
        $pdf = Pdf::html('<title>'.$title.'</title>Text')->output();
        self::assertStringContainsString('/Title <feff'.str_repeat('0061', 32764).'d83cdf31>', $pdf);

        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<title>'.$title.'b</title>Text');
    }

    public function testLanguageTagsFitInOnePdfString(): void
    {
        $language = 'eng'.str_repeat('-a', 32766);
        $pdf = Pdf::html('<html lang="'.$language.'">Text</html>')->output();
        self::assertStringContainsString('/Lang ('.$language.')', $pdf);

        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<html lang="'.$language.'a">Text</html>');
    }

    public function testBlankAndMissingTitlesOmitTitleMetadataAndViewerPreferences(): void
    {
        $pdf = Pdf::html('<p>Report</p>')->output();

        self::assertStringNotContainsString('/Info ', $pdf);
        self::assertStringNotContainsString('/Title ', $pdf);
        self::assertStringNotContainsString('/ViewerPreferences', $pdf);
        self::assertSame($pdf, Pdf::html("<title> \t\n\f\r </title><p>Report</p>")->output());
    }

    public function testOneParagraphCanHaveMarkedContentOnTwoPages(): void
    {
        $paper = new Paper(widthPx: 48, heightPx: 40, marginPx: 0);
        $pdf = Pdf::html('<p>One</p><p>Two Three<br>Four</p><p>Five</p>', $paper)->output();

        self::assertStringContainsString('/MarkInfo << /Marked true >>', $pdf);
        self::assertSame(3, substr_count($pdf, '/S /P '));
        self::assertSame(4, substr_count($pdf, ' BDC'));
        self::assertSame(4, substr_count($pdf, 'EMC'));
        preg_match_all('~^(\d+) 0 obj\n(.+?)\nendobj~ms', $pdf, $matches);
        $objects = array_combine($matches[1], $matches[2]);
        self::assertSame(1, preg_match('~/StructTreeRoot (\d+) 0 R~', $objects[1], $root));
        self::assertSame(1, preg_match('~/Type /StructTreeRoot /K (\d+) 0 R /ParentTree (\d+) 0 R~', $objects[$root[1]], $tree));
        self::assertSame(1, preg_match('~/S /Document /P '.$root[1].' 0 R /K \[(\d+) 0 R (\d+) 0 R (\d+) 0 R\]~', $objects[$tree[1]], $elements));
        [, $first, $second, $third] = $elements;
        self::assertStringContainsString("/Nums [0 [{$first} 0 R {$second} 0 R] 1 [{$second} 0 R] 2 [{$third} 0 R]]", $objects[$tree[2]]);

        foreach ([$first, $second, $third] as $id) {
            self::assertStringContainsString("/S /P /P {$tree[1]} 0 R", $objects[$id]);
        }
        self::assertSame(2, preg_match_all('~/Type /MCR /Pg (\d+) 0 R /MCID (\d+)~', $objects[$second], $parts));
        self::assertSame(['1', '0'], $parts[2]);
        foreach ($parts[1] as $index => $pageId) {
            self::assertStringContainsString("/StructParents {$index} ", $objects[$pageId]);
            self::assertSame(1, preg_match('~/Contents (\d+) 0 R~', $objects[$pageId], $stream));
            $marker = '/P << /MCID '.$parts[2][$index].' >> BDC';
            self::assertStringContainsString($marker, $objects[$stream[1]]);
            $fragment = explode('EMC', explode($marker, $objects[$stream[1]])[1])[0];
            preg_match_all('~<([a-f0-9]+)> Tj~', $fragment, $lines);
            self::assertSame($index === 0 ? ['Two '] : ['Three ', 'Four'], array_map('hex2bin', $lines[1]));
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLargeDocumentsGroupParagraphsAndKeepPageReferencesInOrder(): void
    {
        $html = '<style>:root { font-size: 1px }</style>'.str_repeat('<p>X</p>', 8190).'<p>A<br>B</p><p>C</p>';
        $pdf = Pdf::html($html, new Paper(100, 16382, 0))->output();
        self::assertSame(8192, substr_count($pdf, '/S /P '));
        self::assertSame(8193, substr_count($pdf, '/Type /MCR '));
        self::assertSame(1, preg_match('~/Nums \[0 \[([^\]]+)\] 1 \[(\d+) 0 R (\d+) 0 R\]\]~', $pdf, $page));
        [, $firstPage, $continued, $last] = $page;
        self::assertSame(8191, substr_count($firstPage, ' 0 R'));
        self::assertStringEndsWith(" {$continued} 0 R", $firstPage);
        self::assertSame(1, preg_match('~/S /Document /P 4 0 R /K \[(\d+) 0 R (\d+) 0 R\]~', $pdf, $groups));
        [, $firstGroup, $secondGroup] = $groups;
        $division = " 0 obj\n<< /Type /StructElem /S /Div /P 5 0 R /K ";
        self::assertStringContainsString("\n{$firstGroup}{$division}[{$firstPage}]", $pdf);
        self::assertStringContainsString("\n{$secondGroup}{$division}[{$last} 0 R]", $pdf);
        self::assertStringContainsString("\n{$continued} 0 obj\n<< /Type /StructElem /S /P /P {$firstGroup} 0 R ", $pdf);
        self::assertStringContainsString("\n{$last} 0 obj\n<< /Type /StructElem /S /P /P {$secondGroup} 0 R ", $pdf);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTooManyParagraphTagsOnOnePageAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>:root { font-size: 1px }</style>'.str_repeat('<p>X</p>', 8192), new Paper(100, 19200, 0));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPageParentTreeSplitsAtThePairLimit(): void
    {
        $pdf = Pdf::html(str_repeat('X', 8191), new Paper(10, 20, 0))->output();
        self::assertStringContainsString('/Type /Pages /Count 8191 ', $pdf);
        self::assertSame(8191, substr_count($pdf, '/Type /MCR '));
        self::assertSame(1, preg_match('~6 0 obj\n<< /Kids \[(\d+) 0 R (\d+) 0 R (\d+) 0 R\]~', $pdf, $leaves));
        self::assertSame(1, preg_match('~/S /Document /P 4 0 R /K \[(\d+) 0 R\]~', $pdf, $paragraph));
        foreach ([[0, 4094], [4095, 8189], [8190, 8190]] as $index => [$start, $end]) {
            $id = $leaves[$index + 1];
            $pairs = [];
            for ($page = $start; $page <= $end; ++$page) {
                $pairs[] = "{$page} [{$paragraph[1]} 0 R]";
            }
            $expected = "\n{$id} 0 obj\n<< /Limits [{$start} {$end}] /Nums [".implode(' ', $pairs).'] >>';
            self::assertStringContainsString($expected, $pdf);
        }
    }

    public function testTooManyPagesForOnePageTreeAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html(str_repeat('X', 8192), new Paper(10, 20, 0));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith(['@page Notes:right { height:21px }', 8189, ['AH', 'BC']])]
    #[TestWith(['', 8189, ['AH', 'BC']])]
    #[TestWith(['@page Notes:right { height:21px }', 2, ['A', 'HB', 'C']])]
    #[TestWith(['', 2, ['A', 'HB', 'C']])]
    public function testBreakAfterAvoidYieldsOnlyWhenNotesWouldExceedThePageLimit(
        string $rules,
        int $notePages,
        array $openingPages,
    ): void {
        $html = '<style>@page { size:96px 40px; margin:0 } @page Notes { size:10px 20px }'.$rules.'</style>'
            .'A<p style="break-after:avoid">H</p>B<br>C<div style="page:Notes">'.str_repeat('Z', $notePages).'</div>';
        $pdf = Pdf::html($html)->output();

        $expected = [...$openingPages, ...array_fill(0, $notePages, 'Z')];
        self::assertStringContainsString('/Type /Pages /Count '.count($expected).' ', $pdf);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf, $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('~<([a-f0-9]+)> Tj~', $stream, $lines);
            $pages[] = implode(array_map(static fn (string $hex) => rtrim(hex2bin($hex), ' '), $lines[1]));
        }
        self::assertSame($expected, $pages);
    }

    public function testAPageLimitRetryPreservesForcedBreaks(): void
    {
        $html = '<style>@page { size:96px 40px; margin:0 } @page Notes { size:10px 20px }</style>'
            .'A<p style="break-before:page;break-after:avoid">H</p>B<br>C'
            .'<div style="page:Notes">'.str_repeat('Z', 8189).'</div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A document can have at most 8,191 pages.');
        Pdf::html($html);
    }

    #[TestWith(['ABC'])]
    #[TestWith(['A<div style="width:20px">B</div>C'])]
    public function testCoverTrialsPreserveTheNamedSectionPageLimit(string $opening): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px }</style><div style="min-height:1px">'.$opening
            .'<div style="page:N">'.str_repeat('Z', 8200).'</div></div>';

        $this->expectException(PageLimitExceeded::class);
        Pdf::html($html);
    }

    #[TestWith(['left', 1])]
    #[TestWith(['right', 1])]
    #[TestWith(['left', 40])]
    #[TestWith(['right', 40])]
    public function testCoverTrialsPreserveAnUnsupportedWidthChangeInANamedSection(string $side, int $minimum): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px } @page N:'.$side.' { width:20px }</style>'
            .'<div style="min-height:'.$minimum.'px">ABC<div style="page:N">'.str_repeat('Z', 4096).'</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^The printable width cannot change at an automatic page break '
            .'after the second sheet\. Force a page break or change the page name\.$/D');
        Pdf::html($html);
    }

    #[TestWith(['', 1, 'Z'])]
    #[TestWith(['@page N:left { width:20px }', 0, 'Z<br>Z'])]
    #[TestWith(['@page N:right { width:20px }', 0, 'Z<br>Z'])]
    #[TestWith(['@page N:left { width:20px }', 1, 'Z<br>Z'])]
    #[TestWith(['@page N:right { width:20px }', 1, 'Z<br>Z'])]
    public function testCoverTrialsPreserveABlockFitErrorInANamedSection(string $rules, int $minimum, string $text): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px }'.$rules.'</style><div style="min-height:'.$minimum.'px">ABC'
            .'<div style="page:N;height:40px">'.$text.'</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html);
    }

    public function testAnOversizedFirstBlockPrecedesTheNamedSectionPageLimit(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px }</style><div style="min-height:1px">ABC'
            .'<div style="page:N"><div style="height:40px">Z</div>'.str_repeat('Z', 8200).'</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html);
    }

    public function testAnIndivisibleBlockTallerThanThePageBudgetStillFailsToFit(): void
    {
        $html = '<style>html { font-size:1px } @page { size:8px 4px; margin:0 }'
            .'@page :first { width:4px } @page N { size:4px 4px; margin:1px }</style>'
            .'<div style="min-height:1px">ABCDEFGHIJKLM'
            .'<div style="page:N;height:17000px">Z</div></div>';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html);
    }

    public function testADiscardedSideOverThePageLimitCannotHideALaterBlockFitError(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px } @page N:right { size:960px 1640px }'
            .'@page M { size:20px 20px }</style><div style="min-height:1px">ABC'
            .'<div style="page:N">'.str_repeat('Z', 8200).'</div>';

        self::assertCount(3, Pdf::html($html.'</div>')->papers);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The block, including its borders, does not fit in the printable area.');
        Pdf::html($html.'<div style="page:M;height:40px">X</div></div>');
    }

    public function testCoverTrialsCanUseTheSideWithinThePageLimit(): void
    {
        $html = '<style>@page { size:20px 40px; margin:0 } @page :first { width:10px }'
            .'@page N { size:10px 20px } @page N:left { size:960px 1640px }</style>'
            .'<div style="min-height:1px">ABCDEF<div style="page:N">'.str_repeat('Z', 8200).'</div></div>';

        self::assertSame([10, 20, 20, 960], array_column(Pdf::html($html)->papers, 'widthPx'));
    }

    public function testRejectingANamedSectionOverThePageLimitUsesBoundedMemory(): void
    {
        $html = '<style>@page { size:10px 20px; margin:0 } @page B:right { height:21px }</style>'
            .'A<div style="page:B">'.str_repeat('Z', 25000).'</div>';
        $this->assertPageLimitWithBoundedMemory($html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([''])]
    #[TestWith(['@page :first { width:20px }'])]
    public function testRejectingTheFirstSectionOverThePageLimitUsesBoundedMemory(string $cover): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 } @page :left { height:60px }'.$cover.'</style>'
            .str_repeat('Z', 1_000_000).'<div style="height:80px">X</div>';
        $this->assertPageLimitWithBoundedMemory($html);
    }

    public function testUnusedPixelsOnDifferentSheetsCannotFitAnotherLine(): void
    {
        $html = '<style>@page { size:10px 1000px; margin:0 } @page :left { height:1001px }</style>'
            .str_repeat('Z', 8191 * 50 + 1).'<div style="height:1002px">X</div>';
        $this->assertPageLimitWithBoundedMemory($html);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnEarlierCoverFitErrorCannotHideThePageLimit(): void
    {
        $html = '<style>@page { size:10px 20px; margin:0 } @page :left { height:40px }'
            .'@page :first { size:20px 40px }</style>A<p style="break-after:avoid">H</p>'
            .'<div style="height:40px">X</div>'.str_repeat('Z', 12_283);

        self::assertCount(8191, Pdf::html($html)->papers);
        $this->assertPageLimitWithBoundedMemory($html.'Z');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([10, 4])]
    #[TestWith([20, 8])]
    public function testTheCoverAndAlternatingHeightsCanFillExactly8191Sheets(int $width, int $coverCharacters): void
    {
        $html = '<style>@page { size:10px 40px; margin:0 } @page :left { height:60px }'
            .'@page :first { size:'.$width.'px 80px }</style>'.str_repeat('Z', $coverCharacters + 4095 * 5);

        self::assertCount(8191, Pdf::html($html)->papers);
        $this->assertPageLimitWithBoundedMemory($html.'Z');
    }

    private function assertPageLimitWithBoundedMemory(string $html): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            Pdf::html($html);
            self::fail();
        } catch (InvalidArgumentException $error) {
            $allocated = memory_get_peak_usage() - $before;
            self::assertSame('A document can have at most 8,191 pages.', $error->getMessage());
            self::assertLessThan(32 * 1024 * 1024, $allocated);
        }
    }

    public function testANamedSectionOverThePageLimitOnTheRightCanFitOnTheLeft(): void
    {
        $text = str_repeat('Z', 8192);
        $html = '<style>@page { size:10px 40px; margin:0 } @page B:right { height:20px }'
            .'@page B:left { size:960px 1640px }</style>ABCD<div style="page:B">'.$text.'</div>';
        $pdf = Pdf::html($html);

        self::assertSame([10, 10, 10, 960], array_column($pdf->papers, 'widthPx'));
        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf->output(), $lines);
        self::assertSame('ABCD'.$text, hex2bin(implode('', $lines[1])));
    }

    public function testExtractedTextKeepsWordBoundariesButNotBreaksInsideWords(): void
    {
        $paper = new Paper(widthPx: 48, heightPx: 40, marginPx: 0);
        $pdf = Pdf::html('<p>Oak <span>sapling</span><br>Elm</p>', $paper)->output();

        preg_match_all('~<([a-f0-9]+)> Tj~', $pdf, $lines);
        self::assertSame('Oak sapling Elm', hex2bin(implode('', $lines[1])));
        self::assertSame(1, substr_count($pdf, '/S /P '));
    }

    public function testEmptyBlocksDoNotCreatePhantomParagraphs(): void
    {
        $pdf = Pdf::html('<p></p><div> </div>')->output();

        self::assertStringContainsString('/Type /Pages /Count 1 ', $pdf);
        self::assertStringNotContainsString('/S /P ', $pdf);
        self::assertStringNotContainsString('/MCID', $pdf);
    }

    #[DataProvider('unsupportedInputs')]
    public function testUnsupportedInputFailsExplicitly(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);

        Pdf::html($html);
    }

    public static function unsupportedInputs(): iterable
    {
        yield ['<tr><td>Cell one</td><td>Cell two</td></tr>'];
        yield ['<!doctype html><p>One</p><TD style="color:red">Two</TD>'];
        yield ['<p>Text</p></table>'];
        yield ['<p>Text</p><head style="display:none">'];
        yield ["<p>A\0B</p>"];
        yield ['<p align="right">ABC</p>'];
        yield ['<p dir="rtl">ABC 123</p>'];
        yield ['<html DIR=rtl><body>ABC</body></html>'];
        yield ['<div title="a > b" ALIGN=right>ABC</div>'];
        yield ['<br clear=all>'];
        yield ['<p style="" STYLE="color:red">ABC</p>'];
        yield ['<p>Text</p><img src="unfinished'];
        yield ['<p title="unfinished>'];
        yield ['<html lang="en"><html lang="fr">ABC'];
        yield ['<p>ABC</p dir=rtl>'];
        yield ['<title>Title</title dir=rtl><tr>ABC'];
        yield ['<!-- note --!><td>ABC</td> -->'];
        yield ['<html lang="en) /Other (value"><p>Test</p>'];
        yield ['<html lang="en_US"><p>Test</p>'];
        yield ['<html lang="i">Text</html>'];
        yield ['<html lang="x">Text</html>'];
        yield ['<html lang="a-test">Text</html>'];
        yield ['<html lang="en--GB">Text</html>'];
        yield ['<html lang="en-subtag123">Text</html>'];
        yield ['<span lang="fr--CA">Bonjour</span>'];
        yield ['<p>caf&#x113;</p>'];
        yield ['<p hidden HIDDEN>Text</p>'];
        yield ['<p style="color: transparent">Text</p>'];
        yield ['<span style="break-before: page">Text</span>'];
        yield ['<style>p { display: grid; }</style>'];
        yield ['<script>print()</script>'];
        yield ['<link rel="stylesheet" href="style.css">'];
        yield ['<img src="image.png">'];
    }
}
