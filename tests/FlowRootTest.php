<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Layout\Bullet;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FlowRootTest extends PaginationTestCase
{
    #[TestWith([''])]
    #[TestWith(['-list-item'])]
    public function testBorderedBoxesFromTheFlowRootExamples(string $suffix): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-display/display-flow-root'.$suffix.'-001';
        $input = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($input);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<span [^>]+border:3px[^>]*>.*?</span>~s', $input, $box));
        self::assertSame(1, preg_match('~<div [^>]+border:3px[^>]*></div>~', $reference, $expected));

        // The marker needs a line box and must fit within the last box's fixed height.
        // The test uses a 10-pixel line height.
        $css = 'body {padding-left:100px; font:10px/1 monospace}';
        if ($suffix !== '') {
            self::assertSame(1, preg_match('/\.li \{[^}]+}/', $input, $style));
            $css .= $style[0];
        }
        $paper = new Paper(300, 100, 0);
        $html = '<style>'.$css.'</style>'.$box[0];
        self::assertSame(Pdf::html('<style>'.$css.'</style>'.$expected[0], $paper)->output(), Pdf::html($html, $paper)->output());
        $items = $this->pages($html, '', '@page {size:300px 100px;margin:0}')[0];
        self::assertEquals(new Rectangle('000000', 100, 0, 200, 3), $items[0]);
        self::assertEquals(new Rectangle('000000', 100, 13, 200, 3), $items[1]);
        if ($suffix === '') {
            self::assertCount(4, $items);
        } else {
            self::assertInstanceOf(Bullet::class, $items[4]);
        }
    }

    public function testFlowRootListItemsKeepTheirMarkersAcrossPages(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/flow-root-print.html');
        self::assertIsString($html);
        $pages = $this->pages($html, '', '');
        self::assertSame([
            [['Queue', 28, 28], ['Check', 64, 52]],
            [['Ship', 64, 28]],
        ], $this->lines($pages));
        $this->assertPdfPages('', $html, ['Queue1.Check', '2.Ship']);
    }

    #[TestWith(['flow-root'])]
    #[TestWith(['BLOCK flow-root'])]
    #[TestWith(['Flow-Root block'])]
    public function testFlowRootOnGeneratedTextAndInlineElements(string $display): void
    {
        $html = '<style>html, body {display:'.$display.'} span, span::after {width:96px;display:'.$display.'}'
            .'span::after {content:"Ship"}</style><p>Pick<span>Pack</span></p>';
        self::assertSame(Pdf::html('<p>Pick<br>Pack<br>Ship</p>')->output(), Pdf::html($html)->output());
    }

    public function testWinningFlowRootValueControlsAutomaticSteps(): void
    {
        $css = 'li {display:flow-root list-item} .plain {display:block flow-root}';
        $this->assertPdfPages($css, '<ol reversed><li>A<li class=plain>B<li>C</ol>', ['2.AB1.C']);
    }

    public function testAllListItemOrdersKeepTheImplicitCounter(): void
    {
        $source = file_get_contents(__DIR__.'/../proof/wpt/css/css-display/parsing/display-valid.html');
        self::assertIsString($source);
        preg_match_all('/test_valid_value\("display", "([^"]+)", "flow-root list-item"\);/', $source, $cases);
        self::assertCount(8, $cases[1]);
        foreach ($cases[1] as $value) {
            $this->assertPdfPages('span {display:'.$value.'; list-style:decimal inside}', '<span>X</span><span>Y</span>', ['1.X2.Y']);
        }
    }

    #[TestWith([''])]
    #[TestWith(['-list-item'])]
    public function testMarginsFromTheFlowRootExamples(string $suffix): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-display/display-flow-root'.$suffix.'-001';
        $css = 'body {padding-left:100px; font:16px/1 monospace}';
        $boxes = [];
        foreach (['', '-ref'] as $variant) {
            $html = file_get_contents($path.$variant.'.html');
            self::assertIsString($html);
            self::assertSame(1, preg_match('~<div style="border:1px solid">.*?(?=\n\n)~s', $html, $match));
            $boxes[] = $match[0];
            if ($variant === '' && $suffix !== '') {
                self::assertSame(1, preg_match('/\.li \{[^}]+}/', $html, $style));
                $css .= $style[0];
            }
        }
        $rules = '<style>'.$css.'</style>';
        self::assertSame(Pdf::html($rules.$boxes[1])->output(), Pdf::html($rules.$boxes[0])->output());
    }

    #[TestWith(['float:left'])]
    #[TestWith(['margin:20% 0'])]
    #[TestWith(['margin-block-start:-1px'])]
    public function testFlowRootRejectsFloatsAndUnsupportedMargins(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<div style="display:flow-root;'.$rule.'">A</div>');
    }
}
