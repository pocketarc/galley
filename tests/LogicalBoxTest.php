<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\ComputedFont;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Font;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\Rectangle;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class LogicalBoxTest extends PaginationTestCase
{
    public function testUpstreamIdSelectorsWinInBothDirections(): void
    {
        $html = $this->upstream('cascading-001');
        $flow = Flow::read($html, new Paper(480, 288, 48), Font::TimesRoman);
        $pages = iterator_to_array(TextLayout::pages($flow));
        self::assertCount(2, $pages);
        $boxes = array_map(static fn (array $page) => array_values(array_filter(
            $page, static fn ($item) => $item instanceof Rectangle,
        )), $pages);
        self::assertEquals([
            [new Rectangle('0000ff', 48, 88, 10, 100)],
            [
                new Rectangle('0000ff', 48, 48, 10, 100),
                new Rectangle('0000ff', 48, 168, 100, 10),
                new Rectangle('0000ff', 48, 198, 100, 10),
            ],
        ], $boxes);
        self::assertSame(
            'Test passes if there are two vertical blue boxes followed by two horizontal blue boxes.',
            implode(' ', array_filter(array_column($pages[0], 'text'))),
        );
    }

    public function testUpstreamInlineSizeLimitsAndDeclarationOrder(): void
    {
        $html = $this->upstream('logicalprops-inline-size');
        self::assertSame(5, preg_match_all('/#(?:block|override)\d+ \{[^}]+\}/', $html, $rules));
        self::assertSame(5, preg_match_all('/id="((?:block|override)\d+)" data-expected-client-width="(\d+)"/',
            $html, $blocks, PREG_SET_ORDER));
        $css = implode("\n", $rules[0]).' div {background:green; height:1px}';
        foreach ($blocks as [, $id, $width]) {
            $pages = $this->pages('<div id="'.$id.'"></div>', $css, '@page {margin:0}');
            self::assertEquals([[new Rectangle('008000', 0, 0, intval($width), 1)]], $pages, $id);
        }
    }

    #[TestWith(['margin', 'valid', 14, 8])]
    #[TestWith(['margin', 'invalid', 7, 0])]
    #[TestWith(['padding', 'valid', 9, 9])]
    #[TestWith(['padding', 'invalid', 17, 0])]
    public function testUpstreamLogicalSpacing(string $property, string $kind, int $count, int $accepted): void
    {
        $html = $this->upstream('parsing/'.$property.'-block-inline-'.$kind);
        preg_match_all('/^test_'.$kind.'_value\("([^"]+)", "([^"]+)"/m', $html, $matches, PREG_SET_ORDER);
        self::assertCount($count, $matches);
        $supported = [
            'margin-block-start:auto' => ['margin-top' => null],
            'margin-block-start:calc(20% + 10px)' => ['margin-top' => 50],
            'margin-block:auto' => ['margin-top' => null, 'margin-bottom' => null],
            'margin-block:auto auto' => ['margin-top' => null, 'margin-bottom' => null],
            'margin-inline-end:calc(2em + 3ex)' => ['margin-right' => 67],
            'margin-inline:calc(2em + 3ex)' => ['margin-left' => 67, 'margin-right' => 67],
            'margin-inline:auto calc(2em + 3ex)' => ['margin-left' => null, 'margin-right' => 67],
            'margin-inline:20%' => ['margin-left' => 40, 'margin-right' => 40],
            'padding-block-start:0' => ['padding-top' => 0],
            'padding-block-start:calc(20% + 10px)' => ['padding-top' => 50],
            'padding-block:10px 20%' => ['padding-top' => 10, 'padding-bottom' => 40],
            'padding-block-end:10px' => ['padding-bottom' => 10],
            'padding-inline-start:20%' => ['padding-left' => 40],
            'padding-block:10px' => ['padding-top' => 10, 'padding-bottom' => 10],
            'padding-inline-end:calc(2em + 2ex)' => ['padding-right' => 58],
            'padding-inline:20% calc(20% + 10px)' => ['padding-left' => 40, 'padding-right' => 50],
            'padding-inline:20%' => ['padding-left' => 40, 'padding-right' => 40],
        ];
        $font = ComputedFont::root(['font-size' => [[], Length::parse('20px')]], Font::TimesRoman);
        $parsed = 0;
        foreach ($matches as [, $name, $value]) {
            $css = $name.':'.$value;
            if ($kind === 'valid' && isset($supported[$css])) {
                $actual = [];
                foreach (Declarations::parse($css) as [$side, $length]) {
                    $actual[$side] = match (true) {
                        $length instanceof LengthSum => $length->pixels($font, $font, 200, null),
                        $length instanceof Length => $length->resolve(percentOf: 200),
                        default => $length,
                    };
                }
                self::assertSame($supported[$css], $actual, $css);
                ++$parsed;
                continue;
            }
            try {
                Declarations::parse($css);
                self::fail($css);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($css, $error->getMessage());
            }
        }
        self::assertSame($accepted, $parsed);
    }

    public function testOneCenteredParagraphRewrapsOnAWiderSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/logical-box-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(200, 24, 0), new Paper(440, 40, 0)], $pdf->papers);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
        self::assertSame([[['0000123456', 48, 18]], [['98765432101234567', 132, 14]]], $this->lines($pages));
        self::assertEquals(new Rectangle('eeeeff', 40, 0, 120, 24), $pages[0][0]);
        self::assertEquals(new Rectangle('eeeeff', 124, 0, 192, 26), $pages[1][0]);
    }

    public function testShorthandsCompeteWithPhysicalSidesIndependently(): void
    {
        $html = '<style>body {inline-size:200px} #total {padding-inline-start:10%; margin-right:10px}'
            .'p {padding:0 5px; margin-inline:auto; padding-bottom:4px !important; background:yellow}'
            .'.amount {width:100px !important; padding-block:2px 8px}</style>'
            .'<p id="total" class="amount" style="inline-size:80px; margin-inline-end:15px; padding-block-end:1px">10</p>';
        $pages = iterator_to_array(TextLayout::pages(Flow::read($html, new Paper(240, 80, 0))));
        self::assertEquals(new Rectangle('ffff00', 60, 0, 125, 26), $pages[0][0]);
        self::assertSame([[['10', 80, 16]]], $this->lines($pages));
    }

    #[TestWith(['padding-inline:15px 25px; padding-left:10px', 'padding:0 25px 0 10px'])]
    #[TestWith(['padding-inline-end:2ch; padding:0 5px', 'padding:0 5px'])]
    #[TestWith(['margin-inline-start:auto; margin-inline-end:5%; inline-size:5ch', 'margin:0 5% 0 auto; width:48px'])]
    #[TestWith(['padding-block-start:4px; padding-block-end:8px', 'padding:4px 0 8px'])]
    #[TestWith(['margin-block-start:auto; margin-block-end:0%; margin-block:0 auto', 'margin:0'])]
    #[TestWith(['margin-block:0 1%', 'margin:0 auto 2px'])]
    #[TestWith(['margin:0 auto 1%; margin-block-start:2%', 'margin:4px 0 2px'])]
    #[TestWith(['block-size:40px; height:auto; min-block-size:24px', 'min-height:24px'])]
    #[TestWith(['height:24px; BLOCK-SIZE:2lh; min-height:50px; min-block-size:0', 'height:40px'])]
    #[TestWith(['min-width:100px; min-inline-size:auto; max-width:100px; max-inline-size:none', 'width:auto'])]
    public function testLaterDeclarationsReplaceOnlyTheSidesTheySet(string $logical, string $physical): void
    {
        $paper = new Paper(200, 60, 0);
        $html = static fn (string $css) => '<p style="background:green;'.$css.'">12345</p><p>End</p>';
        self::assertSame(Pdf::html($html($physical), $paper)->output(), Pdf::html($html($logical), $paper)->output());
    }

    public function testExplicitHorizontalLeftToRightLayoutKeepsTheDefaults(): void
    {
        $css = '<style>html, body, p, span, br {writing-mode:HORIZONTAL-TB; direction:LTR}</style>';
        $body = '<p style="text-align:end">A<span>B</span><br>C</p>';
        self::assertSame(Pdf::html($body)->output(), Pdf::html($css.$body)->output());
    }

    #[TestWith(['html {inline-size:110%}'])]
    #[TestWith(['span {padding-inline:1px}'])]
    #[TestWith(['p {margin-inline:0 auto 0}'])]
    #[TestWith(['p {padding-inline-start:0 1px}'])]
    #[TestWith(['p {padding-block:auto}'])]
    #[TestWith(['p {max-block-size:-1px}'])]
    #[TestWith(['p {block-size:-50%}'])]
    #[TestWith(['p {padding-inline-left:1px}'])]
    #[TestWith(['p {direction:rtl}'])]
    #[TestWith(['@media screen {p {writing-mode:vertical-lr}}'])]
    #[TestWith(['@page {margin-inline:auto -1px}'])]
    #[TestWith(['@page {inline-size:0}'])]
    #[TestWith(['@page {@top-left {padding-block:auto}}'])]
    public function testUnsupportedNamesValuesAndContextsFail(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>'.$css.'</style><p><span>Text</span></p>');
    }

    private function upstream(string $name): string
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-logical/'.$name.'.html');
        self::assertIsString($html);

        return $html;
    }
}
