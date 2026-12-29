<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\MediaMatch;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class MediaFeatureTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/mediaqueries/test_media_queries.html';

    public static function upstreamExpressions(): iterable
    {
        $html = file_get_contents(self::WPT);
        self::assertIsString($html);
        $pattern = '/expression_should_be_(known|unknown)\("((?:min-|max-)?(?:color|monochrome|scan|grid|'
            .'overflow-block|overflow-inline|update|(?:any-)?hover|(?:any-)?pointer)[^"]*)"\)/';
        preg_match_all($pattern, $html, $cases, PREG_SET_ORDER);
        self::assertCount(50, $cases);
        foreach ($cases as [, $expected, $expression]) {
            yield $expression => [$expression, $expected === 'known'];
        }

        foreach (['color' => 6, 'resolution' => 13] as $first => $count) {
            self::assertSame(1, preg_match('/features = \[ ("'.$first.'", [^\]]+) \];(.*?)\}/s', $html, $group));
            $features = json_decode('['.$group[1].']', true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(3, $features);
            preg_match_all('/expression_should_be_(known|unknown)\(feature \+ "([^"()]+)"\)/', $group[2], $examples, PREG_SET_ORDER);
            foreach ($features as $feature) {
                $tested = 0;
                foreach ($examples as [, $expected, $suffix]) {
                    // The pinned WPT suite expects unknown for negative resolutions, which Media Queries Level 4
                    // requires parsers to accept.
                    if ($suffix === ': -3dpi') {
                        continue;
                    }
                    $expression = $feature.str_replace('\t', "\t", $suffix);
                    yield $expression => [$expression, $expected === 'known'];
                    ++$tested;
                }
                self::assertSame($count, $tested);
            }
        }
    }

    #[DataProvider('upstreamExpressions')]
    public function testUpstreamFeatureSyntax(string $expression, bool $known): void
    {
        if (!$known) {
            $this->expectException(InvalidArgumentException::class);
        }
        $pdf = Pdf::html('<style>@media ('.$expression.') { p {color:navy} }</style><p>X</p>');
        self::assertCount(1, $pdf->papers);
    }

    public function testUpstreamColorIndexScanAndGridQueries(): void
    {
        $html = file_get_contents(self::WPT);
        self::assertIsString($html);
        $pattern = '/should_(not_)?apply\("((?:not all and )?\((?:(?:min-|max-)?color-index: \d+'
            .'|scan(?:: [a-z]+)?|grid(?:: [01])?)\))"\);/';
        preg_match_all($pattern, $html, $cases, PREG_SET_ORDER);
        self::assertCount(16, $cases);
        foreach ($cases as [, $not, $query]) {
            $this->assertOutputMatches($query, $not === '');
        }
    }

    #[TestWith(['(overflow-block) and (overflow-block: paged)', true])]
    #[TestWith(['(overflow-block: none) or (overflow-block: scroll)', false])]
    #[TestWith(['(overflow-inline: none) and (not (overflow-inline))', true])]
    #[TestWith(['(overflow-inline: scroll) or (update) or (update: fast) or (update: slow)', false])]
    #[TestWith(['(update: none) and (any-pointer: none) and (pointer: none)', true])]
    #[TestWith(['(pointer) or (pointer: coarse) or (any-pointer: fine) or (any-pointer)', false])]
    #[TestWith(['(hover: none) and (any-hover: none)', true])]
    #[TestWith(['(hover) or (hover: hover) or (any-hover) or (any-hover: hover)', false])]
    #[TestWith(['(scan) or (grid) or (grid:+0001)', false])]
    #[TestWith(['(grid:-00) and (grid: +0)', true])]
    #[TestWith(['(color-gamut) and (COLOR-GAMUT: sRGB)', true])]
    #[TestWith(['(color-gamut: p3) or (color-gamut: rec2020)', false])]
    #[TestWith(['(color) and (color:8) and (min-color:08) and (max-color:+8)', true])]
    #[TestWith(['(color-index) or (monochrome) or (max-color: 7)', false])]
    #[TestWith(['(0 = monochrome) and (color-index: -0) and (min-monochrome: -1)', true])]
    #[TestWith(['(min-color:9) or (monochrome > 0) or (color-index < 0)', false])]
    #[TestWith(['(-1 < color-index < 1) and (0 <= monochrome <= 1) and (9 > color >= 8)', true])]
    #[TestWith(['(resolution) and (resolution: INFINITE) and (min-resolution: infinite)', true])]
    #[TestWith(['(max-resolution: infinite) and (infinite = resolution)', true])]
    #[TestWith(['(1.2e+4DPI < resolution <= infinite) and (resolution > .2dpcm)', true])]
    #[TestWith(['(infinite >= resolution > 2.5dppx) and (resolution >= +3x)', true])]
    #[TestWith(['(resolution > infinite) or (infinite > resolution) or (resolution: 0x)', false])]
    #[TestWith(['(resolution: -3dpi)', false])]
    #[TestWith(['(min-resolution: -3dpi)', true])]
    #[TestWith(['(max-resolution: -3dpi)', false])]
    #[TestWith(['(resolution: 1e999dpi) or (max-resolution: 1e999dpi)', false])]
    #[TestWith(['print and ((color-index) or (color)) and (not (hover))', true])]
    public function testPrintedOutput(string $query, bool $matches): void
    {
        $this->assertOutputMatches($query, $matches);
    }

    public function testVeryLargeNumbersStayFiniteAndKeepTheirSign(): void
    {
        $digits = str_repeat('9', 10000);
        $this->assertOutputMatches("(-{$digits} < color < {$digits})", true);
        $this->assertOutputMatches("(resolution > {$digits}e{$digits}dpi)", true);
        $this->assertOutputMatches("(color-index > -{$digits})", true);
    }

    public function testOnlySizeIndependentQueriesCanChangeTheSize(): void
    {
        $paper = new Paper(480, 288, 0);
        $rule = '@page {size:2in; margin:10px}';
        $query = '(color) and (not (width < 5in))';
        $same = new Paper(480, 288, 10);
        $resized = new Paper(192, 192, 10);
        self::assertEquals($same, Pdf::html('<style media="'.$query.'">'.$rule.'</style>X', $paper)->paper);
        self::assertEquals($same, Pdf::html('<style media="(height)">@media (color) {'.$rule.'}</style>X', $paper)->paper);
        self::assertEquals($same, Pdf::html('<style>@media (color) or (orientation: portrait) {'.$rule.'}</style>X', $paper)->paper);
        self::assertEquals($resized, Pdf::html('<style media="'.$query.', (color)">'.$rule.'</style>X', $paper)->paper);
        self::assertEquals($resized, Pdf::html('<style media="(color), '.$query.'">'.$rule.'</style>X', $paper)->paper);
    }

    public function testPrintedOutputSelectsTheSizeAndStartsANewSheet(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-features-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48));
        $paper = new Paper(384, 288, 0, 24, 24, 24, 36);
        self::assertEquals([$paper, $paper], $pdf->papers);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        self::assertCount(2, $streams[1]);
        foreach (['Order 17', 'Paid'] as $index => $text) {
            $stream = $streams[1][$index];
            self::assertSame(1, substr_count($stream, ' Tj'));
            self::assertStringContainsString('0.000000 0.000000 0.501961 rg', $stream);
            self::assertStringContainsString('27.00 187.50 Tm <'.bin2hex($text).'> Tj', $stream);
        }
    }

    #[TestWith(['color: 1e2'])]
    #[TestWith(['color > 0.5'])]
    #[TestWith(['color-index: 1px'])]
    #[TestWith(['monochrome > + 2'])]
    #[TestWith(['min-resolution'])]
    #[TestWith(['resolution: 0'])]
    #[TestWith(['resolution: 1/**/dpi'])]
    #[TestWith(['resolution: +infinite'])]
    #[TestWith(['resolution: 1.dpcm'])]
    #[TestWith(['resolution: 1dpp'])]
    #[TestWith(['resolution: 1ex'])]
    #[TestWith(['resolution: calc(6x / 2)'])]
    #[TestWith(['infinite < resolution < 100'])]
    #[TestWith(['color-gamut: rgb'])]
    #[TestWith(['grid: 1.0'])]
    #[TestWith(['grid = 0'])]
    #[TestWith(['scan: none'])]
    #[TestWith(['overflow-inline: paged'])]
    #[TestWith(['min-update: slow'])]
    #[TestWith(['any-hover: fine'])]
    #[TestWith(['pointer: hover'])]
    #[TestWith(['hover:'])]
    public function testInvalidQueriesFailEvenWhenAnotherBranchMatches(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media (color) or ('.$expression.') { p {color:navy} }</style><p>X</p>');
    }

    private function assertOutputMatches(string $query, bool $matches): void
    {
        $paper = new Paper(480, 288, 48);
        self::assertSame($matches ? MediaMatch::AnySize : MediaMatch::None, MediaMatch::evaluate($query, $paper), $query);
        $rule = '@page {size: 2in; margin: 0}';
        foreach (['<style>@media '.$query.' {'.$rule.'}</style>', '<style media="'.$query.'">'.$rule.'</style>'] as $style) {
            self::assertEquals($matches ? new Paper(192, 192, 0) : $paper, Pdf::html($style.'X', $paper)->paper, $query);
        }
    }
}
