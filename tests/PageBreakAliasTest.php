<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class PageBreakAliasTest extends PaginationTestCase
{
    public function testForcedBreaksAtTheSameBoundaryProduceOneNewSheet(): void
    {
        $body = '<p>A</p><p id="next">B</p><p>C</p>';
        foreach (['page-break-%s: always', 'break-%s: always', 'break-%s: all'] as $declaration) {
            $before = sprintf($declaration, 'before');
            $after = sprintf($declaration, 'after');
            $this->assertPdfPages('#next { '.$before.' }', $body, ['A', 'BC']);
            $this->assertPdfPages('#next { '.$after.' }', $body, ['AB', 'C']);
            $this->assertPdfPages('p { '.$before.'; '.$after.' }', $body, ['A', 'B', 'C']);
        }
    }

    public function testLegacyAndModernPropertiesShareCascadeOrderAndImportance(): void
    {
        $body = '<p>A</p><p id="next">B</p><p>C</p>';
        $this->assertPdfPages('#next { page-break-before: always; break-before: auto; '
            .'break-after: page; page-break-after: auto }', $body, ['ABC']);
        $this->assertPdfPages('#next { break-before: auto; PAGE-BREAK-BEFORE: ALWAYS; '
            .'page-break-after: auto; break-after: page }', $body, ['A', 'B', 'C']);
        $this->assertPdfPages('#next { page-break-before: always; break-after: page }'
            .'p { break-before: auto; page-break-after: auto }', $body, ['A', 'B', 'C']);
        $this->assertPdfPages('p { page-break-before: always !important }',
            '<p>A</p><p style="break-before: auto">B</p>', ['A', 'B']);
        $this->assertPdfPages('#next { break-after: auto !important }',
            '<p id="next" style="page-break-after: always">A</p><p>B</p>', ['AB']);
    }

    public function testLegacyAvoidanceCanMoveAGroupOrYieldToAForcedBreak(): void
    {
        $rules = '@page { size: 96px 60px; margin: 0 }';
        $body = '<p>A<br>B</p><div><p id="c">C</p><p id="d">D</p></div>';
        foreach (['#c { page-break-after: avoid }', '#d { page-break-before: avoid }',
            'div { page-break-inside: avoid }'] as $css) {
            $this->assertPdfPages($rules.$css, $body, ['AB', 'CD']);
            $this->assertPdfPages($rules.$css.'#d { break-before: page }', $body, ['ABC', 'D']);
        }
        $this->assertPdfPages($rules.'div { page-break-inside: avoid; break-inside: auto }', $body, ['ABC', 'D']);
        $this->assertPdfPages($rules.'div { break-inside: avoid-page; page-break-inside: auto }', $body, ['ABC', 'D']);
    }

    public function testTheUpstreamSquareKeepsItsSizeAfterALegacyPageBreak(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-page/page-size-009-print';
        $test = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($test);
        self::assertIsString($reference);
        $legacy = str_replace('break-before:page', 'page-break-before:always', $reference, $count);
        self::assertSame(1, $count);

        $render = static fn (string $html): Pdf => Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);
        $control = $render($reference);
        self::assertSame($control->output(), $render($legacy)->output());

        foreach ([$render($test), $control] as $pdf) {
            self::assertEquals([new Paper(200, 200, 0), new Paper(300, 400, 0)], $pdf->papers);
            preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
            self::assertCount(2, $streams[1]);
            preg_match_all('/<([0-9a-f]*)> Tj/i', $streams[1][0], $lines);
            self::assertSame('There should be a 200x200 square on the next page.', hex2bin(implode('', $lines[1])));
            self::assertStringNotContainsString(' re f', $streams[1][0]);
            self::assertStringContainsString("0.000000 0.501961 0.000000 rg\n0.00 150.00 150.00 150.00 re f", $streams[1][1]);
            self::assertStringNotContainsString(' Tj', $streams[1][1]);
        }
    }

    #[DataProvider('invalidBreaks')]
    public function testUnsupportedBreaksFailEvenInInactiveRules(string $declaration): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { p { '.$declaration.' } }</style><p>A</p>');
    }

    public static function invalidBreaks(): iterable
    {
        foreach (['page', 'all', 'avoid-page', 'recto', 'verso', 'column'] as $value) {
            yield ['page-break-before: '.$value];
            yield ['page-break-after: '.$value];
        }
        foreach (['page', 'always', 'all', 'avoid-page'] as $value) {
            yield ['page-break-inside: '.$value];
        }
        foreach (['left', 'right', 'recto', 'verso'] as $value) {
            yield ['break-inside: '.$value];
            yield ['page-break-inside: '.$value];
        }
        yield ['break-inside: always'];
        yield ['break-inside: all'];
        yield ['page-break-between: avoid'];
        yield ['page-break-before: always page'];
    }
}
