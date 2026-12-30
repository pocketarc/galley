<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use PocketArc\Galley\PdfWriter;

final class MetadataTest extends TestCase
{
    public function testStandardNamesAndRepeatedValuesUseOneInformationDictionary(): void
    {
        $html = <<<'HTML'
            <!doctype html>
            <html lang="en"><head>
              <title>Orders</title>
              <meta name="AuThOr" content="  Ada   Reed  ">
              <meta name="generator" content="Dispatch 2.0">
              <meta name="DESCRIPTION" content="  ">
              <meta name="description" content="Books &amp;&#10; paper">
              <meta name="keywords" content="Books, paper, , Books, 0">
              <meta name="description" content="Returns">
              <meta name="KEYWORDS" content="paper, Packing&#9; slip, books, 0,">
              <META NAME=author CONTENT="Sam Park">
              <meta name=generator content="Print 1.0">
            </head><body>Packing slip</body></html>
            HTML;
        $pdf = Pdf::html($html)->output();
        self::assertSame([
            'Title' => 'Orders',
            'Author' => 'Ada Reed, Sam Park',
            'Subject' => 'Books & paper',
            'Keywords' => 'Books, paper, 0, Packing slip, books',
            'Creator' => 'Dispatch 2.0, Print 1.0',
        ], $this->properties($pdf));
        self::assertStringContainsString('/DisplayDocTitle true', $pdf);
        self::assertStringNotContainsString('/Producer', $pdf);
    }

    public function testMissingAndUnrelatedValuesLeaveTheOutputUnchanged(): void
    {
        $html = '<meta name=author><meta name=keywords content=", ,"><meta name=generator content="">'
            .'<meta name=description content="&#9;&#10;&#12;&#13; "><meta name=" author" content="Ada Reed">'
            .'<meta charset=utf-8><meta name=title content=Orders><meta name=reftest-pages content=1>'
            .'<meta name=subject content="Books"><link rel=author href="A">'
            .'<body><meta name=author content="Sam Park"><p>Orders</p></body>';
        self::assertSame(Pdf::html('<p>Orders</p>')->output(), Pdf::html($html)->output());
    }

    public function testZeroIsAValueAndOnlyATitleEnablesTheViewerPreference(): void
    {
        $pdf = Pdf::html('<title> </title><meta name=author content=0><meta name=description content=0>'
            .'<meta name=keywords content=0><meta name=generator content=0>')->output();
        self::assertSame(['Author' => '0', 'Subject' => '0', 'Keywords' => '0', 'Creator' => '0'], $this->properties($pdf));
        self::assertStringNotContainsString('/ViewerPreferences', $pdf);
        self::assertStringNotContainsString('/Title ', $pdf);
    }

    public function testStylesOnMetadataLeaveTheTitleAndAuthorIntact(): void
    {
        $html = '<style>.skip {display:none; text-transform:uppercase} style {display:none} p {color:green}</style>'
            .'<title class=skip>Orders</title><meta class=skip name=author content="Ada Reed"><p>Books</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(['Title' => 'Orders', 'Author' => 'Ada Reed'], $this->properties($pdf));
        self::assertSame(1, substr_count($pdf, ' Tj'));
        self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n", $pdf);
    }

    public function testHiddenDocumentKeepsItsMetadataWithoutPrintingIt(): void
    {
        $pdf = Pdf::html('<html hidden><head hidden><meta hidden name=author content="North (Shop)"></head>'
            .'<body><h1>Orders</h1></body></html>')->output();
        self::assertSame(['Author' => 'North (Shop)'], $this->properties($pdf));
        self::assertStringNotContainsString(' Tj', $pdf);
        self::assertStringNotContainsString('/Outlines', $pdf);
    }

    public function testEachPropertyUsesItsOwnEncoding(): void
    {
        $pdf = Pdf::html('<meta name=author content="Ada"><meta name=author content="Sam">'
            .'<meta name=description content="Caf&eacute; &#x1f331;"><meta name=keywords content="注文">'
            .'<meta name=generator content="Print 1.0">X')->output();
        self::assertSame([
            'Author' => 'Ada, Sam',
            'Subject' => "\xfe\xff\x00C\x00a\x00f\x00\xe9\x00\x20\xd8\x3c\xdf\x31",
            'Keywords' => "\xfe\xff\x6c\xe8\x65\x87",
            'Creator' => 'Print 1.0',
        ], $this->properties($pdf));
    }

    public function testMetadataDoesNotChangePrintedPagesOrBookmarkTitles(): void
    {
        $meta = '<meta name="author" content="Ada Reed"><meta name="description" content="Orders">'
            .'<meta name="keywords" content="Books, paper"><meta name="generator" content="Print 1.0">';
        $body = '<style>@page { @bottom-center {content:counter(page, lower-roman)} }</style>'
            .'<h1>Packing slip</h1><h2 style="break-before:page">Returns</h2>';
        foreach (Font::cases() as $font) {
            $plain = Pdf::html($body, font: $font);
            $tagged = Pdf::html($meta.$body, font: $font);
            self::assertCount(2, $tagged->papers);
            self::assertEquals($plain->papers, $tagged->papers);
            preg_match_all('~^stream\n(.*?)endstream$~ms', $plain->output(), $expected);
            preg_match_all('~^stream\n(.*?)endstream$~ms', $tagged->output(), $actual);
            self::assertCount(2, $expected[1]);
            self::assertSame($expected[1], $actual[1]);
            preg_match_all('~/Title <([a-f0-9]+)> /Parent~', $tagged->output(), $bookmarks);
            self::assertSame(['Packing slip', 'Returns'], array_map('hex2bin', $bookmarks[1]));
            self::assertStringContainsString('/PageLabels << /Nums [0 << /S /r >>] >>', $tagged->output());
        }
    }

    #[TestWith(['author', 'Author'])]
    #[TestWith(['description', 'Subject'])]
    #[TestWith(['keywords', 'Keywords'])]
    #[TestWith(['generator', 'Creator'])]
    public function testEachFieldHasItsOwnByteLimit(string $name, string $field): void
    {
        $value = str_repeat('A', 65535);
        $prefix = '<title>Orders</title><meta name="'.$name.'" content="';
        $properties = $this->properties(Pdf::html($prefix.$value.'">')->output());
        self::assertSame($value, $properties[$field]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($field);
        Pdf::html($prefix.$value.'B">');
    }

    public function testTheLimitIncludesSeparatorsAndTheUnicodeByteOrderMark(): void
    {
        $name = str_repeat('A', 32762);
        $prefix = '<meta name=author content="🌱"><meta name=author content="';
        $properties = $this->properties(Pdf::html($prefix.$name.'">')->output());
        self::assertSame(65534, strlen($properties['Author']));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Author');
        Pdf::html($prefix.$name.'B">');
    }

    public function testDuplicateKeywordsCountOnceTowardTheLimit(): void
    {
        $word = str_repeat('A', 65535);
        $html = '<meta name=keywords content="'.$word.', '.$word.'">';
        self::assertSame(['Keywords' => $word], $this->properties(Pdf::html($html)->output()));
    }

    public function testRepeatedAndEmptyKeywordsUseBoundedMemory(): void
    {
        $html = '<meta name=keywords content="Books,'.str_repeat('ink,,', 150000).'0">'
            .'<meta name=keywords content="ink, Ink, 0, paper">';
        $flow = Flow::read($html, new Paper());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $metadata = $flow->metadata();
        $allocated = memory_get_peak_usage() - $before;

        self::assertSame('Books, ink, 0, Ink, paper', $metadata['keywords']);
        self::assertLessThan(4 * 1024 * 1024, $allocated);
    }

    public function testOversizedListsOfDistinctKeywordsFailWithBoundedMemory(): void
    {
        $list = '';
        for ($i = 0; $i < 100000; ++$i) {
            $list .= 'k'.$i.',';
        }
        $this->assertOversizedFieldUsesBoundedMemory('<meta name=keywords content="'.$list.'">', 'Keywords');
    }

    #[RunInSeparateProcess]
    #[TestWith(['author', 'Author', 160, 32766])]
    #[TestWith(['generator', 'Creator', 160, 32766])]
    #[TestWith(['author', 'Author', 50000, 1])]
    public function testOversizedRepeatedMetadataFailsWithBoundedMemory(
        string $name,
        string $field,
        int $count,
        int $length,
    ): void {
        $tag = '<meta name="'.$name.'" content="'.str_repeat('A', $length).'">';
        $this->assertOversizedFieldUsesBoundedMemory(str_repeat($tag, $count), $field);
    }

    #[TestWith(['<title>', '</title>', 'Title'])]
    #[TestWith(['<meta name=description content="', '">', 'Subject'])]
    public function testOversizedUnicodeMetadataFailsWithBoundedMemory(string $start, string $end, string $field): void
    {
        $value = str_repeat('A', 2 * 1024 * 1024).'書';
        $this->assertOversizedFieldUsesBoundedMemory($start.$value.$end, $field);
    }

    public function testOnlyTheFirstNonemptyDescriptionCountsTowardTheUnicodeLimit(): void
    {
        $value = str_repeat('書', 32766);
        $prefix = '<meta name=description content=" "><meta name=description content="'.$value;
        $html = $prefix.'"><meta name=description content="'.$value.'B">';
        $properties = $this->properties(Pdf::html($html)->output());
        self::assertSame("\xfe\xff".str_repeat("\x66\xf8", 32766), $properties['Subject']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Subject');
        Pdf::html($prefix.'B">');
    }

    private function assertOversizedFieldUsesBoundedMemory(string $html, string $field): void
    {
        $flow = Flow::read($html, new Paper());
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            PdfWriter::write(TextLayout::sheets($flow), $flow);
            self::fail();
        } catch (InvalidArgumentException $error) {
            $allocated = memory_get_peak_usage() - $before;
            self::assertStringContainsString($field, $error->getMessage());
            self::assertLessThan(4 * 1024 * 1024, $allocated);
        }
    }

    #[TestWith(['author', 'Author'])]
    #[TestWith(['generator', 'Creator'])]
    public function testRepeatedValuesAndSeparatorsCountTowardEachFieldsLimit(string $name, string $field): void
    {
        $value = str_repeat('A', 32765);
        $tag = '<meta name="'.$name.'" content="'.$value.'">';
        $prefix = $tag.'<meta name="'.$name.'" content=" ">'.$tag.'<meta name="'.$name.'" content="';
        $flow = Flow::read($prefix.'0">', new Paper());
        self::assertSame($value.', '.$value.', 0', $flow->metadata()[$name]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($field);
        Flow::read($prefix.'00">', new Paper())->metadata();
    }

    public function testAuthorsAndGeneratorsHaveIndependentUnicodeLimits(): void
    {
        $value = str_repeat('書', 16382);
        $tags = '<meta name=author content="'.$value.'"><meta name=generator content="'.$value.'">';
        $properties = $this->properties(Pdf::html($tags.$tags)->output());
        $encoded = str_repeat("\x66\xf8", 16382);
        $expected = "\xfe\xff".$encoded."\x00,\x00 ".$encoded;
        self::assertSame(['Author' => $expected, 'Creator' => $expected], $properties);
    }

    public function testOnlyDistinctKeywordsNeedSeparatorsAcrossLists(): void
    {
        $word = str_repeat('A', 65532);
        $prefix = '<meta name=keywords content="'.$word.'"><meta name=keywords content="'.$word.', , ';
        $flow = Flow::read($prefix.'B">', new Paper());
        self::assertSame($word.', B', $flow->metadata()['keywords']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Keywords');
        Flow::read($prefix.'BC">', new Paper())->metadata();
    }

    public function testUnicodeKeywordsCanTakeFewerBytesInThePdfThanInHtml(): void
    {
        $prefix = '<meta name=keywords content="'.str_repeat('書', 32763).', ';
        $properties = $this->properties(Pdf::html($prefix.'B">')->output());
        self::assertSame(65534, strlen($properties['Keywords']));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Keywords');
        Pdf::html($prefix.'BC">');
    }

    private function properties(string $pdf): array
    {
        self::assertSame(1, preg_match_all('~trailer\n<< [^\n]*/Info (\d+) 0 R~', $pdf, $info));
        self::assertSame(1, preg_match('~\n'.$info[1][0].' 0 obj\n<< ([^\n]+) >>\nendobj~', $pdf, $object));
        preg_match_all('~/(\w+) <([0-9a-f]+)>~', $object[1], $entries);
        self::assertCount(count(array_unique($entries[1])), $entries[1]);

        return array_combine($entries[1], array_map('hex2bin', $entries[2]));
    }
}
