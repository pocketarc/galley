<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Font;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class NamedPageProofTest extends TestCase
{
    public static function fixtures(): iterable
    {
        yield 'page-name-001-print' => ['page-name-001-print', [['Text']]];
        yield 'page-name-001-ref' => ['page-name-001-ref', [['Text']]];

        $breaks = [['AAA'], ['BBB']];
        foreach (['001', '002', '003', '004'] as $number) {
            $name = 'page-name-and-break-'.$number.'-print';
            yield $name => [$name, $breaks];
        }
        yield 'page-name-and-break-print-ref' => ['page-name-and-break-print-ref', $breaks];

        $siblings = [['a', 'b'], ['c']];
        foreach (['001', '002', '003', '004', '005'] as $number) {
            $name = 'page-name-siblings-'.$number.'-print';
            yield $name => [$name, $siblings];
        }
        yield 'page-name-siblings-print-ref' => ['page-name-siblings-print-ref', $siblings];

        foreach ([
            'page-name-002-print' => [
                ['1st page'],
                ['2nd page'],
                ['3rd page', 'Also 3rd page'],
                ['4th page'],
                ['5th page'],
                ['6th page'],
                ['7th page', 'Also 7th page'],
                ['8th page'],
            ],
            'page-name-display-none-child-print' => [['a'], ['b']],
            'page-name-propagated-001-print' => [['a', 'b']],
            'page-name-propagated-002-print' => [['a', 'b'], ['c'], ['d']],
            'page-name-propagated-007-print' => [['a', 'b'], ['c'], ['d']],
            'page-name-propagated-008-print' => [['a'], ['b'], ['c']],
            'page-name-propagated-009-print' => [['a'], ['b', 'c']],
        ] as $name => $pages) {
            yield $name => [$name, $pages];
            yield $name.'-ref' => [$name.'-ref', $pages];
        }
    }

    public function testPageSequenceWithInheritedNamesMatchesUpstream(): void
    {
        foreach (['004', '005'] as $number) {
            $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/page-name-siblings-'.$number.'-print.html');
            self::assertIsString($html);
            $inherited = str_replace('page:auto', 'page:inherit', $html, $count);
            self::assertSame(1, $count);
            self::assertSame(Pdf::html($html)->output(), Pdf::html($inherited)->output());
        }
    }

    #[DataProvider('fixtures')]
    public function testTextOnEachSheet(string $name, array $expected): void
    {
        $html = file_get_contents(__DIR__.'/../proof/wpt/css/css-page/'.$name.'.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html, new Paper(480, 288, 48), Font::TimesRoman);

        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/<([0-9a-f]*)> Tj/i', $stream, $lines);
            $pages[] = array_map(static fn (string $hex) => rtrim(hex2bin($hex), ' '), $lines[1]);
        }
        self::assertSame($expected, $pages);
        self::assertCount(count($expected), $pdf->papers);
        if (!str_ends_with($name, '-ref')) {
            $variables = preg_replace('/([{";]\s*)(page|break-before|break-after):\s*([a-z]+)(?=[";])/',
                '$1--sheet-$2:$3;$2:var(--sheet-$2)', $html, count: $count);
            self::assertGreaterThan(0, $count);
            self::assertIsString($variables);
            self::assertSame($pdf->output(), Pdf::html($variables, new Paper(480, 288, 48), Font::TimesRoman)->output());
        }
    }
}
