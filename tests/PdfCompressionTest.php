<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

#[RequiresFunction('gzcompress')]
#[RequiresFunction('gzuncompress')]
final class PdfCompressionTest extends TestCase
{
    private const string HEADER = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";

    public function testCompressionIsOffByDefault(): void
    {
        $html = str_repeat('<p>North warehouse, shelf 12</p>', 40);
        $plain = Pdf::html($html)->output();
        self::assertSame($plain, Pdf::html($html, compress: false)->output());
        self::assertStringStartsWith("%PDF-1.4\n1 0 obj\n", $plain);
        self::assertStringNotContainsString('/FlateDecode', $plain);
        $compressed = Pdf::html($html, compress: true)->output();
        self::assertStringStartsWith(self::HEADER."1 0 obj\n", $compressed);
        self::assertLessThan(strlen($plain), strlen($compressed));
        self::assertSame($compressed, Pdf::html($html, compress: true)->output());
        self::assertSame(self::objects($plain), self::objects($compressed));
    }

    #[TestWith([''])]
    #[TestWith(['A'])]
    public function testSmallStreamsStayUncompressed(string $html): void
    {
        self::assertSame(Pdf::html($html)->output(), Pdf::html($html, compress: true)->output());
    }

    public function testCompressionKeepsPageNumbersAndLinks(): void
    {
        $html = '<style>@page{size:220px 140px;margin:28px 10px;@bottom-center{content:counter(page)"/"counter(pages)}}'
            .'p{break-before:page}</style><title>Guide</title><a href="#fees">Section</a> '
            .'<a href="https://example.org/">Guide</a><p id="fees">Fees</p>';
        $plain = Pdf::html($html, internalLinks: true, namedDestinations: ['fees'], externalLinks: true);
        $compressed = Pdf::html($html, internalLinks: true, namedDestinations: ['fees'], externalLinks: true, compress: true);
        $pdf = $compressed->output();
        self::assertEquals($plain->papers, $compressed->papers);
        self::assertCount(2, $compressed->papers);
        self::assertSame(2, substr_count($pdf, '/Filter /FlateDecode'));
        self::assertSame(2, substr_count($pdf, '/Subtype /Link '));
        self::assertStringContainsString('/S /URI ', $pdf);
        self::assertStringContainsString('/Dests ', $pdf);
        self::assertSame(self::objects($plain->output()), self::objects($pdf));
    }

    public function testFormResourcesAndFontMapsRoundTrip(): void
    {
        $html = '<style>p{border:8px ridge #0006;text-decoration:underline wavy;text-transform:uppercase}</style>'
            .str_repeat('<p>abcdefghij café Straße</p>', 2);
        $pdf = Pdf::html($html, compress: true)->output();
        self::assertSame(4, substr_count($pdf, '/Filter /FlateDecode'));
        self::assertSame(2, substr_count($pdf, '/Subtype /Form'));
        self::assertSame(1, substr_count($pdf, '/S /Transparency'));
        self::assertStringContainsString('/ToUnicode ', $pdf);
        self::assertSame(self::objects(Pdf::html($html)->output()), self::objects($pdf));
    }

    public function testCompressionWorksWithPageMarksAndBlankSheets(): void
    {
        $html = '<style>@page{size:180px 120px;margin:20px;marks:crop cross}p{break-before:right}</style>Intro<p>Section</p>';
        $pdf = Pdf::html($html, compress: true);
        self::assertCount(3, $pdf->papers);
        self::assertSame(3, substr_count($pdf->output(), '/Filter /FlateDecode'));
        self::assertSame(self::objects(Pdf::html($html)->output()), self::objects($pdf->output()));
    }

    public function testAStreamCanStayPlainBesideACompressedStream(): void
    {
        $html = '<style>@page{size:120px 60px;margin:0}p{break-before:right}</style>A<p>'.str_repeat('ABC', 60).'</p>';
        $pdf = Pdf::html($html, compress: true)->output();
        self::assertStringContainsString("<< /Length 0 >>\nstream\nendstream", $pdf);
        self::assertStringContainsString('/Filter /FlateDecode', $pdf);
        self::assertSame(self::objects(Pdf::html($html)->output()), self::objects($pdf));
    }

    private static function objects(string $pdf): array
    {
        $xref = strrpos($pdf, "\nxref\n");
        self::assertIsInt($xref);
        ++$xref;
        self::assertStringEndsWith("startxref\n{$xref}\n%%EOF\n", $pdf);
        [$table, $trailer] = explode("trailer\n", substr($pdf, $xref), 2);
        $lines = explode("\n", rtrim($table, "\n"));
        self::assertSame('xref', array_shift($lines));
        $range = array_shift($lines);
        self::assertSame('0 '.count($lines), $range);
        self::assertSame('0000000000 65535 f ', $lines[0]);
        $offsets = [];
        foreach (array_slice($lines, 1, preserve_keys: true) as $id => $line) {
            [$offset] = sscanf($line, '%d 00000 n');
            self::assertIsInt($offset);
            self::assertSame(sprintf('%010d 00000 n ', $offset), $line);
            $offsets[$id] = $offset;
        }
        $objects = [explode("\nstartxref", $trailer, 2)[0]];
        foreach ($offsets as $id => $offset) {
            $object = substr($pdf, $offset, ($offsets[$id + 1] ?? $xref) - $offset);
            self::assertStringStartsWith("{$id} 0 obj\n", $object);
            self::assertStringEndsWith("\nendobj\n", $object);
            $objects[$id] = self::decode($object);
        }

        return $objects;
    }

    private static function decode(string $object): string
    {
        if (!str_contains($object, '/Filter /FlateDecode')) {
            return $object;
        }

        // Read each stream by its `/Length` value because compressed bytes may contain PDF delimiters.
        [$prefix, $payload] = explode("\nstream\n", $object, 2);
        [$dictionary, $suffix] = explode(' /Filter /FlateDecode /Length ', $prefix, 2);
        [$length] = sscanf($suffix, '%d >>');
        self::assertIsInt($length);
        self::assertSame("\nendstream\nendobj\n", substr($payload, $length));
        $decoded = gzuncompress(substr($payload, 0, $length));
        self::assertIsString($decoded);

        return $dictionary.' /Length '.strlen($decoded)." >>\nstream\n{$decoded}endstream\nendobj\n";
    }
}
