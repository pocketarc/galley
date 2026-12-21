<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use PocketArc\Galley\Paper;
use RuntimeException;

final class Rasterizer
{
    public static function pages(string $pdf, Paper $paper): array
    {
        $process = proc_open(['pdftoppm', '-r', '96', '-'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
        }

        [$input, $output] = $pipes;
        $pages = [];
        try {
            $written = fwrite($input, $pdf);
            fclose($input);
            if ($written !== strlen($pdf)) {
                throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
            }

            $dimensions = "{$paper->widthPx} {$paper->heightPx}\n";
            $length = $paper->widthPx * $paper->heightPx * 3;
            while (($magic = fgets($output)) !== false) {
                if ($magic !== "P6\n" || fgets($output) !== $dimensions || fgets($output) !== "255\n") {
                    throw new RuntimeException('Unexpected raster output from pdftoppm.');
                }

                $digest = hash_init('sha256');
                $blank = true;
                $remaining = $length;
                while ($remaining > 0) {
                    $pixels = fread($output, min(65536, $remaining));
                    if ($pixels === false || $pixels === '') {
                        throw new RuntimeException('Unexpected raster output from pdftoppm.');
                    }
                    $blank = $blank && strspn($pixels, "\xff") === strlen($pixels);
                    hash_update($digest, $pixels);
                    $remaining -= strlen($pixels);
                }

                $pages[] = $blank ? null : hash_final($digest);
            }
        } finally {
            fclose($output);
            $status = proc_close($process);
        }

        if ($status !== 0) {
            throw new RuntimeException('Cannot run pdftoppm. Check that it is on your PATH.');
        }
        if ($pages === []) {
            throw new RuntimeException('Unexpected raster output from pdftoppm.');
        }

        return $pages;
    }
}
