<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class EscapedColorTest extends TestCase
{
    #[TestWith(['r\gb(0 51 102)', '#003366'])]
    #[TestWith(['r\67 b(0 51 102)', '#003366'])]
    #[TestWith(['\52 \47 \42 (0 51 102)', '#003366'])]
    #[TestWith(['r\000067b(0 51 102)', '#003366'])]
    #[TestWith(["r\\67\r\nb(0 51 102)", '#003366'])]
    #[TestWith(['r\65 d', 'red'])]
    #[TestWith(['rebecc\61 purple', '#639'])]
    #[TestWith(['\43 anvasText', 'CanvasText'])]
    #[TestWith(['h\73 l(120deg 100% 25%)', '#008000'])]
    #[TestWith(['c\6flor(\73 rgb 1 0 0)', 'red'])]
    #[TestWith(['c\6f lor(display-p\33  1 0 0)', 'color(display-p3 1 0 0)'])]
    #[TestWith(['c\6f lor-mi\78(in \73 rgb, \72 ed, b\6c ue)', '#800080'])]
    #[TestWith(['l\69 ght-dark(r\65 d, blue)', 'red'])]
    #[TestWith(['r\67 b(c\61 lc(51 / 2) 0 0)', '#1a0000'])]
    #[TestWith(['r\67 ba(0 0 0 / c\61 lc(2/5))', '#0006'])]
    public function testEscapedColorNamesAndFunctionsMatchThePlainSpellings(string $escaped, string $plain): void
    {
        $pdf = static fn (string $color) => Pdf::html('<p style="background:'.$color.'">X</p>')->output();
        self::assertSame($pdf($plain), $pdf($escaped));
    }

    public function testEscapedColorsWorkInShorthandsAndPageStyles(): void
    {
        $html = '<style>@page {background:r\gb(0 51 102);@top-left {color:\72 ed;content:"X"}}'
            .'p {border:2px solid r\gb(0 51 102);outline:1px solid \72 ed;text-decoration:underline \72 ed}</style>'
            .'<p style="color:r\gb(0 51 102)">X</p>';
        $reference = str_replace(['r\gb(0 51 102)', '\72 ed'], ['#036', 'red'], $html);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
    }

    public function testFeatureQueriesRecognizeEscapedColorFunctions(): void
    {
        $css = '@supports (color:r\67 b(0 51 102)) { p { color:green } }'
            .'@supports (color:r\67  b(0 51 102)) { p { display:none } }'
            .'@supports (color:rgb(\31  2 3)) { p { display:none } }';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    #[TestWith(['r\67  b(0 51 102)'])]
    #[TestWith(['r\67b(0 51 102)'])]
    #[TestWith(['rgb\28 0 51 102)'])]
    #[TestWith(['rgb(1 2 3\29 '])]
    #[TestWith(['rgb(\31  2 3)'])]
    #[TestWith(['rgb(1\65 2 2 3)'])]
    #[TestWith(['rgb(1\2c  2, 3)'])]
    #[TestWith(['rgb(1 2 3 \2f  1)'])]
    #[TestWith(['rgb(calc(1 \2b  2) 0 0)'])]
    #[TestWith(['\23 fff'])]
    #[TestWith(['red\3b color:blue'])]
    #[TestWith(['\0 red'])]
    #[TestWith(['r\110000 gb(0 0 0)'])]
    #[TestWith(['r\d800 gb(0 0 0)'])]
    public function testEscapedCharactersCannotChangeTheColorSyntax(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="background:'.$value.'">X</p>');
    }

    #[TestWith(['r\67 b/**/(1 2 3)'])]
    #[TestWith(['r\67 /**/b(1 2 3)'])]
    #[TestWith(['r\67 b(calc(1/**/+/**/2) 2 3)'])]
    #[TestWith(['color\2d mix(in srgb, red calc(5%/**/+/**/5%), blue)'])]
    public function testCommentsStaySeparateFromEscapedFunctionNames(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<p style="background:'.$value.'">X</p>');
    }

    public function testEscapedCurrentColorUsesTheFinalTextColor(): void
    {
        $mix = 'c\6f lor-mi\78(in \73 rgb, current\43 olor, b\6c ue)';
        $html = '<p style="background:'.$mix.';color:r\65 d">X</p>';
        self::assertSame(Pdf::html('<p style="background:#800080;color:red">X</p>')->output(),
            Pdf::html($html)->output());
    }
}
