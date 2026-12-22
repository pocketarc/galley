<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLine;
use RuntimeException;

final class PdfWriter
{
    private const float POINTS_PER_PX = 72 / 96;

    // Acrobat limits strings to 65,535 decoded bytes (PDF Reference 1.4, Table C.1).
    private const int MAX_STRING_BYTES = 65535;

    public static function write(
        iterable $pages,
        Paper $paper,
        Font $font,
        ?string $language = null,
        string $title = '',
        ?string $background = null,
    ): string {
        $lang = self::documentLanguage($language);
        $fill = $background === null ? '' : self::drawRectangle(new Rectangle($background,
            $paper->marginLeftPx, $paper->marginTopPx, $paper->printableWidthPx, $paper->printableHeightPx), $paper);
        $mediaBox = sprintf('[0 0 %.2F %.2F]', $paper->widthPx * self::POINTS_PER_PX, $paper->heightPx * self::POINTS_PER_PX);
        $objects = [
            1 => '',
            2 => '',
            3 => "<< /Type /Font /Subtype /Type1 /BaseFont /{$font->value} /Encoding /WinAnsiEncoding >>",
            4 => '<< /Type /StructTreeRoot /K 5 0 R /ParentTree 6 0 R >>',
            5 => '',
            6 => '',
        ];

        $infoId = null;
        $preferences = '';
        if ($title !== '') {
            $objects[] = '<< /Title <'.self::encodeTitle($title).'> >>';
            $infoId = count($objects);
            $preferences = ' /ViewerPreferences << /DisplayDocTitle true >>';
        }
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R{$lang}{$preferences} /MarkInfo << /Marked true >> /StructTreeRoot 4 0 R >>";

        $kids = [];
        $parentTree = [];
        $paragraphIds = [];
        $parts = [];
        foreach ($pages as $page) {
            $pageIndex = count($kids);
            $pageId = count($objects) + 1;
            $contentId = $pageId + 1;
            $kids[] = "{$pageId} 0 R";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /StructParents {$pageIndex} /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '';

            $parents = [];
            $stream = $fill;
            $paragraphs = [];
            foreach ($page as $item) {
                if ($item instanceof Rectangle) {
                    $stream .= self::drawRectangle($item, $paper);
                } else {
                    $paragraphs[$item->paragraph][] = $item;
                }
            }
            foreach ($paragraphs as $paragraph => $lines) {
                if (!isset($paragraphIds[$paragraph])) {
                    $paragraphIds[$paragraph] = count($objects) + 1;
                    $objects[] = '';
                }
                $id = $paragraphIds[$paragraph];
                $mcid = count($parents);
                $parents[] = "{$id} 0 R";
                $parts[$id][] = "<< /Type /MCR /Pg {$pageId} 0 R /MCID {$mcid} >>";
                $stream .= "/P << /MCID {$mcid} >> BDC\nBT\n";
                foreach ($lines as $line) {
                    $stream .= self::drawLine($line, $paper);
                }
                $stream .= "ET\nEMC\n";
            }
            $parentTree[] = $pageIndex.' ['.implode(' ', $parents).']';
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream";
        }

        $paragraphRefs = [];
        foreach ($parts as $id => $fragments) {
            $paragraphRefs[] = "{$id} 0 R";
            $objects[$id] = '<< /Type /StructElem /S /P /P 5 0 R /K ['.implode(' ', $fragments).'] >>';
        }
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).']'
            ." /MediaBox {$mediaBox} /Resources << /Font << /F1 3 0 R >> >> >>";
        $objects[5] = '<< /Type /StructElem /S /Document /P 4 0 R /K ['.implode(' ', $paragraphRefs).'] >>';
        $objects[6] = '<< /Nums ['.implode(' ', $parentTree).'] >>';

        return self::serialize($objects, $infoId);
    }

    private static function encodeTitle(string $title): string
    {
        if (!preg_match('/[^\x20-\x7e]/', $title)) {
            return bin2hex($title);
        }

        if (!function_exists('mb_convert_encoding')) {
            throw new RuntimeException('Enable the PHP mbstring extension to encode PDF titles that contain non-ASCII characters.');
        }

        return 'feff'.bin2hex(mb_convert_encoding($title, 'UTF-16BE', 'UTF-8'));
    }

    private static function documentLanguage(?string $language): string
    {
        if ($language === null || $language === '') {
            return '';
        }
        if (!preg_match('/\A(?:[a-z]{2,8}|[ix]-[a-z0-9]{1,8})(?:-[a-z0-9]{1,8})*\z/i', $language)) {
            throw new InvalidArgumentException('Invalid document language.');
        }

        return " /Lang ({$language})";
    }

    private static function drawRectangle(Rectangle $rectangle, Paper $paper): string
    {
        $color = $rectangle->color;
        if (!preg_match('/\A[0-9a-f]{6}\z/i', $color)) {
            throw new InvalidArgumentException("Unsupported CSS declaration: background: {$color}.");
        }

        return sprintf(
            "/Artifact BMC\nq\n%.6F %.6F %.6F rg\n%.2F %.2F %.2F %.2F re f\nQ\nEMC\n",
            hexdec(substr($color, 0, 2)) / 255,
            hexdec(substr($color, 2, 2)) / 255,
            hexdec(substr($color, 4, 2)) / 255,
            $rectangle->leftPx * self::POINTS_PER_PX,
            ($paper->heightPx - $rectangle->topPx - $rectangle->heightPx) * self::POINTS_PER_PX,
            $rectangle->widthPx * self::POINTS_PER_PX,
            $rectangle->heightPx * self::POINTS_PER_PX,
        );
    }

    private static function drawLine(TextLine $line, Paper $paper): string
    {
        $stream = sprintf(
            '/F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm ',
            $line->fontSizePx * self::POINTS_PER_PX,
            $line->leftPx * self::POINTS_PER_PX,
            ($paper->heightPx - $line->baselinePx) * self::POINTS_PER_PX,
        );
        $text = $line->text.($line->spaceAfter ? ' ' : '');
        $offset = 0;
        do {
            $chunk = substr($text, $offset, self::MAX_STRING_BYTES);
            $stream .= '<'.bin2hex($chunk)."> Tj\n";
            $offset += self::MAX_STRING_BYTES;
        } while ($offset < strlen($text));

        return $stream;
    }

    private static function serialize(array $objects, ?int $infoId): string
    {
        $pdf = "%PDF-1.4\n";
        $size = count($objects) + 1;
        $xref = "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }

        $offset = strlen($pdf);
        $info = $infoId === null ? '' : " /Info {$infoId} 0 R";

        return $pdf.$xref."trailer\n<< /Size {$size} /Root 1 0 R{$info} >>\nstartxref\n{$offset}\n%%EOF\n";
    }
}
