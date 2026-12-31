<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\PatternedLine;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class AbbreviationTest extends PaginationTestCase
{
    public function testTheUnderlineSplitsAcrossSheetsAndTheBookmarkKeepsTheSourceText(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/abbreviation-print.html');
        self::assertIsString($html);
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['ASC', 0, 18]], [['II', 0, 18], ['UTC ETA kg', 0, 43]]], $this->lines($pages));
        [[$first], [$second, $labels]] = $pages;
        self::assertSame([2 => '008000'], $first->colorChanges);
        self::assertSame('008000', $second->color);
        self::assertSame([1 => '000080'], $second->colorChanges);
        self::assertEquals(['underline' => [new PatternedLine(new Rectangle('000080', 0, 20, 36, 1), 'dotted')]],
            $first->decorations());
        self::assertEquals(['underline' => [new PatternedLine(new Rectangle('000080', 0, 20, 24, 1), 'dotted')]],
            $second->decorations());
        self::assertEquals(['underline' => [new PatternedLine(new Rectangle('000000', 96, 45, 24, 1), 'dotted')]],
            $labels->decorations());

        $pdf = Pdf::html($html);
        self::assertCount(2, $pdf->papers);
        $bytes = $pdf->output();
        self::assertSame(1, substr_count($bytes, '/S /H1 '));
        self::assertSame(1, substr_count($bytes, '/Title '));
        self::assertStringContainsString('/Title <'.bin2hex('ascii').'>', $bytes);
        self::assertSame(3, substr_count($bytes, ' re W n'));
        self::assertStringNotContainsString('/Info ', $bytes);
    }

    #[TestWith(['<abbr>ETA</abbr>', 'ETA'])]
    #[TestWith(['<span title="Arrival"><abbr>ETA</abbr></span>', 'ETA'])]
    #[TestWith(['<abbr title></abbr>', ''])]
    #[TestWith(['<abbr hidden title="Arrival">ETA</abbr>', ''])]
    #[TestWith(['<abbr title>ETA</abbr>', '<u style="text-decoration-style:dotted">ETA</u>'])]
    #[TestWith(['<ABBR TITLE="">ETA</ABBR>', '<u style="text-decoration-style:dotted">ETA</u>'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration:none">ETA</abbr>', 'ETA'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration:initial">ETA</abbr>', 'ETA'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration-line:unset">ETA</abbr>', 'ETA'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration:underline">ETA</abbr>', '<u>ETA</u>'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration-style:inherit">ETA</abbr>', '<u>ETA</u>'])]
    #[TestWith(['<abbr title="Arrival" style="text-decoration-style:solid">ETA</abbr>', '<u>ETA</u>'])]
    #[TestWith(['<abbr style="text-decoration-line:underline">ETA</abbr>', '<u>ETA</u>'])]
    public function testTheDefaultDependsOnTheElementsOwnTitleAndYieldsToCss(string $input, string $expected): void
    {
        self::assertSame(Pdf::html('A'.$expected.'Z')->output(), Pdf::html('A'.$input.'Z')->output());
    }

    public function testASelectorMatchesTheDecodedTitleAndChangesOnlyTheUnderline(): void
    {
        $css = 'abbr[title="Research & Development"] {text-decoration-color:teal!important;text-decoration-thickness:2px}';
        $html = '<abbr title="Research &amp; Development" style="text-decoration-color:red">R&amp;D</abbr>';
        [[$line]] = $this->pages($html, $css.'body {font-size:20px}', '@page {size:120px 25px; margin:0}');
        self::assertSame('R&D', $line->text);
        self::assertSame('000000', $line->color);
        self::assertEquals(['underline' => [new PatternedLine(new Rectangle('008080', 0, 20, 36, 2), 'dotted')]],
            $line->decorations());
    }

    #[TestWith(['<abbr title="Arrival" TITLE="ETA">ETA</abbr>'])]
    #[TestWith(['<abbr hidden value="Arrival">ETA</abbr>'])]
    #[TestWith(['<abbr style="display:inline-block">ETA</abbr>'])]
    #[TestWith(['<abbr/>'])]
    public function testUnsupportedMarkupIsRejected(string $html): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($html);
    }
}
