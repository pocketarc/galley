<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use RuntimeException;

final class Rasterizer
{
    public static function pages(string $pdf, array $papers): array
    {
        $process = proc_open(['pdftoppm', '-r', '96', '-'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
        }

        [$input, $output] = $pipes;
        try {
            $written = fwrite($input, $pdf);
            fclose($input);
            if ($written !== strlen($pdf)) {
                throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
            }

            $pages = self::readPages($output, $papers);
        } finally {
            fclose($output);
            $status = proc_close($process);
        }

        if ($status !== 0) {
            throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
        }

        return $pages;
    }

    public static function readPages($output, array $papers): array
    {
        $pages = [];
        foreach ($papers as $index => $paper) {
            $size = "{$paper->widthPx} {$paper->heightPx}";
            if (fgets($output) !== "P6\n" || fgets($output) !== "$size\n" || fgets($output) !== "255\n") {
                throw new RuntimeException(sprintf('pdftoppm produced unexpected raster output for page %d.', $index + 1));
            }

            $digest = hash_init('sha256');
            $blank = true;
            $remaining = $paper->widthPx * $paper->heightPx * 3;
            while ($remaining > 0) {
                $pixels = fread($output, min(65536, $remaining));
                if ($pixels === false || $pixels === '') {
                    throw new RuntimeException('Unexpected raster output from pdftoppm.');
                }
                $blank = $blank && strspn($pixels, "\xff") === strlen($pixels);
                hash_update($digest, $pixels);
                $remaining -= strlen($pixels);
            }

            $pages[] = ['size' => $size, 'digest' => $blank ? null : hash_final($digest)];
        }
        if ($pages === [] || fgetc($output) !== false) {
            throw new RuntimeException('Unexpected raster output from pdftoppm.');
        }

        return $pages;
    }
}
