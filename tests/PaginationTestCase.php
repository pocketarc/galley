<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Layout\TextLine;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

abstract class PaginationTestCase extends TestCase
{
    private const string PAGES = '@page :right { size:112px 48px; margin:4px 8px }'
        .'@page :left { size:104px 96px; margin:8px 4px }';

    protected const string TALL_RIGHT = '@page { size:96px 40px; margin:0 }'
        .'@page :right { height:80px } @page :first { height:40px }';

    protected function assertPdfPages(string $rules, string $body, array $expected): void
    {
        $pdf = Pdf::html('<style>'.$rules.'</style>'.$body);
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/<([0-9a-f]+)> Tj/i', $stream, $lines);
            $pages[] = implode(array_map(static fn (string $hex) => rtrim(hex2bin($hex), ' '), $lines[1]));
        }
        self::assertSame($expected, $pages);
    }

    protected function pages(string $body, string $css = '', string $pageRules = self::PAGES): array
    {
        $html = '<style>'.$pageRules.$css.'</style>'.$body;

        return iterator_to_array(TextLayout::pages(Flow::read($html, new Paper())));
    }

    protected function lines(array $pages): array
    {
        $lines = [];
        foreach ($pages as $index => $items) {
            $lines[$index] = [];
            foreach ($items as $item) {
                if ($item instanceof TextLine) {
                    $lines[$index][] = [$item->text, $item->leftPx, $item->baselinePx];
                }
            }
        }

        return $lines;
    }
}
