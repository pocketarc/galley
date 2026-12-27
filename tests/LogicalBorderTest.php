<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Length;
use PocketArc\Galley\Css\LengthSum;
use PocketArc\Galley\Font;
use PocketArc\Galley\Pdf;

final class LogicalBorderTest extends PaginationTestCase
{
    public function testUpstreamWidthsAndStylesMapToPhysicalEdges(): void
    {
        $json = file_get_contents(__DIR__.'/../proof/wpt/css/css-logical/parsing/border-values.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(8, $cases);
        $accepted = $rejected = 0;
        foreach (['block' => ['top', 'bottom'], 'inline' => ['left', 'right']] as $axis => [$start, $end]) {
            $expected = [
                'start-width:10px' => ['border-'.$start.'-width' => 10],
                'start-width:calc(10px + 0.5em)' => ['border-'.$start.'-width' => 18],
                'end-width:calc(10px - 0.5em)' => ['border-'.$end.'-width' => 2],
                'width:medium calc(10px + 0.5em)' => ['border-'.$start.'-width' => 3, 'border-'.$end.'-width' => 18],
                'start-width:thin' => ['border-'.$start.'-width' => 1],
                'start-width:thick' => ['border-'.$start.'-width' => 5],
                'end-width:0' => ['border-'.$end.'-width' => 0],
                'end-width:medium' => ['border-'.$end.'-width' => 3],
                'width:10px' => ['border-'.$start.'-width' => 10, 'border-'.$end.'-width' => 10],
                'width:10px 10px' => ['border-'.$start.'-width' => 10, 'border-'.$end.'-width' => 10],
                'start-style:none' => ['border-'.$start.'-style' => 'none'],
                'start-style:solid' => ['border-'.$start.'-style' => 'solid'],
                'start-style:dotted' => ['border-'.$start.'-style' => 'dotted'],
                'end-style:dashed' => ['border-'.$end.'-style' => 'dashed'],
                'style:dotted' => ['border-'.$start.'-style' => 'dotted', 'border-'.$end.'-style' => 'dotted'],
                'start-style:groove' => ['border-'.$start.'-style' => 'groove'],
                'start-style:inset' => ['border-'.$start.'-style' => 'inset'],
                'end-style:outset' => ['border-'.$end.'-style' => 'outset'],
                'end-style:ridge' => ['border-'.$end.'-style' => 'ridge'],
                'style:double groove' => ['border-'.$start.'-style' => 'double', 'border-'.$end.'-style' => 'groove'],
                'end-style:double' => ['border-'.$end.'-style' => 'double'],
                'end-style:hidden' => ['border-'.$end.'-style' => 'hidden'],
                'style:hidden hidden' => ['border-'.$start.'-style' => 'hidden', 'border-'.$end.'-style' => 'hidden'],
            ];
            $prefix = 'border-'.$axis.'-';
            foreach (['width-valid', 'width-invalid', 'style-valid', 'style-invalid'] as $test) {
                foreach ($cases[$prefix.$test.'.html'] as [$property, $value]) {
                    $css = $property.':'.$value;
                    $key = substr($css, strlen($prefix));
                    if (str_ends_with($test, '-valid')) {
                        self::assertArrayHasKey($key, $expected, $css);
                        $actual = [];
                        foreach (Declarations::parse($css) as [$side, $parsed]) {
                            $actual[$side] = match (true) {
                                $parsed instanceof Length => $parsed->resolve(),
                                $parsed instanceof LengthSum => $parsed->fontPixels(16, Font::Courier, 20, null),
                                default => $parsed,
                            };
                        }
                        self::assertSame($expected[$key], $actual, $css);
                        ++$accepted;
                        continue;
                    }
                    try {
                        Declarations::parse($css);
                        self::fail($css);
                    } catch (InvalidArgumentException $error) {
                        self::assertStringContainsString($css, $error->getMessage());
                    }
                    ++$rejected;
                }
            }
        }
        self::assertSame([46, 26], [$accepted, $rejected]);
    }

    #[TestWith(['border-inline-style:solid; border-inline-width:4px 1px', 'border-width:0 1px 0 4px'])]
    #[TestWith(['border-block-style:solid; border-block-width:thin thick', 'border-width:1px 0 5px'])]
    #[TestWith(['border-block-style:solid hidden; border-block-width:7px', 'border-width:7px 0 0'])]
    #[TestWith(['border-inline-end-style:solid; border-inline-end-width:.5em', 'border-width:0 8px 0 0'])]
    #[TestWith(['border-block-end-style:solid; border-block-end-width:1lh', 'border-width:0 0 20px'])]
    #[TestWith(['border-inline-start-style:solid; border-inline-start-width:6pt', 'border-width:0 0 0 8px'])]
    #[TestWith(['border-block-start-style:solid; border-block-start-width:1vw', 'border-width:2px 0 0'])]
    #[TestWith(['border:solid; border-inline-width:8px 9px; border-left-width:4px', 'border-width:3px 9px 3px 4px'])]
    #[TestWith(['border:solid; border-left-width:4px; border-inline-width:8px 9px', 'border-width:3px 9px 3px 8px'])]
    #[TestWith(['border-inline-style:none solid!important; border:solid 5px', 'border-width:5px 5px 5px 0'])]
    #[TestWith(['border-top-style:hidden!important; border-block-style:solid', 'border-width:0 0 3px'])]
    #[TestWith(['border:solid; border-block-width:4px; border-bottom-style:none', 'border-width:4px 3px 0'])]
    public function testLogicalSidesGiveTheSamePdfAsPhysicalSides(string $logical, string $physical): void
    {
        foreach (['body', 'p'] as $tag) {
            $render = static fn (string $rule) => Pdf::html('<style>@page {size:216px 116px;margin:8px}'
                .$tag.' {'.$rule.';border-color:navy;background:yellow}</style><p>Row 1<br>Row 2</p>')->output();
            self::assertSame($render('border:solid;'.$physical), $render($logical), $tag);
        }
    }

    public function testAParagraphRewrapsWithTheSameLogicalEdgesOnBothPages(): void
    {
        $paper = '@page {size:154px 65px;margin:10px} @page:first {size:94px 50px}';
        $css = 'html {font-size:20px} p {border:solid; border-inline-width:8px 6px; border-block-width:2px 4px}';
        $body = '<p>ABCDEFGHIJKLMNO</p>';
        $pages = $this->pages($body, $css, $paper);
        self::assertSame([[['ABCDE', 18, 30]], [['FGHIJKLMNO', 18, 28]]], $this->lines($pages));
        $reference = '<style>'.$paper.'html {font-size:20px} p {border:solid; border-width:2px 6px 4px 8px}</style>';
        self::assertSame(Pdf::html($reference.$body)->output(), Pdf::html('<style>'.$paper.$css.'</style>'.$body)->output());
    }

    public function testPhysicalAndLogicalRulesShareSpecificity(): void
    {
        $rules = '#line {border-inline-start-width:7px;border-top-style:hidden}'
            .'p {border:solid; border-block-style:solid; border-left-width:10px; border-inline-end-style:none}';
        $body = '<p id="line" style="border-right-style:solid">X</p>';
        $reference = '<p style="border:solid; border-width:0 3px 3px 7px">X</p>';
        self::assertSame(Pdf::html($reference)->output(), Pdf::html('<style>'.$rules.'</style>'.$body)->output());
    }

    #[TestWith(['p {border-inline-left-width:2px}'])]
    #[TestWith(['p {border-block-start-style:solid hidden}'])]
    #[TestWith(['p {border-inline-width:0 0 0}'])]
    #[TestWith(['p {border-inline-end-width:5%}'])]
    #[TestWith(['head {border-block-width:1px}'])]
    #[TestWith(['span {border-inline-start-style:solid}'])]
    #[TestWith(['@page {border-block-style:solid none double}'])]
    #[TestWith(['@page {@top-right {border-inline-width:1vw}}'])]
    public function testUnsupportedValuesNamesAndContextsFailInInactiveRules(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@media screen {'.$rule.'}</style><p><span>Line</span></p>');
    }
}
