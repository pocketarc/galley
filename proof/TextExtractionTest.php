<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class TextExtractionTest extends TestCase
{
    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    public function testCopyingTransformedTextPreservesTheOriginalCase(Font $font): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/text-transform-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, font: $font)->output();
        $process = proc_open(['pdftotext', '-raw', '-nopgbrk', '-eol', 'unix', '-', '-'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        [$input, $output] = $pipes;
        try {
            $written = fwrite($input, $pdf);
            fclose($input);
            $text = stream_get_contents($output);
        } finally {
            fclose($output);
            $status = proc_close($process);
        }

        self::assertSame(strlen($pdf), $written);
        self::assertSame(0, $status);
        self::assertIsString($text);
        self::assertSame("order id\nbookshop sale\nTOTAL", rtrim($text, "\n"));
    }
}
