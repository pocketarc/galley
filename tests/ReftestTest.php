<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Proof\Options;
use PocketArc\Galley\Proof\Rasterizer;
use PocketArc\Galley\Proof\Reftest;
use RuntimeException;

final class ReftestTest extends TestCase
{
    #[TestWith([[], Rasterizer::Poppler, false])]
    #[TestWith([['--ghostscript'], Rasterizer::Ghostscript, false])]
    #[TestWith([['--compress'], Rasterizer::Poppler, true])]
    #[TestWith([['--ghostscript', '--compress'], Rasterizer::Ghostscript, true])]
    #[TestWith([['--compress', '--ghostscript'], Rasterizer::Ghostscript, true])]
    public function testProofAcceptsTheCompressionFlagWithEitherRenderer(array $arguments, Rasterizer $expected, bool $compress): void
    {
        $options = Options::parse($arguments);
        self::assertNotNull($options);
        self::assertSame($expected, $options->rasterizer);
        self::assertSame($compress, $options->checkCompression);
    }

    #[TestWith([null])]
    #[TestWith([['--compress', '--compress']])]
    #[TestWith([['--ghostscript', '--ghostscript']])]
    #[TestWith([['--ghostscript', '--compress', '--compress']])]
    #[TestWith([['--compress', '--unknown']])]
    public function testProofRejectsDuplicateAndUnknownFlags(?array $arguments): void
    {
        self::assertNull(Options::parse($arguments));
    }

    public function testCompressionCanPreserveAnEntirelyBlankDocument(): void
    {
        $blank = ['size' => '4 5', 'digest' => null];
        Reftest::compareCompression([$blank], [$blank]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Both documents are blank.');
        Reftest::compare([$blank], [$blank], true);
    }

    public function testCompressionCannotChangeThePageCount(): void
    {
        $blank = ['size' => '4 5', 'digest' => null];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Compression changed the page count from 2 to 1.');
        Reftest::compareCompression([$blank, $blank], [$blank]);
    }

    public function testCompressionChecksPagesOutsideTheReferenceSelection(): void
    {
        $blank = ['size' => '4 5', 'digest' => null];
        $text = ['size' => '4 5', 'digest' => 'first'];
        $original = [$text, $text, $blank];
        $compressed = [$text, $blank, $text];
        $selection = '<meta name="reftest-pages" content="1">';
        self::assertSame($this->select($selection, $original), $this->select($selection, $compressed));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Compression changed page 2.');
        Reftest::compareCompression($original, $compressed);
    }

    public function testAReferenceMismatchCannotHideCompressionErrors(): void
    {
        $reference = [['size' => '4 5', 'digest' => null]];
        $original = [['size' => '4 5', 'digest' => 'first']];
        $compressed = [['size' => '4 5', 'digest' => 'second']];
        Reftest::compare($original, $reference, false);
        Reftest::compare($compressed, $reference, false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Compression changed page 1.');
        Reftest::compareCompression($original, $compressed);
    }

    public function testCompressionDoesNotChangePageDimensions(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Compression changed page 1.');
        Reftest::compareCompression([['size' => '4 5', 'digest' => null]], [['size' => '5 4', 'digest' => null]]);
    }

    public function testSharedReferencesAreLocalToTheCssSuite(): void
    {
        $root = __DIR__.'/../proof/';
        $link = '/css/reference/ref-filled-green-100px-square-only.html';
        $reference = realpath($root.'wpt'.$link);
        self::assertIsString($reference);
        foreach (['currentcolor', 'inheritance'] as $name) {
            self::assertSame($reference, Reftest::referencePath($root.'wpt/css/css-color/light-dark-'.$name.'.html', $link));
        }
        self::assertNull(Reftest::referencePath($root.'fixtures/light-dark-print.html', $link));
        self::assertNull(Reftest::referencePath($root.'wpt'.$link, $link));
    }

    public function testLocalReferencesStayInTheFixtureDirectory(): void
    {
        $directory = __DIR__.'/../proof/fixtures/';
        $input = $directory.'light-dark-print.html';
        self::assertSame(realpath($directory.'light-dark-ref.html'), Reftest::referencePath($input, 'light-dark-ref.html'));
        self::assertSame(realpath($directory.'helvetica/widths-ref.html'), Reftest::referencePath($input, 'helvetica/widths-ref.html'));
        self::assertNull(Reftest::referencePath($input, '../wpt/css/reference/ref-filled-green-100px-square-only.html'));
        self::assertNull(Reftest::referencePath($input, '/light-dark-ref.html'));
    }

    #[TestWith(['/css/reference/../css-color/greensquare-ref.html'])]
    #[TestWith(['/css/css-color/greensquare-ref.html'])]
    #[TestWith(['../reference/ref-filled-green-100px-square-only.html'])]
    #[TestWith(['/css/reference/missing.html'])]
    #[TestWith(['//css/reference/ref-filled-green-100px-square-only.html'])]
    #[TestWith(['https://example.org/css/reference/ref-filled-green-100px-square-only.html'])]
    #[TestWith(['light-dark-currentcolor.html'])]
    #[TestWith(["greensquare-ref.html\0"])]
    #[TestWith([''])]
    public function testInvalidReference(string $href): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-color/light-dark-currentcolor.html';
        self::assertNull(Reftest::referencePath($path, $href));
    }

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

    public function testEachPageCanHaveHeaderCommentsButThePixelDataIsLiteral(): void
    {
        $first = "#\n".str_repeat("\0", 58);
        $second = str_repeat("\xff", 48);
        $ppm = "P6\n# Image generated by GPL Ghostscript (device=ppmraw)\n4 5\n255\n".$first
            ."P6\n# second sheet\n# another comment\n4 4\n255\n".$second;
        $papers = [new Paper(4, 5, 0), new Paper(4, 4, 0)];
        self::assertSame([
            ['size' => '4 5', 'digest' => hash('sha256', $first)],
            ['size' => '4 4', 'digest' => null],
        ], $this->raster($ppm, $papers, Rasterizer::Ghostscript));
    }

    public function testPartialPixelsFollowTheRasterizerAndPageRotation(): void
    {
        $paper = new Paper(4, 5, 0, orientation: PageOrientation::RotateRight, widthPt: 3.1, heightPt: 3.7);
        $poppler = "P6\n5 5\n255\n".str_repeat("\xff", 75);
        $ghostscript = "P6\n5 4\n255\n".str_repeat("\xff", 60);
        self::assertSame('5 5', $this->raster($poppler, [$paper])[0]['size']);
        self::assertSame('5 4', $this->raster($ghostscript, [$paper], Rasterizer::Ghostscript)[0]['size']);
        $this->expectException(RuntimeException::class);
        $this->raster($ghostscript, [$paper]);
    }

    public function testFractionalBleedUsesThePrintedSheetSizeForRasterization(): void
    {
        $paper = new Paper(4, 5, 0, orientation: PageOrientation::RotateRight, bleedPt: 0.5);
        $poppler = "P6\n7 6\n255\n".str_repeat("\xff", 126);
        $ghostscript = "P6\n6 5\n255\n".str_repeat("\xff", 90);
        self::assertSame('7 6', $this->raster($poppler, [$paper])[0]['size']);
        self::assertSame('6 5', $this->raster($ghostscript, [$paper], Rasterizer::Ghostscript)[0]['size']);
    }

    public function testMalformedOutputIdentifiesTheSelectedProgram(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('gs produced unexpected raster output for page 1.');
        $this->raster("P6\n# no dimensions\n", [new Paper(4, 5, 0)], Rasterizer::Ghostscript);
    }

    public function testIdenticalFontSamplesAreGroupedByTheirPixels(): void
    {
        self::assertSame([], Reftest::matchingFonts(['Times-Roman' => 'a', 'Courier' => 'b']));
        self::assertSame([['Courier', 'Courier-Oblique', 'Courier-Bold'], ['Times-Roman', 'Times-Italic']],
            Reftest::matchingFonts(['Courier' => 'a', 'Times-Roman' => 'b', 'Courier-Oblique' => 'a',
                'Helvetica' => 'c', 'Times-Italic' => 'b', 'Courier-Bold' => 'a']));
    }

    public function testMissingGlyphIsAnErrorEvenIfTheOtherFacesHaveDifferentPixels(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The font sample for Courier is blank.');
        Reftest::matchingFonts(['Helvetica' => 'a', 'Courier' => null]);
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

    private function raster(string $ppm, array $papers, Rasterizer $rasterizer = Rasterizer::Poppler): array
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        try {
            fwrite($stream, $ppm);
            rewind($stream);

            return $rasterizer->readPages($stream, $papers);
        } finally {
            fclose($stream);
        }
    }
}
