<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class FirstPageRowTest extends TestCase
{
    private const string SHEETS = '@page {size:120px 100px;margin:0} @page Cover {size:110px 20px}';
    private const string BORDER = 'border-top:solid calc(12px - 10vw)';

    #[TestWith(['border-top:solid calc(360px - 300vw)', ''])]
    #[TestWith(['border-bottom:double calc(252px - 210vw)', ''])]
    #[TestWith(['border-block:solid calc(132px - 110vw)', ''])]
    #[TestWith(['border-block:solid calc(120px - 100vw)', 'Cover'])]
    #[TestWith(['border-top:solid calc(240px - 200vw)', 'Cover'])]
    public function testBothBordersMustFitOnTheFirstSheet(string $border, string $page): void
    {
        foreach (['div' => '<div></div>A', 'em::before' => '<em></em>A'] as $selector => $body) {
            $generated = $selector === 'div' ? '' : 'content:"";display:block;';
            $css = self::SHEETS.$selector.' {'.$generated.'page:Cover;'.$border.'}';
            $this->assertPage($page, '<style>'.$css.'</style>'.$body);
        }
    }

    #[TestWith(['height:0', ''])]
    #[TestWith(['max-height:0', ''])]
    #[TestWith(['height:1px', 'Cover'])]
    #[TestWith(['max-height:1px', 'Cover'])]
    #[TestWith(['height:1px;max-height:0', ''])]
    #[TestWith(['height:0;min-height:1px', 'Cover'])]
    #[TestWith(['max-height:0;min-height:1px', 'Cover'])]
    #[TestWith(['height:1px;box-sizing:border-box;padding-top:1px', ''])]
    #[TestWith(['max-height:2px;box-sizing:border-box;border-block:solid 1px', ''])]
    #[TestWith(['height:1px;padding-block:1px', 'Cover'])]
    #[TestWith(['max-height:1px;border-block:solid 1px', 'Cover'])]
    #[TestWith(['height:20px;padding-top:1px', ''])]
    #[TestWith(['padding-top:20px', ''])]
    #[TestWith(['padding-bottom:20px', ''])]
    public function testAnEmptyRowMustFitInsideEachAncestor(string $limit, string $page): void
    {
        $css = self::SHEETS.'section {'.$limit.'} div {page:Cover;'.self::BORDER.'}';
        foreach (['<div></div>', '<aside><div></div></aside>'] as $block) {
            $this->assertPage($page, '<style>'.$css.'</style><section>'.$block.'</section>A');
        }
    }

    #[TestWith(['height:1px', 'padding-top:1px'])]
    #[TestWith(['max-height:1px', 'border-bottom:solid 1px'])]
    #[TestWith(['max-height:1px', 'height:100%;padding-bottom:1px'])]
    #[TestWith(['height:2px', 'max-height:1px;box-sizing:border-box;padding-top:1px'])]
    public function testInsetsAndLimitsOnDifferentAncestorsCanLeaveNoSpace(string $outer, string $inner): void
    {
        $css = self::SHEETS.'main {'.$outer.'} section {'.$inner.'} div {page:Cover;'.self::BORDER.'}';
        $this->assertPage('', '<style>'.$css.'</style><main><section><div></div></section></main>A');
    }

    #[TestWith(['height:100%', ''])]
    #[TestWith(['min-height:100%', ''])]
    #[TestWith(['height:2px;max-height:100%', ''])]
    #[TestWith(['height:100%;box-sizing:border-box', 'Cover'])]
    #[TestWith(['min-height:100%;box-sizing:border-box', 'Cover'])]
    public function testBorderBoxSizingDeterminesWhetherTheChildFits(string $size, string $page): void
    {
        $css = self::SHEETS.'section {height:12px;box-sizing:border-box;padding-top:10vw}'
            .'div {page:Cover;'.$size.';'.self::BORDER.'}';
        $this->assertPage($page, '<style>'.$css.'</style><section><div></div></section>A');
    }

    #[TestWith(['A', 'Cover'])]
    #[TestWith(['<span>A</span>', 'Cover'])]
    #[TestWith(['<p style="height:1px"></p>', 'Cover'])]
    #[TestWith(['<span></span>A', 'Cover'])]
    #[TestWith(['<span></span>', ''])]
    #[TestWith(['<em><span> </span></em>', ''])]
    #[TestWith(['<p style="height:0"></p>', ''])]
    #[TestWith(['<p hidden>A</p>', ''])]
    public function testTheBottomInsetBelongsToTheLastRow(string $following, string $page): void
    {
        $css = self::SHEETS.'section {padding-bottom:20px} div {page:Cover;'.self::BORDER.'}';
        $this->assertPage($page, '<style>'.$css.'</style><section><div></div>'.$following.'</section>A');
    }

    #[TestWith(['', 'margin-top:5px', 'margin-top:6px', 15, ''])]
    #[TestWith(['', 'margin-top:5px', 'margin-top:6px', 14, 'Cover'])]
    #[TestWith(['', 'display:flow-root;margin-top:5px', 'margin-top:6px', 14, ''])]
    #[TestWith(['height:10px', 'margin-bottom:5px', '', 6, ''])]
    #[TestWith(['height:10px', 'margin-bottom:5px', '', 5, 'Cover'])]
    #[TestWith(['max-height:10px', 'margin-bottom:5px', '', 10, 'Cover'])]
    #[TestWith(['max-height:10px;display:flow-root', 'margin-bottom:5px', '', 10, ''])]
    public function testOnlyUncollapsedMarginsTakeUpExtraSpace(
        string $outer, string $inner, string $child, int $width, string $page,
    ): void {
        $border = 'calc('.(12 * $width).'px - '.(10 * $width).'vw)';
        $css = self::SHEETS.'main {'.$outer.'} section {'.$inner.'} div {page:Cover;border-top:solid '.$border.';'.$child.'}';
        $this->assertPage($page, '<style>'.$css.'</style><main><section><div></div></section></main>');
    }

    #[TestWith(['margin-top:20px', 'margin-top:19px'])]
    #[TestWith(['margin-top:1lh;line-height:20px', 'margin-top:1lh;line-height:19px'])]
    public function testTheSecondSiblingCanFitWithASmallerMargin(string $first, string $second): void
    {
        $css = self::SHEETS.'div {page:Cover;'.self::BORDER.'}';
        $html = '<style>'.$css.'</style><div style="'.$first.'"></div><div style="'.$second.'"></div>';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not fit in the printable area');
        Flow::read($html, new Paper());
    }

    #[TestWith(['', 'calc(30vw)', 'does not fit'])]
    #[TestWith(['height:0', 'calc(10vw)', 'fixed height'])]
    #[TestWith(['max-height:0', 'calc(10vw)', 'maximum height'])]
    public function testARequiredRowKeepsTheLayoutError(string $limit, string $width, string $message): void
    {
        $css = self::SHEETS.'section {'.$limit.'} div {page:Cover;border-top:solid '.$width.'}';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Pdf::html('<style>'.$css.'</style><section><div></div></section>A');
    }

    private function assertPage(string $page, string $html): void
    {
        self::assertSame($page, Flow::read($html, new Paper())->firstPageName);
        $pdf = Pdf::html($html);
        if ($page === '') {
            self::assertSame(Pdf::html(str_replace('page:Cover;', '', $html))->output(), $pdf->output());
        } else {
            self::assertEquals(new Paper(110, 20, 0), $pdf->papers[0]);
        }
    }
}
