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

final class MediaConditionTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/mediaqueries/test_media_queries.html';

    public static function upstreamSyntax(): iterable
    {
        $html = file_get_contents(self::WPT);
        self::assertIsString($html);
        preg_match_all('/query_should_(not_)?be_parseable\("([^"]*(?<![a-z])\((?:orientation|width)\)[^"]*)"\);/',
            $html, $cases, PREG_SET_ORDER);
        self::assertCount(18, $cases);
        foreach ($cases as [, $not, $query]) {
            yield $query => [$query, $not === ''];
        }
    }

    #[DataProvider('upstreamSyntax')]
    public function testUpstreamConditionSyntax(string $query, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
        }
        $pdf = Pdf::html('<style>@media '.$query.' { p {color:navy} }</style><p>X</p>');
        self::assertCount(1, $pdf->papers);
    }

    public function testEscapedMediaQueriesMatchTheOriginalQueries(): void
    {
        foreach (self::upstreamSyntax() as [$query, $valid]) {
            if (!$valid) {
                continue;
            }
            $escaped = strtr($query, ['orientation' => '\6f rientation', 'width' => '\77 idth',
                'not' => '\6e ot', 'and' => '\61 nd', 'or' => '\6f r']);
            $format = '<style>@media %s { p { color:navy } }</style><p>X</p>';
            self::assertSame(Pdf::html(sprintf($format, $query))->output(),
                Pdf::html(sprintf($format, $escaped))->output(), $query);
        }
    }

    public function testUpstreamConditionsOnPaper(): void
    {
        $html = file_get_contents(self::WPT);
        self::assertIsString($html);
        self::assertSame(1, preg_match('/testGroup = "\'or\' keyword"(.*?)testGroup = "three-valued logic"/s', $html, $group));
        preg_match_all('/should_(not_)?apply\("([^"]*\))"\);/', $group[1], $cases, PREG_SET_ORDER);
        self::assertCount(12, $cases);
        foreach ($cases as [, $not, $query]) {
            // The WPT iframe has zero height, so `(height)` is false. Paper dimensions must be positive,
            // so `(height = 0)` gives the same result.
            $this->assertMatchesPaper(str_replace('(height)', '(height = 0)', $query), $not === '');
        }
    }

    #[TestWith(['print and not (width < 5in)', true])]
    #[TestWith(['not print and not (width = 5in)', true])]
    #[TestWith(['not screen and (height < 3in)', true])]
    #[TestWith(['not print and ((width) or (height))', false])]
    #[TestWith(['only print and ((width < 5in) or (height = 3in))', true])]
    #[TestWith(['(width < 5in) or (height > 3in) or (aspect-ratio = 5/3)', true])]
    #[TestWith(['(width) and (not (height))', false])]
    #[TestWith(['not ((width) and (height = 0))', true])]
    #[TestWith(['not (not (width))', true])]
    #[TestWith(['((width = 0) or (height = 0)) and (orientation)', false])]
    #[TestWith(['(width = 0) or ((height = 3in) and (orientation: portrait))', false])]
    #[TestWith(['(width = 0) or ((height = 3in) and (orientation: landscape))', true])]
    #[TestWith(['(width)and ((orientation:portrait)or (HEIGHT>0))', true])]
    #[TestWith(['(width<1in)/**/OR/**/((height)AND/**/(NOT/**/(width<5in)))', true])]
    #[TestWith([" ONLY Print\nAND\t( ( width < 5in ) Or\n( NoT ( orientation:portrait ) ) ) ", true])]
    #[TestWith(['screen, not ((width = 0) or (height = 0))', true])]
    #[TestWith(['screen, (width < 4in) or (height < 3in)', false])]
    public function testMatchingConditions(string $query, bool $matches): void
    {
        $this->assertMatchesPaper($query, $matches);
    }

    #[TestWith(['(width = 5in) or (not (height = 3in))'])]
    #[TestWith(['(\77 idth = 5in) \6f r (\6e ot (\68 eight = 3in))'])]
    public function testOnlyAnIndependentMatchCanChangeThePageSize(string $query): void
    {
        $paper = new Paper(480, 288, 48);
        $rule = '@page { size: 4in; margin: 10px }';
        $expected = new Paper(480, 288, 10);
        $resized = new Paper(384, 384, 10);
        self::assertEquals($expected, Pdf::html('<style>@media '.$query.' {'.$rule.'}</style>X', $paper)->paper);
        self::assertEquals($resized, Pdf::html('<style media="'.$query.', print">'.$rule.'</style>X', $paper)->paper);
        self::assertEquals($expected, Pdf::html('<style media="'.$query.'">@media print {'.$rule.'}</style>X', $paper)->paper);
    }

    public function testNestedConditionsApplyTheMarginsAndPrintBothLines(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/media-conditions-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48));
        self::assertEquals([new Paper(480, 288, 24)], $pdf->papers);
        self::assertSame(2, substr_count($pdf->output(), '0.000000 0.000000 0.501961 rg'));
        self::assertStringContainsString('18.00 187.50 Tm <'.bin2hex('Order 17').'> Tj', $pdf->output());
        self::assertStringContainsString('54.00 172.50 Tm <'.bin2hex('Paid').'> Tj', $pdf->output());
    }

    public function testDeepAndWideConditions(): void
    {
        $paper = new Paper(480, 288, 0);
        $nested = str_repeat('(not ', 10000).'(width)'.str_repeat(')', 10000);
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($nested, $paper));
        self::assertSame(MediaMatch::None, MediaMatch::evaluate('not '.$nested, $paper));
        $wide = str_repeat('(width < 1in) or ', 10000).'(height)';
        self::assertSame(MediaMatch::BySize, MediaMatch::evaluate($wide, $paper));
        $this->expectException(InvalidArgumentException::class);
        MediaMatch::evaluate(substr($nested, 0, -1), $paper);
    }

    #[TestWith(['not'])]
    #[TestWith(['not(width)'])]
    #[TestWith(['(width)or(height)'])]
    #[TestWith(['(width) and'])]
    #[TestWith(['(width) or not (height)'])]
    #[TestWith(['(width) or (height) and (width)'])]
    #[TestWith(['not (width) or (height)'])]
    #[TestWith(['print and not (width) and (height)'])]
    #[TestWith(['print and ((width)) or (height)'])]
    #[TestWith(['only not (height)'])]
    #[TestWith(['((width) or print)'])]
    #[TestWith(['((width) (height))'])]
    #[TestWith(['(width) and (and (height))'])]
    #[TestWith(['(width) and ((height) or (width) and (orientation))'])]
    #[TestWith(['(width) or (unknown)'])]
    #[TestWith(['(height < 1px) and ((width) or (1em > width < 2em))'])]
    #[TestWith(['screen and ((width) or (height:10%))'])]
    #[TestWith(['(not (width), (height))'])]
    #[TestWith(['()'])]
    #[TestWith(['(())'])]
    #[TestWith(['((width)'])]
    #[TestWith(['(width))'])]
    #[TestWith(['(width) or ((height) and )'])]
    public function testInvalidGroupsStillFailAfterAMatch(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">@media print, '.$query.' { p {color:navy} }</style><p>X</p>');
    }

    private function assertMatchesPaper(string $query, bool $matches): void
    {
        $paper = new Paper(480, 288, 48);
        $rule = '@page { margin: 10px }';
        foreach (['<style>@media '.$query.' {'.$rule.'}</style>', '<style media="'.$query.'">'.$rule.'</style>'] as $style) {
            self::assertSame($matches ? 10 : 48, Pdf::html($style.'X', $paper)->paper->marginPx, $query);
        }
    }
}
