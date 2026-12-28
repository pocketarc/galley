<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Html\Markup;
use PocketArc\Galley\Layout\BorderSide;
use PocketArc\Galley\Layout\Clip;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class OverflowClipMarginTest extends PaginationTestCase
{
    private const string SHEET = '@page {size:160px 120px;margin:10px}';

    #[TestWith(['overflow-clip-margin.html', 29, 23, false])]
    #[TestWith(['overflow-clip-margin.html', 29, 23, true])]
    #[TestWith(['overflow-clip-margin-computed.html', 25, 25, false])]
    #[TestWith(['overflow-clip-margin-computed.html', 25, 25, true])]
    public function testUpstreamClipMarginValues(string $file, int $total, int $accepted, bool $variable): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-overflow/parsing/'.$file);
        self::assertIsString($html);
        preg_match_all('/test_(valid|invalid|computed)_value\("overflow-clip-margin", ["\']([^"\']+)["\']'
            .'(?:, ["\']([^"\']+)["\'])?\);/', $html, $cases, PREG_SET_ORDER);
        self::assertCount($total, $cases);
        $checked = 0;
        foreach ($cases as $case) {
            [, $kind, $value] = $case;
            $css = $variable ? '--cut:'.$value.';overflow-clip-margin:var(--cut)' : 'overflow-clip-margin:'.$value;
            $document = Markup::parse('<p style="'.$css.'">A</p>');
            $p = $document->querySelector('p');
            self::assertNotNull($p);
            $paper = new Paper();
            $unsupported = $kind === 'invalid';
            try {
                $style = (new Stylesheet($document, $paper))->properties($p, $paper);
            } catch (InvalidArgumentException $error) {
                self::assertTrue($unsupported, $value);
                self::assertStringContainsString('Unsupported CSS declaration', $error->getMessage());
                continue;
            }
            self::assertFalse($unsupported, $value);
            [$edge, $distance] = $style['overflow-clip-margin'];
            $canonical = $edge === 'padding-box' ? $distance.'px' : $edge.($distance === 0 ? '' : ' '.$distance.'px');
            $expected = $case[3] ?? $value;
            // The parsing examples contain the serialized declaration. Galley reports the computed offset in pixels.
            if ($kind === 'valid') {
                $expected = match ($expected) {
                    'calc(50px)' => '50px',
                    'calc(-50px)' => '-50px',
                    'calc(0px)' => '0px',
                    'calc(0.5em - 100px)' => '-92px',
                    'border-box calc(0.5em - 100px)' => 'border-box -92px',
                    default => $expected,
                };
            }
            self::assertSame($expected, $canonical, $value);
            ++$checked;
        }
        self::assertSame($accepted, $checked);
    }

    public function testVariablesClipTheSelectedAxes(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/overflow-variables-print.html');
        self::assertIsString($html);
        [$items] = $this->pages($html, '', '');
        self::assertEquals([
            new Rectangle('add8e6', 12, 12, 136, 40),
            new Rectangle('000080', 18, 12, 124, 40),
            new Rectangle('add8e6', 12, 52, 136, 40),
            new Rectangle('000080', 12, 58, 136, 28),
            new Rectangle('add8e6', 12, 92, 136, 40),
            new Rectangle('000080', 20, 100, 120, 24),
        ], $items);
    }

    #[TestWith(['overflow:var(--both)!important;overflow-inline:visible;overflow-y:visible', [10, 10, 150, 30]])]
    #[TestWith(['overflow-inline:var(--both)!important;overflow:var(--missing,visible)', [10, 0, 150, 120]])]
    #[TestWith(['overflow:var(--both) visible;overflow-block:var(--both)', [10, 10, 150, 30]])]
    #[TestWith(['overflow:var(--both);overflow-x:var(--missing)', [0, 10, 160, 30]])]
    #[TestWith(['overflow:var(--both);overflow-y:var(--missing,visible)', [10, 0, 150, 120]])]
    #[TestWith(['overflow:var(--bad);overflow:var(--both)', [10, 10, 150, 30]])]
    public function testVariablesRespectOverflowPriorityAndLogicalAxes(string $properties, array $expected): void
    {
        $css = 'p {--both:clip;--bad:invalid;'.$properties.'}';
        [[$line]] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $line->clip);
    }

    #[TestWith(['var(--missing)'])]
    #[TestWith(['var(--cycle)'])]
    #[TestWith(['initial'])]
    #[TestWith(['unset'])]
    public function testMissingVariablesRestoreOverflowDefaults(string $value): void
    {
        $css = 'p {--cycle:var(--cycle);overflow:clip;overflow-clip-margin:8px;overflow-clip-margin:'.$value.'}'
            .'p + p {overflow:'.$value.'}';
        [[$first, $second]] = $this->pages('<p>A</p><p>B</p>', $css, self::SHEET);
        self::assertEquals(new Clip(10, 10, 150, 30), $first->clip);
        self::assertNull($second->clip);
    }

    public function testClipMarginsUseTheFontSizeOfEachBlock(): void
    {
        $css = 'div {--inset:-.5em} p {overflow-inline:var(--mode,clip);overflow-clip-margin:padding-box var(--inset)}'
            .'p + p {font-size:20px}';
        [[$first, $second]] = $this->pages('<div><p>A</p><p>B</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(18, 0, 142, 120), $first->clip);
        self::assertEquals(new Clip(20, 0, 140, 120), $second->clip);
    }

    public function testOverflowVariablesApplyToGeneratedBlocks(): void
    {
        $css = 'p {--mode:clip;--gap:-2px} p::before {display:block;content:"A";'
            .'overflow-block:var(--mode);overflow-clip-margin:var(--gap)}';
        [[$prefix, $line]] = $this->pages('<p>B</p>', $css, self::SHEET);
        self::assertSame('A', $prefix->text);
        self::assertEquals(new Clip(0, 12, 160, 28), $prefix->clip);
        self::assertNull($line->clip);
    }

    #[TestWith(['p {overflow-inline:var(--mode,clip visible)}'])]
    #[TestWith(['p {--cut:2;overflow-clip-margin:var(--cut)px}'])]
    #[TestWith(['p {overflow-clip-margin:var(--cut,10%)}'])]
    #[TestWith(['span {overflow:var(--mode,clip)}'])]
    #[TestWith(['body {overflow-clip-margin:var(--cut,2px)}'])]
    #[TestWith(['@page {overflow:var(--mode,clip)}'])]
    #[TestWith(['@page {@top-left {content:"A";overflow:var(--mode,clip)}}'])]
    public function testInvalidOverflowValuesStillFailAfterSubstitution(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>A</span></p>');
    }

    #[TestWith(['content-box', [16, 16, 144, 36]])]
    #[TestWith(['padding-box', [12, 12, 148, 40]])]
    #[TestWith(['border-box', [10, 10, 150, 42]])]
    #[TestWith(['content-box 3px', [13, 13, 147, 39]])]
    #[TestWith(['3px content-box', [13, 13, 147, 39]])]
    #[TestWith(['-4px padding-box', [16, 16, 144, 36]])]
    #[TestWith(['border-box -2px', [12, 12, 148, 40]])]
    #[TestWith(['+.25em', [8, 8, 152, 44]])]
    #[TestWith(['-0.2lh', [16, 16, 144, 36]])]
    #[TestWith(['10in', [0, 0, 160, 120]])]
    #[TestWith(['0', [12, 12, 148, 40]])]
    #[TestWith(['clamp(2px, .25em, 3px) content-box', [13, 13, 147, 39]])]
    #[TestWith(['border-box max(-2px, -.25lh)', [12, 12, 148, 40]])]
    #[TestWith(['min(6px, max(1px, .25em))', [8, 8, 152, 44]])]
    #[TestWith(['calc(1em / 4 - 1px) content-box', [13, 13, 147, 39]])]
    #[TestWith(['border-box/**/CALC(2px - 1em/4)', [12, 12, 148, 40]])]
    #[TestWith(['calc(1em - 16px)', [12, 12, 148, 40]])]
    #[TestWith(['BORDER-BOX!important;overflow-clip-margin:content-box', [10, 10, 150, 42]])]
    public function testClipMarginUsesTheSelectedEdge(string $value, array $expected): void
    {
        $css = 'p {padding:4px;border:2px solid;overflow:clip;overflow-clip-margin:'.$value.'}';
        $pages = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $pages[0][4]->clip);
        self::assertSame([[['A', 16, 30]]], $this->lines($pages));
    }

    public function testCalculatedInsetsMatchTheVisibleRectangles(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/calculated-clip-print.html');
        self::assertIsString($html);
        [$items] = $this->pages($html, '', '');
        $line = array_pop($items);
        self::assertSame('Order 17', $line->text);
        self::assertEquals(new Clip(6, 106, 174, 139), $line->clip);
        self::assertEquals([
            new Rectangle('add8e6', 10, 10, 160, 40),
            new Rectangle('ffd700', 16, 16, 148, 28),
            new Rectangle('000080', 20, 60, 140, 4),
            new Rectangle('000080', 20, 96, 140, 4),
            new Rectangle('ffd700', 20, 64, 140, 32),
        ], $items);
        self::assertStringContainsString('7.50 15.75 72.00 3.00 re f', Pdf::html($html)->output());
    }

    public function testCalculatedMarginsRespectTheOuterClipOnEachPage(): void
    {
        $rules = '@page {size:140px 85px;margin:10px}@page:first {size:120px 60px}';
        $css = 'div {overflow:clip;overflow-clip-margin:calc(5vw - 0.5em)}'
            .'p {overflow:clip;overflow-clip-margin:calc(2em + 4px)}';
        $pages = $this->pages('<div><p>A<br>B<br>C<br>D</p></div>', $css, $rules);
        self::assertCount(2, $pages);
        self::assertEquals([new Clip(13, 13, 107, 47), new Clip(13, 13, 107, 47)], array_column($pages[0], 'clip'));
        self::assertEquals([new Clip(13, 13, 127, 47), new Clip(13, 13, 127, 47)], array_column($pages[1], 'clip'));
    }

    #[TestWith(['min(0%, 2px)'])]
    #[TestWith(['border-box max(-1px, 10%)'])]
    #[TestWith(['min(2px, 3px)clamp(1px, 4px, 5px)'])]
    #[TestWith(['calc(0% + 2px)'])]
    #[TestWith(['calc(2 * 10%) content-box'])]
    #[TestWith(['calc(2px +/**/1px)'])]
    #[TestWith(['calc(2px/**/+ 1px)'])]
    #[TestWith(['content-box calc(1em + 3px) padding-box'])]
    #[TestWith(['calc(2px) calc(1px)'])]
    #[TestWith(['calc(2px)border-box'])]
    #[TestWith(['calc(2 + 3)'])]
    #[TestWith(['calc(1px / 0)'])]
    public function testInvalidCalculationsFailInInactiveRules(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p {overflow-clip-margin:'.$value.'}</style>X');
    }

    public function testNestedClipsCannotExpandTheOuterLimit(): void
    {
        $css = 'div {overflow:clip;overflow-clip-margin:-4px}p {overflow:clip;overflow-clip-margin:5px}';
        [[$line]] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(14, 14, 146, 26), $line->clip);
    }

    public function testClipMarginDoesNotInherit(): void
    {
        $css = 'div {overflow:clip;overflow-clip-margin:5px}p {overflow:clip}';
        [[$line]] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(10, 10, 150, 30), $line->clip);
    }

    #[TestWith(['visible clip', [0, 6, 160, 34]])]
    #[TestWith(['clip visible', [6, 0, 154, 120]])]
    public function testOffsetsApplyOnlyOnClippedAxes(string $overflow, array $expected): void
    {
        $css = 'p {overflow:'.$overflow.';overflow-clip-margin:4px}';
        [[$line]] = $this->pages('<p>A</p>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $line->clip);
    }

    public function testClipMarginLeavesVisibleOverflowAlone(): void
    {
        self::assertSame(Pdf::html('<p>A</p>')->output(), Pdf::html('<p style="overflow-clip-margin:-2px">A</p>')->output());
    }

    public function testClipMarginsFollowPageFragments(): void
    {
        $rules = '@page {size:120px 66px;margin:10px}@page :left {margin-left:14px;margin-right:6px}';
        $css = 'div {border:2px solid;overflow:clip;overflow-clip-margin:content-box 3px}';
        $pages = $this->pages('<div>A<br>B<br>C<br>D</div>', $css, $rules);
        self::assertCount(2, $pages);
        self::assertEquals(new Clip(9, 9, 111, 55), $pages[0][3]->clip);
        self::assertEquals(new Clip(13, 7, 115, 53), $pages[1][3]->clip);
    }

    public function testViewportUnitsKeepTheFirstSheetBasis(): void
    {
        $rules = '@page {size:140px 60px;margin:10px}@page :first {size:120px 60px}';
        $css = 'div {overflow:clip;overflow-clip-margin:5vw}';
        $pages = $this->pages('<div>A<br>B<br>C</div>', $css, $rules);
        self::assertEquals(new Clip(5, 5, 115, 55), $pages[0][0]->clip);
        self::assertEquals(new Clip(5, 5, 135, 35), $pages[1][0]->clip);
    }

    public function testChildBackgroundsAndBordersRespectTheAncestorClip(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/clip-margin-print.html');
        self::assertIsString($html);
        [$shapes] = $this->pages($html, '', '');
        $footer = array_pop($shapes);
        self::assertEquals(new Clip(14, 124, 54, 136), $footer->clip);
        $line = array_pop($shapes);
        self::assertSame('Example', $line->text);
        self::assertSame($line->clip->top, $line->clip->bottom);
        self::assertEquals([
            new Rectangle('add8e6', 10, 10, 160, 40),
            new Rectangle('ffd700', 16, 16, 148, 28),
            new Rectangle('000080', 18, 60, 144, 4),
            new Rectangle('000080', 18, 96, 144, 4),
            new Rectangle('ffd700', 18, 64, 144, 32),
        ], $shapes);
        $css = 'div {overflow:clip;overflow-clip-margin:-2px}p {border:4px solid red;border-top-color:blue}';
        [$items] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertInstanceOf(BorderSide::class, $items[2]);
        self::assertSame(12, $items[2]->bounds->leftPx);
        self::assertSame(2, $items[2]->bounds->widthPx);
    }

    public function testAnInsetCanHideAllInkWithoutRemovingText(): void
    {
        $css = 'div {overflow:clip;overflow-clip-margin:-20px} p {background:gold}';
        $html = '<div><p>A</p></div>B';
        [[$a, $b]] = $this->pages($html, $css, self::SHEET);
        self::assertSame($a->clip->top, $a->clip->bottom);
        self::assertNull($b->clip);
        $this->assertPdfPages(self::SHEET.$css, $html, ['AB']);
        $pdf = Pdf::html('<style>'.self::SHEET.$css.'</style>'.$html)->output();
        self::assertStringContainsString("-2 -2 1 1 re W n\nBT", $pdf);
    }

    #[TestWith(['div {overflow-clip-margin:1px 2px}'])]
    #[TestWith(['div {overflow-clip-margin:5%}'])]
    #[TestWith(['div {overflow-clip-margin:border-box content-box}'])]
    #[TestWith(['div {overflow-clip-margin:content-box 1px border-box}'])]
    #[TestWith(['div {overflow-clip-margin:.1px}'])]
    #[TestWith(['div {overflow-clip-margin:auto}'])]
    #[TestWith(['span {overflow-clip-margin:1px}'])]
    #[TestWith(['body {overflow-clip-margin:1px}'])]
    #[TestWith(['@page {overflow-clip-margin:1px}'])]
    public function testInvalidClipMargins(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><div><span>A</span></div>');
    }

    #[TestWith(['-.2em', [14, 14, 146, 34]])]
    #[TestWith(['content-box calc(1px - .25em)', [18, 18, 142, 30]])]
    #[TestWith(['padding-box -5vw', [17, 17, 143, 31]])]
    public function testInheritedClipMarginUsesParentFontSizeAndChildBox(string $value, array $expected): void
    {
        $css = 'section{font-size:20px;overflow-clip-margin:'.$value.'}div{overflow-clip-margin:inherit}'
            .'p{font:10px/20px Courier;padding:4px;overflow:clip;overflow-clip-margin:var(--cut,inherit)}';
        [[$line]] = $this->pages('<section><div><p>A</p></div></section>', $css, self::SHEET);
        self::assertEquals(new Clip(...$expected), $line->clip);
    }

    public function testScrollContainerLimitsDoNotChangeTheInheritedClipMargin(): void
    {
        $css = 'div{overflow:hidden;overflow-clip-margin:border-box 2px;padding:8px}'
            .'p{overflow:clip;overflow-clip-margin:inherit;border:2px solid}';
        [$page] = $this->pages('<div><p>A</p></div>', $css, self::SHEET);
        self::assertEquals(new Clip(16, 16, 144, 44), $page[4]->clip);
    }
}
