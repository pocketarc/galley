<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use RuntimeException;

enum Rasterizer: string
{
    case Poppler = 'pdftoppm';
    case Ghostscript = 'gs';

    public function pages(string $pdf, array $papers): array
    {
        $command = match ($this) {
            self::Poppler => [$this->value, '-r', '96', '-'],
            self::Ghostscript => [$this->value, '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dPDFSTOPONERROR',
                '-sDEVICE=ppmraw', '-r96', '-dTextAlphaBits=4', '-dGraphicsAlphaBits=4', '-sOutputFile=-', '-'],
        };
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("Cannot run {$this->value}. Check that it is on your PATH.");
        }

        [$input, $output] = $pipes;
        $failure = null;
        $pages = [];
        try {
            $written = fwrite($input, $pdf);
            fclose($input);
            if ($written !== strlen($pdf)) {
                throw new RuntimeException("Proof could not send the entire PDF to {$this->value}.");
            }

            $pages = $this->readPages($output, $papers);
        } catch (RuntimeException $error) {
            $failure = $error;
        } finally {
            fclose($output);
            $status = proc_close($process);
        }

        if ($status !== 0) {
            throw new RuntimeException("{$this->value} exited with status {$status}.", previous: $failure);
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $pages;
    }

    public function readPages($output, array $papers): array
    {
        $pages = [];
        foreach ($papers as $index => $paper) {
            $size = "{$paper->displayWidthPx} {$paper->displayHeightPx}";
            $magic = fgets($output);
            // Ghostscript writes a comment before each page's dimensions in PPM output.
            do {
                $dimensions = fgets($output);
            } while ($dimensions !== false && str_starts_with($dimensions, '#'));
            if ($magic !== "P6\n" || $dimensions !== "$size\n" || fgets($output) !== "255\n") {
                throw new RuntimeException(sprintf('%s produced unexpected raster output for page %d.', $this->value, $index + 1));
            }

            $digest = hash_init('sha256');
            $blank = true;
            $remaining = $paper->displayWidthPx * $paper->displayHeightPx * 3;
            while ($remaining > 0) {
                $pixels = fread($output, min(65536, $remaining));
                if ($pixels === false || $pixels === '') {
                    throw new RuntimeException("Unexpected raster output from {$this->value}.");
                }
                $blank = $blank && strspn($pixels, "\xff") === strlen($pixels);
                hash_update($digest, $pixels);
                $remaining -= strlen($pixels);
            }

            $pages[] = ['size' => $size, 'digest' => $blank ? null : hash_final($digest)];
        }
        if ($pages === [] || fgetc($output) !== false) {
            throw new RuntimeException("Unexpected raster output from {$this->value}.");
        }

        return $pages;
    }
}
