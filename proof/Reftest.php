<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use Dom\HTMLDocument;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use RuntimeException;

final class Reftest
{
    public static function run(string $path, Font $font = Font::Courier): void
    {
        $html = self::read($path);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $links = $document->querySelectorAll('link[rel="match"], link[rel="mismatch"]');
        $link = $links->item(0);
        $href = $link?->getAttribute('href') ?? '';
        $directory = realpath(dirname($path));
        $reference = realpath($directory.'/'.$href);

        if ($links->length !== 1 || $link === null || $directory === false || $reference === false
            || !str_starts_with($reference, $directory.'/') || !str_ends_with($reference, '.html')
            || $reference === realpath($path)) {
            throw new RuntimeException('Specify exactly one local HTML reference with rel="match" or rel="mismatch".');
        }

        $paper = new Paper(widthPx: 480, heightPx: 288, marginPx: 48);
        $test = Pdf::html($html, $paper, $font);
        $control = Pdf::html(self::read($reference), $paper, $font);
        if ($test->paper->widthPx !== $control->paper->widthPx || $test->paper->heightPx !== $control->paper->heightPx) {
            throw new RuntimeException('The page sizes differ.');
        }

        self::compare(
            Rasterizer::pages($test->output(), $test->paper),
            Rasterizer::pages($control->output(), $control->paper),
            $link->getAttribute('rel') === 'match',
        );
    }

    public static function compare(array $actual, array $expected, bool $mustMatch): void
    {
        if (array_filter($actual) === [] && array_filter($expected) === []) {
            throw new RuntimeException('Both documents are blank.');
        }

        if (!$mustMatch) {
            if ($actual === $expected) {
                throw new RuntimeException('The documents match, but the test specifies rel="mismatch".');
            }

            return;
        }

        if (count($actual) !== count($expected)) {
            throw new RuntimeException(sprintf('The page counts differ: %d and %d.', count($actual), count($expected)));
        }

        foreach ($actual as $index => $page) {
            if ($page !== $expected[$index]) {
                throw new RuntimeException(sprintf('The first difference is on page %d.', $index + 1));
            }
        }
    }

    private static function read(string $path): string
    {
        $html = file_get_contents($path);
        if ($html === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }

        return $html;
    }
}
