<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\LineBreaker;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;

final class TextLayoutTest extends TestCase
{
    public function testInlineTextSharesWhitespaceAndWordBoundaries(): void
    {
        $html = "<title>Title</title><p>  Tea\n<span> \t&amp; </span> cof<!-- -->fee<span>!</span> </p>";

        self::assertSame([['Tea & coffee!']], $this->lines($html));
    }

    public function testOnlyExplicitLineBreaksPreserveEmptyLines(): void
    {
        $html = '<div>One<p>Two<br><br>Three</p></div><p></p><div>Four</div>';

        self::assertSame([['One', 'Two', '', 'Three', 'Four']], $this->lines($html));
    }

    public function testWrappingUsesWholeWordsUnlessAWordExceedsTheLineWidth(): void
    {
        $paper = new Paper(widthPx: 48, heightPx: 100, marginPx: 0);

        self::assertSame([['aa bb', 'cc', '12345', '67 dd']], $this->lines('aa bb cc 123<span>4567</span> dd', $paper));
    }

    public function testSingleLineMeasurementAcceptsAnExactFitAndRejectsOneUnitLess(): void
    {
        foreach ([[Font::Courier, 19200], [Font::TimesRoman, 22224]] as [$font, $advance]) {
            $breaker = new LineBreaker($font, 16);
            self::assertSame(0, $breaker->advanceIfFits('', 0));
            self::assertSame($advance, $breaker->advanceIfFits('AB', $advance));
            self::assertNull($breaker->advanceIfFits('AB', $advance - 1));
        }
    }

    public function testSuffixStartsMatchWrappingFromEveryCharacter(): void
    {
        foreach ([Font::Courier, Font::TimesRoman] as $font) {
            $breaker = new LineBreaker($font, 5);
            foreach (['AA BBB CC', 'ii WW iii W', 'A BBBBBBBBBBB c dd', 'ZZZZZZZZZZZZZZZ'] as $text) {
                foreach ([5, 9, 12, 15, 22, 50] as $width) {
                    $starts = iterator_to_array($breaker->suffixStarts($text, $width));
                    for ($offset = 0; $offset < strlen($text); ++$offset) {
                        if ($text[$offset] === ' ') {
                            continue;
                        }
                        $count = iterator_count($breaker->wrap(substr($text, $offset), $width, false));
                        $first = array_find_key($starts, static fn (int $start) => $start <= $offset);
                        self::assertNotNull($first);
                        self::assertSame($count, $first + 1, "$font->name at width $width, offset $offset in '$text'");
                    }
                }
            }
        }
    }

    public function testFirstCourierLineDoesNotAllocateTheRemainingLines(): void
    {
        $text = str_repeat('x', 131072);
        $breaker = new LineBreaker(Font::Courier, 16);
        $before = memory_get_usage();
        $lines = $breaker->wrap($text, 10, false);
        $first = $lines->current();
        $allocated = memory_get_usage() - $before;

        self::assertSame(['x', false, 9.6], [$first->text, $first->spaceAfter, $first->widthPx]);
        self::assertLessThan(strlen($text), $allocated);
    }

    public function testCourierResumesACutWordOnAWiderPageAndPreservesExplicitBreaks(): void
    {
        $html = '<style>@page { size: 96px 60px; margin: 0 } @page:first { size: 48px 40px }</style>'
            .'ab cdefgh ijk xyz<br><br>End';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));

        self::assertSame([['ab', 'cdefg'], ['h ijk xyz', '', 'End']],
            array_map(static fn (array $page) => array_column($page, 'text'), $pages));
        self::assertSame([true, false, true, false, false], array_column(array_merge(...$pages), 'spaceAfter'));
    }

    public function testWrappedLinesContinueOnTheNextPageWithoutATrailingPage(): void
    {
        $paper = new Paper(widthPx: 48, heightPx: 40, marginPx: 0);

        self::assertSame([['One', 'Two'], ['Three', 'Four']], $this->lines('One Two Three Four', $paper));
    }

    public function testPageBreaksDoNotCreateEmptyPagesAtEitherEnd(): void
    {
        $html = '<div style="break-before: page">One</div>'
            .'<p style="BREAK-BEFORE: PAGE;">Two</p><div style="break-before:page"></div>';

        self::assertSame([['One'], ['Two']], $this->lines($html));
    }

    public function testBaselinesRestartAtTheTopMarginAfterAPageBreak(): void
    {
        $paper = new Paper(widthPx: 80, heightPx: 60, marginPx: 10);
        $flow = Flow::read('First<br>Next<br>Last', $paper);
        $pages = iterator_to_array(TextLayout::pages($flow));

        self::assertSame([10, 10], array_column($pages[0], 'leftPx'));
        self::assertSame([24, 44], array_column($pages[0], 'baselinePx'));
        self::assertSame([24], array_column($pages[1], 'baselinePx'));
    }

    public function testEmptyInputProducesOneEmptyPage(): void
    {
        self::assertSame([[]], $this->lines(''));
    }

    #[DataProvider('invalidPageSizes')]
    public function testPageMustFitAtLeastOneCharacterAndLine(int $width, int $height, int $margin): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->lines('Text', new Paper($width, $height, $margin));
    }

    public static function invalidPageSizes(): iterable
    {
        yield [100, 100, -1];
        yield [100, 100, 50];
        yield [9, 20, 0];
        yield [10, 19, 0];
    }

    private function lines(string $html, Paper $paper = new Paper()): array
    {
        $flow = Flow::read($html, $paper);
        $pages = TextLayout::pages($flow);

        return array_map(static fn (array $page) => array_column($page, 'text'), iterator_to_array($pages));
    }
}
