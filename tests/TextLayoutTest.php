<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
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
        $pages = iterator_to_array(TextLayout::pages($flow, $flow->paper));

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
        $pages = TextLayout::pages($flow, $flow->paper);

        return array_map(static fn (array $page) => array_column($page, 'text'), iterator_to_array($pages));
    }
}
