<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class InlineValueTest extends PaginationTestCase
{
    public function testOnlyVisibleValuesReachTheHeadingAndBookmark(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/inline-values-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['Bus 9 am', 0, 18], ['$24 $18', 0, 43]]], $this->lines($pages));
        [[$departure, $fares]] = $pages;
        self::assertSame([4 => '000080'], $departure->colorChanges);
        self::assertSame('800000', $fares->color);
        self::assertSame([3 => '000000', 4 => '008000'], $fares->colorChanges);
        self::assertSame([4 => Font::CourierBold], $fares->fontChanges);
        $pdf = Pdf::html($html)->output();
        self::assertSame(1, substr_count($pdf, '/S /H1 '));
        self::assertStringContainsString('/Title <'.bin2hex('Bus 9 am $24 $18').'>', $pdf);
    }

    #[TestWith(['<time>09:00</time>', '09:00'])]
    #[TestWith(['<time datetime="09:00"></time>', ''])]
    #[TestWith(['<data value="3"></data>', ''])]
    #[TestWith(['<data value="3" hidden>Three</data>', ''])]
    #[TestWith(['<TIME DATETIME="09:00"><b>9</b> am</TIME>', '<b>9</b> am'])]
    #[TestWith(['<data value="9" lang="nl" style="color:green">negen</data>', '<span lang="nl" style="color:green">negen</span>'])]
    #[TestWith(['<ins datetime="2026-04-20" cite="edits">New</ins>', '<ins>New</ins>'])]
    #[TestWith(['<del datetime="2026-04-20" cite="edits">Old</del>', '<del>Old</del>'])]
    public function testMetadataDoesNotInsertTextOrSeparateWords(string $markup, string $visible): void
    {
        self::assertSame(Pdf::html('A'.$visible.'B')->output(), Pdf::html('A'.$markup.'B')->output());
    }

    public function testAttributeValuesMatchAfterDecodingAndRemainCaseSensitive(): void
    {
        $css = 'data[value="A&B"] {color:red} time[datetime="15:00"] + data {font-weight:bold}'
            .'ins[cite="Notes"] {color:green} del[datetime^="2026-"] {color:blue}';
        $body = '<data value="A&amp;B">A</data><time datetime="15:00">B</time><data value="a&amp;b">C</data>'
            .'<ins cite="notes">D</ins><del datetime="2026-02-01">E</del>';
        [[$line]] = $this->pages($body, $css, '');
        self::assertSame('ABCDE', $line->text);
        self::assertSame('ff0000', $line->color);
        self::assertSame([1 => '000000', 4 => '0000ff'], $line->colorChanges);
        self::assertSame([2 => Font::CourierBold, 3 => Font::Courier], $line->fontChanges);
    }

    #[TestWith(['<time value="3">Three</time>'])]
    #[TestWith(['<data datetime="09:00">9 am</data>'])]
    #[TestWith(['<data cite="source" hidden>Three</data>'])]
    #[TestWith(['<del value="1">One</del>'])]
    #[TestWith(['<ins datetime="2026" DATETIME="2025">Item</ins>'])]
    #[TestWith(['<time datetime="09:00" style="display:inline-block">9 am</time>'])]
    #[TestWith(['<span datetime="09:00">9 am</span>'])]
    #[TestWith(['<cite cite="book">Book</cite>'])]
    public function testAttributeAndDisplayLimits(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
