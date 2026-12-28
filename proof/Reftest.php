<?php

declare(strict_types=1);

namespace PocketArc\Galley\Proof;

use Dom\HTMLDocument;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;
use RuntimeException;

final class Reftest
{
    public static function matchingFonts(array $samples): array
    {
        $groups = [];
        foreach ($samples as $font => $digest) {
            if ($digest === null) {
                throw new RuntimeException("The font sample for {$font} is blank.");
            }
            $groups[$digest][] = $font;
        }

        return array_values(array_filter($groups, static fn (array $fonts) => count($fonts) > 1));
    }

    public static function referencePath(string $path, string $href): ?string
    {
        $source = realpath($path);
        if ($source === false || $href === '' || str_contains($href, "\0")) {
            return null;
        }

        $directory = dirname($source);
        if (str_starts_with($href, '/')) {
            // WPT links use the test server root. Shared references are available only to CSS tests in the local WPT copy.
            if (!str_starts_with($source, __DIR__.'/wpt/css/') || !str_starts_with($href, '/css/reference/')) {
                return null;
            }
            $directory = __DIR__.'/wpt/css/reference';
            $href = substr($href, strlen('/css/reference/'));
        }

        $reference = realpath($directory.'/'.$href);
        if ($reference === false || !str_starts_with($reference, $directory.'/')
            || !str_ends_with($reference, '.html') || $reference === $source || !is_file($reference)) {
            return null;
        }

        return $reference;
    }

    public static function run(
        string $path,
        Font $font = Font::Courier,
        ?Paper $paper = null,
        Rasterizer $rasterizer = Rasterizer::Poppler,
        bool $checkCompression = false,
    ): void {
        $html = self::read($path);
        $document = Markup::parse($html);
        $links = $document->querySelectorAll('link[rel="match"], link[rel="mismatch"]');
        $link = $links->item(0);
        $href = $link?->getAttribute('href') ?? '';
        $reference = self::referencePath($path, $href);
        if ($links->length !== 1 || $link === null || $reference === null) {
            throw new RuntimeException('Specify exactly one local HTML reference with rel="match" or rel="mismatch".');
        }

        $paper ??= new Paper(widthPx: 480, heightPx: 288, marginPx: 48);
        $test = Pdf::html($html, $paper, $font);
        $pages = $rasterizer->pages($test->output(), $test->papers);
        if ($checkCompression) {
            // A reference mismatch can hide a compression change, so compare every page with the original first.
            $compressed = Pdf::html($html, $paper, $font, compress: true);
            if ($compressed->output() !== $test->output()) {
                self::compareCompression($pages, $rasterizer->pages($compressed->output(), $compressed->papers));
            }
            unset($compressed);
        }
        unset($test);
        $referenceHtml = self::read($reference);
        $referenceDocument = Markup::parse($referenceHtml);
        $control = Pdf::html($referenceHtml, $paper, $font);

        self::compare(
            self::selectPages($document, $pages),
            self::selectPages($referenceDocument, $rasterizer->pages($control->output(), $control->papers)),
            $link->getAttribute('rel') === 'match',
        );
    }

    public static function compareCompression(array $original, array $compressed): void
    {
        if (count($original) !== count($compressed)) {
            throw new RuntimeException(sprintf('Compression changed the page count from %d to %d.',
                count($original), count($compressed)));
        }
        foreach ($original as $index => $page) {
            if ($page !== $compressed[$index]) {
                throw new RuntimeException(sprintf('Compression changed page %d.', $index + 1));
            }
        }
    }

    public static function selectPages(HTMLDocument $document, array $pages): array
    {
        $meta = $document->querySelectorAll('meta[name="reftest-pages" i]');
        if ($meta->length === 0) {
            return $pages;
        }

        $content = $meta->item(0)?->getAttribute('content');
        if ($meta->length !== 1 || $content === null) {
            throw new RuntimeException('The reftest-pages selection is invalid.');
        }

        $selected = [];
        foreach (explode(',', $content) as $part) {
            if (!preg_match('/\A(\d*)(?:\s*-\s*(\d*))?\z/', trim($part), $bounds)) {
                throw new RuntimeException('The reftest-pages selection is invalid.');
            }

            $from = $bounds[1];
            $to = $bounds[2] ?? $from;
            $first = $from === '' ? 1 : intval($from);
            $last = $to === '' ? PHP_INT_MAX : intval($to);
            if (($from === '' && $to === '') || $first < 1 || $last < $first) {
                throw new RuntimeException('The reftest-pages selection is invalid.');
            }

            $limit = min($last, count($pages));
            for ($number = $first; $number <= $limit; $number++) {
                $selected[$number - 1] = true;
            }
        }
        if ($selected === []) {
            throw new RuntimeException('No pages match the reftest-pages selection.');
        }

        return array_intersect_key($pages, $selected);
    }

    public static function compare(array $actual, array $expected, bool $mustMatch): void
    {
        $indices = array_keys($actual);
        $actual = array_values($actual);
        $expected = array_values($expected);
        foreach ($actual as $index => $page) {
            if (isset($expected[$index]) && $page['size'] !== $expected[$index]['size']) {
                throw new RuntimeException(sprintf('Page %d has different dimensions in the two documents.', $indices[$index] + 1));
            }
        }

        if (array_filter(array_column($actual, 'digest')) === [] && array_filter(array_column($expected, 'digest')) === []) {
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
                throw new RuntimeException(sprintf('The first difference is on page %d.', $indices[$index] + 1));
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
