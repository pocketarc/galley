<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\MediaMatch;
use PocketArc\Galley\Font;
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

    #[TestWith(['prefers-color-scheme', 10, ['(prefers-color-scheme: light)', '(prefers-color-scheme)']])]
    #[TestWith(['prefers-contrast', 15, ['(prefers-contrast: no-preference)']])]
    #[TestWith(['prefers-reduced-motion', 9, ['(prefers-reduced-motion: no-preference)']])]
    #[TestWith(['prefers-reduced-transparency', 9, ['(prefers-reduced-transparency: no-preference)']])]
    #[TestWith(['prefers-reduced-data', 9, ['(prefers-reduced-data: no-preference)']])]
    #[TestWith(['forced-colors', 9, ['(forced-colors: none)']])]
    #[TestWith(['inverted-colors', 8, ['(inverted-colors: none)']])]
    #[TestWith(['scripting', 7, ['(scripting: none)']])]
    #[TestWith(['dynamic-range', 12, [
        '(dynamic-range)', '(dynamic-range: standard)', '(video-dynamic-range)', '(video-dynamic-range: standard)',
    ]])]
    public function testUpstreamDiscreteQueries(string $feature, int $count, array $matching): void
    {
        $html = file_get_contents(dirname(self::WPT).'/'.$feature.'.html');
        self::assertIsString($html);
        preg_match_all('/query_should_be_(known|unknown)\("([^"]+)"\)/', $html, $queries, PREG_SET_ORDER);
        self::assertCount($count, $queries);
        foreach ($queries as [, $expected, $query]) {
            if ($expected === 'unknown') {
                try {
                    MediaMatch::evaluate($query, new Paper());
                    self::fail($query);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString('Unsupported CSS media query:', $error->getMessage());
                }
                continue;
            }
            $this->assertOutputMatches($query, in_array($query, $matching, true));
        }
    }

    #[TestWith(['print and (PREFERS-COLOR-SCHEME: Light) and (not (forced-colors))', true])]
    #[TestWith(['(prefers-color-scheme: dark) or (prefers-contrast) or (inverted-colors)', false])]
    #[TestWith(['not (prefers-reduced-motion: reduce)', true])]
    #[TestWith(['(prefers-reduced-transparency: reduce), (prefers-reduced-data: reduce)', false])]
    #[TestWith(['screen and (prefers-color-scheme: light), print and (prefers-contrast: custom)', false])]
    #[TestWith(['(prefers-reduced-motion: no-preference) and (prefers-reduced-data: no-preference)', true])]
    public function testPreferenceQueriesUsePrintDefaults(string $query, bool $matches): void
    {
        $this->assertOutputMatches($query, $matches);
    }

    #[TestWith(['min-prefers-contrast: more'])]
    #[TestWith(['prefers-color-scheme = light'])]
    #[TestWith(['reduce < prefers-reduced-data'])]
    #[TestWith(['max-inverted-colors: none'])]
    #[TestWith(['forced-colors: auto'])]
    #[TestWith(['prefers-reduced-motion: no/**/-preference'])]
    public function testPreferenceQueriesRejectRangesAndUnknownValues(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media print, screen and ('.$expression.') {}</style>X');
    }

    public function testPreferenceQueriesRespectPageSizeRestrictions(): void
    {
        $input = '<style media="(prefers-color-scheme: light)">@media (width: 480px) {'
            .'@page {size: 2in; margin: 12px} }</style>X';
        self::assertEquals(new Paper(480, 288, 12), Pdf::html($input, new Paper(480, 288, 48))->paper);
    }

    public function testPrintPreferencesMatchTheReference(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-preferences-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/media-preferences-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $pdf = Pdf::html($html);
        self::assertEquals([new Paper(288, 144, 24)], $pdf->papers);
        self::assertSame(Pdf::html($reference)->output(), $pdf->output());
    }

    public function testAnInactivePreferenceStillValidatesDeclarations(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported CSS declaration: display:grid.');
        Pdf::html('<style>@media (prefers-color-scheme: dark){p{display:grid}}</style><p>X</p>');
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
    #[TestWith(['(video-color-gamut) and (VIDEO-COLOR-GAMUT: sRGB)', true])]
    #[TestWith(['(video-color-gamut: p3) or (video-color-gamut: rec2020)', false])]
    #[TestWith(['print and (DYNAMIC-RANGE: Standard) and (not (video-dynamic-range: high))', true])]
    #[TestWith(['(video-dynamic-range: high) or (dynamic-range: high)', false])]
    #[TestWith(['(dynamic-range) and (video-dynamic-range) and (color-gamut: srgb)', true])]
    #[TestWith(['(color) and (color:8) and (min-color:08) and (max-color:+8)', true])]
    #[TestWith(['(color:calc(.8e1)) and (grid:calc(4e-1))', true])]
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

    #[TestWith(['resolution', true])]
    #[TestWith(['sign-function-001', true])]
    #[TestWith(['sign-function-002', true])]
    #[TestWith(['sign-function-003', true])]
    #[TestWith(['sign-function-004', true])]
    #[TestWith(['sign-function-005', true])]
    #[TestWith(['sign-function-006', false])]
    public function testUpstreamMediaCalculations(string $case, bool $matches): void
    {
        $html = file_get_contents(dirname(self::WPT).'/mq-calc-'.$case.'.html');
        self::assertIsString($html);
        self::assertSame(1, preg_match('/@media\s+(?:screen and )?([^{]+)\{/', $html, $match));
        $query = trim($match[1]);
        $paper = new Paper(480, 288, 48);
        $rule = '@page {margin:1px}';
        foreach (['<style>@media '.$query.' {'.$rule.'}</style>', '<style media="'.$query.'">'.$rule.'</style>'] as $style) {
            self::assertSame($matches ? 1 : 48, Pdf::html($style.'X', $paper)->paper->marginPx, $query);
        }
    }

    #[TestWith(['(color: calc(15 / 2))', true])]
    #[TestWith(['(color: calc(8.5))', false])]
    #[TestWith(['(min-color: calc(8.4999999999999999))', true])]
    #[TestWith(['(max-color: calc(7.4999999999999999))', false])]
    #[TestWith(['(min(9, 7) < color <= max(6, 7.5))', true])]
    #[TestWith(['(color-index: calc(-.5)) and (monochrome: calc(.49))', true])]
    #[TestWith(['(monochrome > calc(-.5000000000000001))', true])]
    #[TestWith(['(grid: calc(-2)) and (grid: calc(.499))', true])]
    #[TestWith(['(grid: calc(.5)) or (grid: calc(2))', false])]
    #[TestWith(['(resolution: calc(6x / 2))', false])]
    #[TestWith(['(min-resolution: calc(6x / 2))', true])]
    #[TestWith(['(max-resolution: min(1dppx, 200dpi))', false])]
    #[TestWith(['(calc(1x * 2) < resolution <= infinite)', true])]
    #[TestWith(['(resolution > clamp(1dpi, 0dpcm, 1dppx))', true])]
    #[TestWith(['(resolution > calc(2 * (1x + 96dpi) / 4))', true])]
    #[TestWith(['(resolution > round(up, 2x, 3dpi))', true])]
    #[TestWith(['(resolution > calc(1000000dpi))', true])]
    #[TestWith(['(resolution > abs(-1dpcm))', true])]
    #[TestWith(['(resolution > calc(96dpi * sign(1kHz - 1Hz)))', true])]
    #[TestWith(['(color: calc(7 + sign(1rad)))', true])]
    #[TestWith(['(grid: sign(1s - 999ms))', false])]
    #[TestWith(['(color: calc(8 + sign(16px - 1rem)))', true])]
    #[TestWith(['(grid: sign(1px / 3 - .3333333333333333px))', false])]
    public function testCalculatedPrintCapabilities(string $query, bool $matches): void
    {
        $this->assertOutputMatches($query, $matches);
    }

    public function testCalculatedCapabilitiesCanSetThePageSize(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-math-print.html');
        $reference = file_get_contents(__DIR__.'/../proof/fixtures/media-math-ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        $paper = new Paper(480, 288, 48);
        $pdf = Pdf::html($html, $paper);
        self::assertEquals([new Paper(264, 144, 0, 24, 36, 24, 36)], $pdf->papers);
        self::assertSame(Pdf::html($reference, $paper)->output(), $pdf->output());
    }

    public function testCalculatedSignsUseTheInitialFont(): void
    {
        $html = '<style>html {font:40px/50px Helvetica}'
            .'@media (color:calc(7 + sign(9px - 1ch))) and (grid:sign(1rlh - 20px)) { @page {margin:1px} }</style>X';
        $paper = new Paper(480, 288, 48);
        self::assertSame(48, Pdf::html($html, $paper)->paper->marginPx);
        self::assertSame(1, Pdf::html($html, $paper, Font::TimesRoman)->paper->marginPx);
    }

    #[TestWith(['1e0x - 9.6E1dpi'])]
    #[TestWith(['1x - 96dpi'])]
    #[TestWith(['50dpcm - 127dpi'])]
    #[TestWith(['2.54dppx - 96dpcm'])]
    #[TestWith(['(1dppx + 1x) * .5 - 96dpi'])]
    #[TestWith(['round(1.51x, 96dpi) - 2x'])]
    #[TestWith(['abs(-1dppx) - max(95dpi, 1x)'])]
    #[TestWith(['mod(-1dpi, 1x) - 95dpi'])]
    #[TestWith(['rem(-1dpi, 1x) + 1dpi'])]
    public function testMixedResolutionUnitsCancelExactly(string $calculation): void
    {
        $this->assertOutputMatches('(monochrome:sign('.$calculation.'))', true);
        $this->assertOutputMatches('(monochrome:sign('.$calculation.' + .001dpi))', false);
    }

    #[TestWith(['grid: calc(1px)'])]
    #[TestWith(['color: calc(8%)'])]
    #[TestWith(['color-index: sign(0%)'])]
    #[TestWith(['monochrome: sign(1vvw)'])]
    #[TestWith(['aspect-ratio: calc(1x)'])]
    #[TestWith(['height: calc(1dpcm)'])]
    #[TestWith(['resolution: sign(1x)'])]
    #[TestWith(['resolution: calc(1s)'])]
    #[TestWith(['resolution: abs(-1hz)'])]
    #[TestWith(['resolution: calc(0deg)'])]
    #[TestWith(['resolution: min(1rad, 2rad)'])]
    #[TestWith(['color: calc(8s)'])]
    #[TestWith(['aspect-ratio: calc(1deg)'])]
    #[TestWith(['width: calc(1khz)'])]
    #[TestWith(['resolution: calc(1x + 1px)'])]
    #[TestWith(['resolution: calc(1 + 1x)'])]
    #[TestWith(['resolution: calc(1x + 1)'])]
    #[TestWith(['resolution: calc(1px * (1x))'])]
    #[TestWith(['resolution: calc((1x) * 1dpi)'])]
    #[TestWith(['resolution: calc(1 / (1dpi))'])]
    #[TestWith(['resolution: calc(1x / sign(1em - 16px))'])]
    #[TestWith(['resolution: min(2x, 1px)'])]
    #[TestWith(['resolution: max(2, 1dpi)'])]
    #[TestWith(['resolution: round(1x)'])]
    #[TestWith(['resolution: round(1x, 2)'])]
    #[TestWith(['resolution: rem(1x, 0dpi)'])]
    #[TestWith(['resolution: mod(1x, 2x, 3x)'])]
    #[TestWith(['resolution: calc(infinite)'])]
    public function testInvalidCapabilityCalculationsFailAfterAMatch(string $expression): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="print, screen and ('.$expression.')"></style>X');
    }

    #[TestWith(['width: calc(1dpi)'])]
    #[TestWith(['width: calc(1px * max(1x, 1dpi))'])]
    #[TestWith(['height: abs(-1s)'])]
    #[TestWith(['font-style: oblique calc(1dpi)'])]
    #[TestWith(['font-style: oblique calc(1s)'])]
    #[TestWith(['font-weight: calc(700hz)'])]
    #[TestWith(['line-height: sign(17px - 1em)'])]
    public function testLayoutRejectsUnitsThatRemainAfterCalculation(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="'.$declaration.'">X</p>');
    }

    public function testResolutionCalculationsRespectTheParserLimits(): void
    {
        $terms = implode(' + ', array_fill(0, 30, '1dpi'));
        $this->assertOutputMatches("(resolution > calc({$terms} + sign(1px) * 1dpi))", true);
        $this->expectException(InvalidArgumentException::class);
        MediaMatch::evaluate("(resolution > calc({$terms} + sign(1px) * 1dpi + 1dpi))", new Paper());
    }

    #[TestWith(['(width: calc(5in * sign(1001ms - 1s)))'])]
    #[TestWith(['(aspect-ratio: calc(4 + sign(.25turn)) / 3)'])]
    #[TestWith(['(aspect-ratio: calc(sign(17px - 1em) * 5) / 3) and (width = calc(sign(1x) * 5in))'])]
    public function testCalculatedSignsKeepTheSizeRestriction(string $query): void
    {
        $paper = new Paper(480, 288, 48);
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($query, $paper));
        $input = '<style media="'.$query.'">@page {size: 4in; margin: 1px}</style>X';
        self::assertEquals(new Paper(480, 288, 1), Pdf::html($input, $paper)->paper);
    }

    #[TestWith(['<style media="(resolution > calc(1x/**/+ 3dpi))"></style>'])]
    #[TestWith(['<style>@media (grid:calc(1 -/**/1)) {}</style>'])]
    public function testCalculatedCapabilitiesPreserveOperatorSpacing(string $style): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html($style.'X');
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
    #[TestWith(['resolution: calc(6x / 2dpi)'])]
    #[TestWith(['infinite < resolution < 100'])]
    #[TestWith(['color-gamut: rgb'])]
    #[TestWith(['video-color-gamut: rgb'])]
    #[TestWith(['video-color-gamut: display-p3'])]
    #[TestWith(['dynamic-range: hdr'])]
    #[TestWith(['min-dynamic-range: high'])]
    #[TestWith(['max-video-color-gamut: p3'])]
    #[TestWith(['video-dynamic-range = standard'])]
    #[TestWith(['standard < dynamic-range'])]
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
