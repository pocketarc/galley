<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class TextColorTest extends TestCase
{
    public function testNestedBlocksInheritOnlyTheWinningColor(): void
    {
        $html = '<html style="color: #f00 !important"><style>'
            .'div { color: green !important } #reset { color: blue; color: CurrentColor }'
            .'</style><body>A<div style="color: blue">B<p id="reset"><span>C</span></p>'
            .'<p style="color: black">D</p>E</div>F</body></html>';
        $expected = '<p style="color: red">A</p><p style="color: #008000">B</p>'
            .'<p style="color: #008000">C</p><p>D</p><p style="color: #008000">E</p><p style="color: red">F</p>';
        $pdf = Pdf::html($html)->output();
        self::assertSame(Pdf::html($expected)->output(), $pdf);
        self::assertSame(2, substr_count($pdf, "1.000000 0.000000 0.000000 rg\n"));
        self::assertSame(3, substr_count($pdf, "0.000000 0.501961 0.000000 rg\n"));
        self::assertSame(5, substr_count($pdf, "0 g\n"));
        self::assertStringContainsString("0 g\nET\nEMC\n/P << /MCID 3 >> BDC\nBT\n/F1 ", $pdf);
    }

    public function testCurrentColorUsesTheLocalTextColorAfterTheCascade(): void
    {
        $expected = Pdf::html('<body style="background: navy"><div style="border:2px solid green; '
            .'background:green"><p style="color:white">Text</p></div></body>')->output();
        foreach (['solid 2px', '2px solid', 'currentColor solid 2px', '2px solid CURRENTCOLOR'] as $border) {
            $html = '<style>body, div { background: currentColor } html { color: navy }'
                .'div { color: red; border: '.$border.' } #box { color: green }</style>'
                .'<div id="box"><p style="color:#fff">Text</p></div>';
            self::assertSame($expected, Pdf::html($html)->output(), $border);
        }

        self::assertSame(Pdf::html('<p style="border:1px solid black">A</p>')->output(),
            Pdf::html('<html style="color: currentColor"><p style="border:1px solid">A</p></html>')->output());
    }

    public function testTextKeepsItsColorWhenAParagraphRewrapsOnANewSheet(): void
    {
        $pdf = Pdf::html('<style>@page { size:60px 40px; margin:0 } @page :first { width:30px }</style>'
            .'<div style="color:#369"><p>ABCDEFGHIJKLMNOPQRSTU</p></div>');
        $pages = $this->coloredText($pdf);
        self::assertSame([
            [['0.200000 0.400000 0.600000', 'ABC'], ['0.200000 0.400000 0.600000', 'DEF']],
            [['0.200000 0.400000 0.600000', 'GHIJKL'], ['0.200000 0.400000 0.600000', 'MNOPQR']],
            [['0.200000 0.400000 0.600000', 'STU']],
        ], $pages);
        self::assertSame(1, substr_count($pdf->output(), '/S /P '));
    }

    public function testInvoiceHeadersInheritFromThePageAndBodyTextDoesNot(): void
    {
        $html = file_get_contents(__DIR__.'/../proof/fixtures/text-color-print.html');
        self::assertIsString($html);
        $pdf = Pdf::html($html);
        self::assertSame([
            [
                ['0.501961 0.000000 0.000000', 'Order 17'],
                ['0.000000 0.501961 0.000000', 'Total 42'],
                ['0.000000 0.000000 0.501961', 'Invoice'],
                ['0.400000 0.400000 0.400000', 'Copy 1'],
            ],
            [
                ['0.501961 0.000000 0.000000', 'Paid'],
                ['0.000000 0.501961 0.501961', 'Invoice'],
                ['0.400000 0.400000 0.400000', 'Copy 2'],
            ],
        ], $this->coloredText($pdf));
    }

    public function testFirstPageColorDoesNotTriggerSectionPlanning(): void
    {
        $flow = static fn (string $rules) => Flow::read('<style>p { min-height: 20px; break-before: page }'
            .$rules.'</style><p>A</p><p>B</p>', new Paper());
        $color = '@page :first { color: red }';
        $colored = $flow($color);
        self::assertFalse($colored->needsSectionPlan());
        self::assertSame($colored->paper, $colored->paperFor('', 1));

        $header = $flow($color.'@page :first { counter-reset: page 7; @top-left { content: counter(page) } }');
        self::assertFalse($header->needsSectionPlan());
        self::assertSame('ff0000', $header->marginsFor('', 0)['boxes']['top-left']['color']);
        self::assertTrue($flow('@page :first { color: red; width: 200px }')->needsSectionPlan());
        self::assertTrue($flow($color.'@page :left { margin-top: 1px }')->needsSectionPlan());
    }

    public function testPageAndMarginBoxColorsCascadeIndependently(): void
    {
        $html = '<style>html { color: green } body { color: red }'
            .'@page { color: red; @top-left { content: "A"; color: blue !important }'
            .' @top-right { content: "B"; color: currentColor } }'
            .'@page report { color: currentColor; @top-left { color: yellow } }'
            .'@page report:left { color: navy }'
            .'p { page: report; break-before: page }</style><p>C</p><p>D</p>';
        $red = '1.000000 0.000000 0.000000';
        $blue = '0.000000 0.000000 1.000000';
        self::assertSame([
            [[$red, 'C'], [$blue, 'A'], ['0.000000 0.501961 0.000000', 'B']],
            [[$red, 'D'], [$blue, 'A'], ['0.000000 0.000000 0.501961', 'B']],
        ], $this->coloredText(Pdf::html($html)));
    }

    #[DataProvider('invalidStyles')]
    public function testInvalidStylesFailEvenInInactiveRules(string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen { '.$css.' }</style><p><span class="word">A</span></p>');
    }

    public static function invalidStyles(): iterable
    {
        yield ['@page { color: transparent }'];
        yield ['@page { @bottom-left { color: #fff0 } }'];
        yield ['@page { @top-right { color: current-color } }'];
        yield ['p { color: #000000fe }'];
        yield ['.word { color: #1234 }'];
        yield ['p { border: red solid green }'];
        yield ['p { border: 2px outset red navy }'];
        yield ['p { border: solid solid }'];
        yield ['p { border: 1px solid bogus }'];
    }

    private function coloredText(Pdf $pdf): array
    {
        preg_match_all('/^stream\n(.*?)endstream$/ms', $pdf->output(), $streams);
        $pages = [];
        foreach ($streams[1] as $stream) {
            preg_match_all('/^([\d. ]+) rg\n\/F1 [^\n]* Tm <([0-9a-f]*)> Tj\n0 g$/m', $stream, $lines, PREG_SET_ORDER);
            self::assertCount(substr_count($stream, ' Tj'), $lines);
            $pages[] = array_map(static fn (array $line) => [$line[1], hex2bin($line[2])], $lines);
        }

        return $pages;
    }
}
