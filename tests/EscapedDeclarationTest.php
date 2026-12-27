<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Css\Declarations;
use PocketArc\Galley\Css\Tokenizer;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use PocketArc\Galley\Paper;
use PocketArc\Galley\Pdf;

final class EscapedDeclarationTest extends TestCase
{
    private const string WPT = __DIR__.'/../proof/wpt/css/';

    #[TestWith(['\63 olor', '!\69 mportant'])]
    #[TestWith(['C\4F LOR', '! /**/ \49 MPORTANT'])]
    #[TestWith(['c\o\l\o\r', '!imp\ortant'])]
    #[TestWith(['co\00006Cor', '!\000069mportant'])]
    #[TestWith(["co\\6c\r\nor", "!im\\70\tortant"])]
    public function testEscapedPropertyNameAndImportantKeywordOverrideInlineColor(string $name, string $priority): void
    {
        $html = '<style>p{'.$name.':green '.$priority.';color:red}</style><p style="color:red">X</p>';
        self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html($html)->output());
    }

    public function testEscapedAndUnescapedNamesMatchOnPagesAndElements(): void
    {
        $base = __DIR__.'/../proof/fixtures/escaped-declarations-';
        $html = file_get_contents($base.'print.html');
        $reference = file_get_contents($base.'ref.html');
        self::assertIsString($html);
        self::assertIsString($reference);
        self::assertSame(Pdf::html($reference)->output(), Pdf::html($html)->output());
        $html = '<p style="padding\2d left:8px !\69 mportant;padding:0;\63 olor:navy">X</p>';
        self::assertSame(Pdf::html('<p style="padding-left:8px;color:navy">X</p>')->output(), Pdf::html($html)->output());
    }

    public function testEscapedAndUnescapedCounterStyleDescriptorsDefineTheSameRules(): void
    {
        $css = '<style>@counter-style flag {s\79 stem:cyclic; \73 ymbols:"A"}'
            .'@page {@top-left {content:counter(page,flag)}}</style>X';
        $plain = str_replace(['s\79 stem', '\73 ymbols'], ['system', 'symbols'], $css);
        self::assertSame(Pdf::html($plain)->output(), Pdf::html($css)->output());
    }

    public function testEscapedPropertyNamesMatchUpstreamResultsForVariables(): void
    {
        $paths = glob(self::WPT.'css-variables/variable-declaration-[0-9][0-9].html');
        self::assertIsArray($paths);
        self::assertCount(40, $paths);
        foreach ($paths as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            $escaped = str_replace(['color:', '!important;'], ['c\6f lor:', '!\69 mportant;'], $source);
            self::assertNotSame($source, $escaped, $path);
            self::assertSame(Pdf::html($source)->output(), Pdf::html($escaped)->output(), $path);
        }
    }

    public function testCustomPropertyNamesMatchAllSixUpstreamSpellings(): void
    {
        $html = file_get_contents(self::WPT.'cssom/variable-names.html');
        self::assertIsString($html);
        self::assertSame(6, preg_match_all('/^  (\[.*\]),$/m', $html, $pairs));
        foreach ($pairs[1] as $pair) {
            [$name, $escaped] = json_decode($pair, true, flags: JSON_THROW_ON_ERROR);
            $strings = [];
            $css = Tokenizer::prepare($escaped.':green', $strings);
            self::assertSame($name, Declarations::parse($css, strings: $strings)[0][0]);
            $html = '<p style="'.$escaped.':green;\63 olor:var('.$escaped.')">X</p>';
            self::assertSame(Pdf::html('<p style="color:green">X</p>')->output(), Pdf::html($html)->output());
        }
    }

    #[TestWith(['c\6f  lor:green'])]
    #[TestWith(['c\6f/**/lor:green'])]
    #[TestWith(['\63 olor\:green'])]
    #[TestWith(['color\3b width:2px'])]
    #[TestWith(['color\3a red:var(--ink)'])]
    #[TestWith(['\70 osition:var(--p,fixed)'])]
    #[TestWith(['\63 olor:'])]
    #[TestWith(['color:green \21 important'])]
    #[TestWith(['color:green !\69  mportant'])]
    #[TestWith(['color:green !im/**/portant'])]
    #[TestWith(['color:green !\69 mportant !important'])]
    #[TestWith(['color:green !important\3b color:red'])]
    public function testEscapesCannotIntroduceSyntaxOrEnableUnsupportedProperties(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style media="screen">p{'.$rule.'}</style><p>X</p>');
    }

    public function testFeatureQueriesRecognizeEscapedPropertyNames(): void
    {
        $css = '@supports (p\61 dding-left:8px) {p{padding-left:8px}}'
            .'@supports (\70 osition:fixed) {p{display:none}}';
        self::assertSame(Pdf::html('<p style="padding-left:8px">X</p>')->output(),
            Pdf::html('<style>'.$css.'</style><p>X</p>')->output());
    }

    public function testTextIsGreenForTenEscapedIdentifiersFromUpstreamTests(): void
    {
        $input = static function (string $path): string {
            $html = file_get_contents($path);
            self::assertIsString($html);
            self::assertSame(1, preg_match('~<style[^>]*>.*?</style>~s', $html, $style));
            self::assertSame(1, preg_match('~<body>.*?</body>~s', $html, $body));

            return '<!doctype html>'.$style[0].$body[0];
        };
        $paths = glob(self::WPT.'CSS2/syntax/escaped-ident-*.xht');
        self::assertIsArray($paths);
        self::assertCount(10, $paths);
        $reference = $input(self::WPT.'CSS2/reference/filler-text-below-green.xht');
        [$lines] = iterator_to_array(TextLayout::pages(Flow::read($reference, new Paper())));
        self::assertSame('Filler Text', $lines[1]->text);
        self::assertSame('008000', $lines[1]->color);
        $expected = Pdf::html($reference)->output();
        foreach ($paths as $path) {
            self::assertSame($expected, Pdf::html($input($path))->output(), $path);
        }
    }
}
