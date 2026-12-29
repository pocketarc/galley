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
        self::assertSame("order id\nbookshop sale\nTOTAL", $this->extractText(Pdf::html($html, font: $font)->output()));
    }

    #[TestWith([Font::Courier, "Wi\nii Wi\nii Wi\nii"])]
    #[TestWith([Font::TimesRoman, "Wi ii\nWi ii Wi\nii"])]
    public function testCopyingIndentedJustifiedTextPreservesWordsAcrossLines(Font $font, string $expected): void
    {
        foreach (['none', 'lowercase'] as $transform) {
            $html = '<html style="font-size:20px;text-transform:'.$transform.'">'
                .'<p style="width:70px;text-indent:12px;text-align:justify">Wi ii Wi ii Wi ii</p>';
            $pdf = Pdf::html($html, font: $font)->output();
            self::assertSame($expected, $this->extractText($pdf), $transform);
        }
    }

    public function testCopyingAHeadingAcrossAnOptionalPageBreakPreservesTheOriginalWord(): void
    {
        $html = file_get_contents(__DIR__.'/fixtures/word-breaks-print.html');
        self::assertIsString($html);
        $text = $this->extractText(Pdf::html($html)->output());
        self::assertMatchesRegularExpression('/\Abook\n?shop sale\nBOX-123456\nNorth\nEast\z/', $text);
    }

    #[TestWith([Font::Courier])]
    #[TestWith([Font::TimesRoman])]
    public function testLetterAndWordSpacingPreserveOriginalCaseAndSpaces(Font $font): void
    {
        $html = '<html style="font-size:20px"><h1 style="text-transform:uppercase;letter-spacing:1px;word-spacing:2px">'
            .'Order <span>ab</span> 17</h1>';
        self::assertSame('Order ab 17', $this->extractText(Pdf::html($html, font: $font)->output()));
    }

    private function extractText(string $pdf): string
    {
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

        return rtrim($text, "\n");
    }
}
