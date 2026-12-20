<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Layout\TextLine;

final class PdfWriter
{
    private const float POINTS_PER_PX = 72 / 96;

    public static function write(iterable $pages, Paper $paper): string
    {
        $mediaBox = sprintf('[0 0 %.2F %.2F]', $paper->widthPx * self::POINTS_PER_PX, $paper->heightPx * self::POINTS_PER_PX);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        ];

        $kids = [];
        foreach ($pages as $page) {
            $stream = "BT\n";
            foreach ($page as $line) {
                $stream .= self::drawLine($line, $paper);
            }
            $stream .= "ET\n";

            $pageId = count($objects) + 1;
            $contentId = $pageId + 1;
            $kids[] = "{$pageId} 0 R";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream";
        }

        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).']'
            ." /MediaBox {$mediaBox} /Resources << /Font << /F1 3 0 R >> >> >>";

        return self::serialize($objects);
    }

    private static function drawLine(TextLine $line, Paper $paper): string
    {
        return sprintf(
            "/F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm <%s> Tj\n",
            $line->fontSizePx * self::POINTS_PER_PX,
            $line->leftPx * self::POINTS_PER_PX,
            ($paper->heightPx - $line->baselinePx) * self::POINTS_PER_PX,
            bin2hex($line->text),
        );
    }

    private static function serialize(array $objects): string
    {
        $pdf = "%PDF-1.4\n";
        $size = count($objects) + 1;
        $xref = "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }

        $offset = strlen($pdf);

        return $pdf.$xref."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$offset}\n%%EOF\n";
    }
}
