<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Proof\Rasterizer;
use PocketArc\Galley\Proof\Reftest;
use RuntimeException;

final class ReftestTest extends TestCase
{
    public function testPageTwoCanMatchAnEntireOnePageReference(): void
    {
        $white = str_repeat("\xff", 60);
        $black = str_repeat("\0", 60);
        $pages = $this->raster("P6\n4 5\n255\n".$white."P6\n5 4\n255\n".$black, [new Paper(4, 5, 0), new Paper(5, 4, 0)]);
        $landscape = ['size' => '5 4', 'digest' => hash('sha256', $black)];
        self::assertSame([['size' => '4 5', 'digest' => null], $landscape], $pages);

        $test = $this->select('<meta name="reftest-pages" content="2">', $pages);
        $reference = $this->select('<p>Landscape</p>', [$landscape]);
        Reftest::compare($test, $reference, true);
        Reftest::compare($reference, $test, true);
        Reftest::compare($pages, [$pages[0]], false);
    }

    public function testRangesSelectEachAvailablePageOnceInDocumentOrder(): void
    {
        $pages = [1, 2, 3, 4, 5, 6, 7];
        self::assertSame($pages, $this->select('<meta charset="utf-8">', $pages));
        self::assertSame([0 => 1, 2 => 3, 3 => 4, 5 => 6, 6 => 7],
            $this->select('<meta name="reftest-pages" content="6-, 3 - 4, -1, 4">', $pages));
        self::assertSame([5 => 6, 6 => 7],
            $this->select('<meta name="reftest-pages" content="6-999999999999999999999">', $pages));
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidSelectionsAreReported(string $html, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->select($html, [1, 2]);
    }

    public static function invalidSelections(): iterable
    {
        $invalid = 'The reftest-pages selection is invalid.';
        yield ['<meta name="reftest-pages">', $invalid];
        yield [str_repeat('<meta name="reftest-pages" content="1">', 2), $invalid];
        foreach (['', '0', '0-1', '2-1', '-', '1,,2', '1--2', '1,foo', '1.5'] as $range) {
            yield ['<meta name="reftest-pages" content="'.$range.'">', $invalid];
        }
        yield ['<meta name="reftest-pages" content="3-">', 'No pages match the reftest-pages selection.'];
    }

    #[DataProvider('invalidRasters')]
    public function testEveryRasterMustMatchItsPaper(string $ppm, array $papers, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->raster($ppm, $papers);
    }

    public static function invalidRasters(): iterable
    {
        $paper = new Paper(4, 5, 0);
        $page = "P6\n4 5\n255\n".str_repeat("\xff", 60);
        $second = 'pdftoppm produced unexpected raster output for page 2.';
        yield [$page.$page, [$paper, new Paper(5, 4, 0)], $second];
        yield [$page, [$paper, $paper], $second];
        yield [$page.$page, [$paper], 'Unexpected raster output from pdftoppm.'];
        yield [substr($page, 0, -1), [$paper], 'Unexpected raster output from pdftoppm.'];
    }

    #[DataProvider('failedComparisons')]
    public function testFailedComparisonsAreReported(array $actual, array $expected, bool $mustMatch, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        Reftest::compare($actual, $expected, $mustMatch);
    }

    public static function failedComparisons(): iterable
    {
        $first = ['size' => '4 5', 'digest' => 'first'];
        $second = ['size' => '4 5', 'digest' => 'second'];
        $blank = ['size' => '4 5', 'digest' => null];
        $wide = ['size' => '5 4', 'digest' => null];
        yield [[$first, $second], [$first, $first], true, 'The first difference is on page 2.'];
        yield [[1 => $second], [$first], true, 'The first difference is on page 2.'];
        yield [[$first], [$first, $blank], true, 'The page counts differ: 1 and 2.'];
        yield [[1 => $first], [$first], false, 'The documents match, but the test specifies rel="mismatch".'];
        yield [[$blank], [$blank], true, 'Both documents are blank.'];
        yield [[$blank, $blank], [$blank], false, 'Both documents are blank.'];
        yield [[$first, $blank], [$first, $wide], true, 'Page 2 has different dimensions in the two documents.'];
        yield [[$first, $blank], [$second, $wide], false, 'Page 2 has different dimensions in the two documents.'];
    }

    private function select(string $html, array $pages): array
    {
        return Reftest::selectPages(HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8'), $pages);
    }

    private function raster(string $ppm, array $papers): array
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        try {
            fwrite($stream, $ppm);
            rewind($stream);

            return Rasterizer::readPages($stream, $papers);
        } finally {
            fclose($stream);
        }
    }
}
