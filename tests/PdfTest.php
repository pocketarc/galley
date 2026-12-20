<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    public function testCrossReferenceOffsetsPointToTheObjectsInAMultipageDocument(): void
    {
        $pdf = Pdf::html('First<div style="break-before:page">Second</div>')->output();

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

    #[DataProvider('unsupportedInputs')]
    public function testUnsupportedInputFailsExplicitly(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);

        Pdf::html($html);
    }

    public static function unsupportedInputs(): iterable
    {
        yield ['<p>caf&eacute;</p>'];
        yield ['<p hidden>Text</p>'];
        yield ['<p style="color: red">Text</p>'];
        yield ['<span style="break-before: page">Text</span>'];
        yield ['<style>p { display: none; }</style>'];
        yield ['<script>print()</script>'];
        yield ['<link rel="stylesheet" href="style.css">'];
        yield ['<img src="image.png">'];
    }
}
