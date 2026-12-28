<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class UnderlinePositionTest extends PaginationTestCase
{
    private const string BASE = 'p{font:20px/32px Courier;text-decoration:underline navy 1px;text-underline-position:under}';
    private const string CLIP = 'p{width:48px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}';

    #[TestWith(['auto', 'auto'])]
    #[TestWith(['under', 'under'])]
    #[TestWith(['from-font', 'from-font'])]
    #[TestWith(['left', 'left'])]
    #[TestWith(['right', 'right'])]
    #[TestWith(['under left', 'under left'])]
    #[TestWith(['from-font left', 'from-font left'])]
    #[TestWith(['right under', 'under right'])]
    #[TestWith(['right from-font', 'from-font right'])]
    #[TestWith(['LEFT   UNDER', 'under left'])]
    #[TestWith(['from-font right', 'from-font right'])]
    public function testPositionKeywordsHaveACanonicalOrder(string $value, string $expected): void
    {
        $css = 'text-underline-position:'.$value;
        self::assertSame($expected, Declarations::parse($css)[0][1]);
        self::assertSame($expected, Declarations::parse($css, page: true)[0][1]);
        self::assertSame($expected, Declarations::marginBox('top-left', $css, [])[0][1]);
    }

    #[TestWith(['auto under'])]
    #[TestWith(['auto from-font'])]
    #[TestWith(['left auto'])]
    #[TestWith(['left right'])]
    #[TestWith(['right under left'])]
    #[TestWith(['under from-font'])]
    #[TestWith(['under under'])]
    #[TestWith(['right right'])]
    #[TestWith(['under initial'])]
    #[TestWith(['below'])]
    public function testInvalidPositionsAreRejected(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{text-underline-position:'.$value.'}</style><p>A</p>');
    }

    #[TestWith(['auto', 'auto', 2])]
    #[TestWith(['auto', '0', 0])]
    #[TestWith(['left', '1px', 1])]
    #[TestWith(['right', 'auto', 2])]
    #[TestWith(['under', 'auto', 5])]
    #[TestWith(['under left', '-1px', 4])]
    #[TestWith(['right under', '10%', 7])]
    #[TestWith(['from-font', '0', 2])]
    #[TestWith(['from-font left', 'calc(10% + 1px)', 5])]
    #[TestWith(['right/**/from-font', '-3px', -1])]
    public function testAnExplicitOffsetStartsAtTheSelectedPosition(string $value, string $offset, int $distance): void
    {
        $line = $this->line('<p>g</p>', 'p{text-underline-position:'.$value.';text-underline-offset:'.$offset.'}');
        self::assertEquals([new Rectangle('000080', 0, $line->baselinePx + $distance, 12, 1)],
            $line->decorations()['underline']);
    }

    public function testEveryBuiltInFaceUsesItsPreferredPosition(): void
    {
        $html = '<p style="font-size:20px;text-underline-position:from-font;text-underline-offset:3px"><u>g</u></p>';
        foreach (Font::cases() as $face) {
            [[$line]] = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(), $face)));
            self::assertEquals(5, $line->decorations()['underline'][0]->topPx - $line->baselinePx);
        }
    }

    public function testOnlyTheDecoratingElementChoosesThePosition(): void
    {
        $line = $this->line('<p>A<span>g</span>B</p>', 'span{text-underline-position:initial;text-underline-offset:8px}');
        self::assertEquals([new Rectangle('000080', 0, 27, 36, 1)], $line->decorations()['underline']);
    }

    public function testTheLowestLetterSetsThePositionForTheWholeUnderline(): void
    {
        $line = $this->line('<p>H<sub>2</sub>O</p>', 'sub{font:12px/12px Courier}p{text-underline-offset:2px}');
        self::assertEquals([new Rectangle('000080', 0, 31, 31.2, 1)], $line->decorations()['underline']);
    }

    public function testAdjacentUnderlinesMeasureTheirOwnText(): void
    {
        $line = $this->line('<p><u>H<span>g</span></u><u>O</u></p>', 'p{text-decoration:none}span{font-size:40px}');
        self::assertEquals([
            new Rectangle('000000', 0, $line->baselinePx + 10, 36, 1),
            new Rectangle('000000', 36, $line->baselinePx + 5, 12, 1),
        ], $line->decorations()['underline']);
    }

    public function testNestedUnderlinesKeepTheirOwnPositions(): void
    {
        $line = $this->line('<p>A<u>B</u>C</p>', 'u{font-size:40px;text-underline-position:initial}');
        self::assertEquals([
            new Rectangle('000080', 0, $line->baselinePx + 10, 48, 1),
            new Rectangle('000000', 12, $line->baselinePx + 4, 24, 2),
        ], $line->decorations()['underline']);
    }

    public function testEachPageUsesOnlyTheTextOnItsLine(): void
    {
        [[$first], [$second]] = $this->pages('<p>H<sub>2</sub>O dry</p>', self::BASE.'p{width:36px}sub{font:12px/12px Courier}',
            '@page{size:160px 32px;margin:0}');
        self::assertSame('H2O', $first->text);
        self::assertSame('dry', $second->text);
        self::assertEquals(29, $first->decorations()['underline'][0]->topPx);
        self::assertEquals(27, $second->decorations()['underline'][0]->topPx);
    }

    #[TestWith(['abc<span>def</span>gh', '-10px'])]
    #[TestWith(['<span>abcdef</span>', 'super'])]
    public function testOnlyVisibleLettersAndTheEllipsisAffectTheUnderline(string $text, string $shift): void
    {
        $line = $this->line('<p>'.$text.'</p>', self::CLIP.'span{vertical-align:'.$shift.'}');
        self::assertSame(3, $line->ellipsis?->offset);
        self::assertEquals([new Rectangle('000080', 0, $line->baselinePx + 5, 48, 1)], $line->decorations()['underline']);
    }

    public function testTheEmptyOverflowMarkerAddsNoText(): void
    {
        $line = $this->line('<p><span>abcdef</span></p>', self::CLIP.'p{text-overflow:""}span{vertical-align:super}');
        self::assertSame('', $line->ellipsis?->text);
        self::assertEquals([new Rectangle('000080', 0, $line->baselinePx - 2, 48, 1)], $line->decorations()['underline']);
    }

    public function testTheUnderlineFollowsTheAlignedText(): void
    {
        $line = $this->line('<p><u>A<span>g</span>B</u></p>',
            'p{text-decoration:none}u{vertical-align:bottom;font:12px/12px Courier}span{background:yellow}');
        self::assertSame([-8], $line->riseChanges);
        self::assertEquals([new Rectangle('000000', 0, 33, 21.6, 0.6)], $line->decorations()['underline']);
    }

    public function testGeneratedTextInheritsThePosition(): void
    {
        $line = $this->line('<p>A</p>', 'p{text-decoration:none}p::before{content:"X";text-decoration:underline}');
        self::assertSame('XA', $line->text);
        self::assertEquals([new Rectangle('000000', 0, 27, 12, 1)], $line->decorations()['underline']);
    }

    #[TestWith(['html{text-underline-position:under}'])]
    #[TestWith(['html{text-underline-position:under}body{text-underline-position:unset}'])]
    #[TestWith(['body{--pos:right under;text-underline-position:var(--pos)}'])]
    #[TestWith(['body{text-underline-position:under!important;text-underline-position:auto}'])]
    public function testThePositionSurvivesTheShorthand(string $rule): void
    {
        [[$line]] = $this->pages('<p>g</p>', $rule.'p{font:20px Courier;text-decoration:underline}', '');
        self::assertEquals(5, $line->decorations()['underline'][0]->topPx - $line->baselinePx);
    }

    #[TestWith(['spelling-error'])]
    #[TestWith(['grammar-error'])]
    public function testErrorMarksIgnoreThePosition(string $mark): void
    {
        $html = '<p style="text-decoration:'.$mark.';text-underline-position:under">g</p>';
        self::assertSame(Pdf::html(str_replace(':under', ':auto', $html))->output(), Pdf::html($html)->output());
    }

    public function testThePositionLeavesOtherDecorationsAlone(): void
    {
        $line = $this->line('<p>g</p>', 'p{text-decoration:underline overline line-through 1px}');
        $shapes = $line->decorations();
        self::assertEquals(27, $shapes['underline'][0]->topPx);
        self::assertEquals(6, $shapes['overline'][0]->topPx);
        self::assertEquals(16, $shapes['line-through'][0]->topPx);
    }

    public function testThePrintedUnderlinesMatchFixedOffsets(): void
    {
        $path = __DIR__.'/../proof/fixtures/underline-position-';
        $test = file_get_contents($path.'print.html');
        $ref = file_get_contents($path.'ref.html');
        self::assertIsString($test);
        self::assertIsString($ref);
        $pdf = Pdf::html($test);
        self::assertCount(1, $pdf->papers);
        self::assertSame(Pdf::html($ref)->output(), $pdf->output());
    }

    public function testAnUnderlineFromABlockUsesThePrintedFontSize(): void
    {
        $line = $this->line('<p>g</p>', 'html{text-decoration:underline;text-underline-position:from-font;'
            .'text-underline-offset:1px}p{text-decoration:none;font-size:30px}');
        self::assertEquals(4, $line->decorations()['underline'][0]->topPx - $line->baselinePx);
    }

    public function testPositionKeywordsWorkInFeatureQueries(): void
    {
        $line = $this->line('<p>g</p>', 'p{text-underline-position:initial}'
            .'@supports (text-underline-position:right under){p{text-underline-position:under}}'
            .'@supports (text-underline-position:left right){p{text-decoration:none}}');
        self::assertEquals(27, $line->decorations()['underline'][0]->topPx);
    }

    #[TestWith(['under', 5.25])]
    #[TestWith(['from-font', 2.7])]
    public function testOffsetsKeepFractionalFontMetrics(string $position, float $expected): void
    {
        $line = $this->line('<p>g</p>', 'p{font-size:17px;text-underline-position:'.$position.';text-underline-offset:1px}');
        self::assertEqualsWithDelta($expected, $line->decorations()['underline'][0]->topPx - $line->baselinePx, 0.001);
    }

    private function line(string $body, string $css): TextLine
    {
        [[$line]] = $this->pages($body, self::BASE.$css, '@page{size:240px 120px;margin:0}');

        return $line;
    }
}
