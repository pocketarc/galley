<?php

declare(strict_types=1);

namespace PocketArc\Galley\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use PocketArc\Galley\Pdf;

final class BookmarkCounterStyleTest extends TestCase
{
    private static function labels(string $html): array
    {
        preg_match_all('~/Title <([0-9a-f]*)> /Parent ~', Pdf::html($html)->output(), $matches);

        return array_map(static function (string $hex): string {
            $bytes = hex2bin($hex);

            return str_starts_with($bytes, "\xfe\xff")
                ? mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE') : $bytes;
        }, $matches[1]);
    }

    #[TestWith(['arabic-indic', '١٢٣٤٥٦٧٨٩٠'])]
    #[TestWith(['bengali', '১২৩৪৫৬৭৮৯০'])]
    #[TestWith(['cambodian', '១២៣៤៥៦៧៨៩០'])]
    #[TestWith(['cjk-decimal', '一二三四五六七八九〇'])]
    #[TestWith(['devanagari', '१२३४५६७८९०'])]
    #[TestWith(['gujarati', '૧૨૩૪૫૬૭૮૯૦'])]
    #[TestWith(['gurmukhi', '੧੨੩੪੫੬੭੮੯੦'])]
    #[TestWith(['kannada', '೧೨೩೪೫೬೭೮೯೦'])]
    #[TestWith(['lao', '໑໒໓໔໕໖໗໘໙໐'])]
    #[TestWith(['malayalam', '൧൨൩൪൫൬൭൮൯൦'])]
    #[TestWith(['mongolian', '᠑᠒᠓᠔᠕᠖᠗᠘᠙᠐'])]
    #[TestWith(['myanmar', '၁၂၃၄၅၆၇၈၉၀'])]
    #[TestWith(['oriya', '୧୨୩୪୫୬୭୮୯୦'])]
    #[TestWith(['persian', '۱۲۳۴۵۶۷۸۹۰'])]
    #[TestWith(['tamil', '௧௨௩௪௫௬௭௮௯௦'])]
    #[TestWith(['telugu', '౧౨౩౪౫౬౭౮౯౦'])]
    #[TestWith(['thai', '๑๒๓๔๕๖๗๘๙๐'])]
    #[TestWith(['tibetan', '༡༢༣༤༥༦༧༨༩༠'])]
    #[TestWith(['khmer', '១២៣៤៥៦៧៨៩០'])]
    public function testBookmarkStylesCoverAllTenDigits(string $style, string $expected): void
    {
        $css = '<style>h2{counter-reset:n 1234567890;bookmark-label:counter(n,'.strtoupper($style).')}</style>';
        self::assertSame([$expected], self::labels($css.'<h2>Orders</h2>'));
    }

    #[TestWith(['cjk-decimal', -12, '-12'])]
    #[TestWith(['cjk-decimal', 0, '〇'])]
    #[TestWith(['cjk-decimal', 100, '一〇〇'])]
    #[TestWith(['devanagari', -2147483648, '-२१४७४८३६४८'])]
    #[TestWith(['persian', -10, '-۱۰'])]
    public function testNegativeBookmarkNumbersUseTheStyleRange(string $style, int $number, string $expected): void
    {
        $html = '<h2 style="counter-set:n '.$number.'; bookmark-label:counter(n,'.$style.')">Orders</h2>';
        self::assertSame([$expected], self::labels($html));
    }

    public function testBookmarkNumbersFollowPageBreaksAndCrossReferences(): void
    {
        $html = <<<'HTML'
            <style>
              h1 {bookmark-label:target-counter("#東京", page, cjk-decimal) "/" counter(pages, thai)}
              h2 {break-before:page;bookmark-label:counter(page, devanagari) ". " content()}
            </style>
            <h1>Index</h1><h2>Orders</h2><h2 id="東京">Returns</h2>
            HTML;
        self::assertSame(['三/๓', '२. Orders', '३. Returns'], self::labels($html));
    }

    public function testBookmarkStylesRespectOverridesAndFallbacks(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Order {system:extends Code; pad:3 "0"}
              @counter-style Code {system:extends thai; range:1 9; fallback:persian}
              h2 {counter-reset:n 12; bookmark-label:counter(page, Order) "/" counter(n, Order)}
            </style>
            <h2>Orders</h2>
            HTML;
        self::assertSame(['00๑/۱۲'], self::labels($html));
    }

    #[TestWith(['', '១/១'])]
    #[TestWith(['@counter-style cambodian {symbols:X}', 'X/X'])]
    #[TestWith(['@counter-style KHMER {symbols:Y}', '១/Y'])]
    #[TestWith(['@counter-style cambodian {system:extends khmer}', '1/1'])]
    public function testKhmerExtendsCambodianUnlessRedefined(string $rules, string $expected): void
    {
        $html = '<style>'.$rules.'h1{bookmark-label:counter(page,cambodian) "/" counter(page,khmer)}</style>';
        self::assertSame([$expected], self::labels($html.'<h1>Orders</h1>'));
    }

    #[TestWith(['@page{@top-left{content:counter(page,thai)}}'])]
    #[TestWith(['h2::before{content:counter(n,thai)}'])]
    #[TestWith(['h2::after{content:target-counter("#orders",n,thai)}'])]
    #[TestWith(['h2{string-set:Title counter(n,thai)}'])]
    #[TestWith(['li{list-style-type:thai}'])]
    public function testPrintedTextStillRequiresSupportedDigits(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>h2{bookmark-label:counter(page,thai)}'.$rule.'</style><h2 id="orders">Orders</h2>');
    }

    public function testVariablesAndEscapesSelectBookmarkStyles(): void
    {
        $html = '<style>:root{--style:\64 evanagari} h2{bookmark-label:var(--label,counter(page,var(--style)))}</style>';
        self::assertSame(['१'], self::labels($html.'<h2>Orders</h2>'));
    }

    public function testStyleQueriesDistinguishBookmarksFromPrintedText(): void
    {
        $html = <<<'HTML'
            <style>
              @supports (bookmark-label:counter(page,thai)) {
                h2 {bookmark-label:counter(page,thai)}
              }
              @supports (content:counter(n,thai)) {
                h2 {bookmark-label:"Printed"}
              }
            </style>
            <h2>Orders</h2>
            HTML;
        self::assertSame(['๑'], self::labels($html));
    }

    public function testBookmarkStylesDoNotAffectPrintedCounterStyles(): void
    {
        $common = '<style>@counter-style Code {system:extends thai}'
            .'@page{@top-left{content:counter(page,Code)}}</style>';
        $actual = $common.'<h2 style="bookmark-label:counter(page,Code)">Orders</h2>';
        $expected = str_replace('extends thai', 'extends decimal', $common).'<h2 style=\'bookmark-label:"๑"\'>Orders</h2>';
        self::assertSame(Pdf::html($expected)->output(), Pdf::html($actual)->output());
    }

    public function testBookmarkStylesRespectTheCascade(): void
    {
        $html = <<<'HTML'
            <style>
              @layer first, second;
              @layer second {@counter-style THAI {symbols:T}}
              @layer first {@counter-style thai {symbols:U}}
              @media screen {@counter-style thai {symbols:S}}
              h2 {bookmark-label:counter(page,thai)}
            </style>
            <h2>Orders</h2>
            HTML;
        self::assertSame(['T'], self::labels($html));
        self::assertSame(['๑'], self::labels('<h2 style="bookmark-label:counter(page,thai)">Orders</h2>'));
    }

    #[TestWith(['lower-greek', 24, 'ω', 'αα', 'αβ'])]
    #[TestWith(['hiragana', 48, 'ん', 'ああ', 'あい'])]
    #[TestWith(['hiragana-iroha', 47, 'す', 'いい', 'いろ'])]
    #[TestWith(['katakana', 48, 'ン', 'アア', 'アイ'])]
    #[TestWith(['katakana-iroha', 47, 'ス', 'イイ', 'イロ'])]
    public function testAlphabeticBookmarksContinueAfterTheLastLetter(
        string $style, int $size, string $last, string $next, string $second,
    ): void {
        $html = '<style>body{counter-reset:n '.($size - 1).'}h2{counter-increment:n;'
            .'bookmark-label:counter(n,'.$style.')}</style><h2>A</h2><h2>B</h2><h2>C</h2>';
        self::assertSame([$last, $next, $second], self::labels($html));
    }

    #[TestWith(['cjk-heavenly-stem', 0, '〇'])]
    #[TestWith(['cjk-heavenly-stem', 1, '甲'])]
    #[TestWith(['cjk-heavenly-stem', 10, '癸'])]
    #[TestWith(['cjk-heavenly-stem', 11, '一一'])]
    #[TestWith(['cjk-earthly-branch', 1, '子'])]
    #[TestWith(['cjk-earthly-branch', 12, '亥'])]
    #[TestWith(['cjk-earthly-branch', 13, '一三'])]
    #[TestWith(['cjk-earthly-branch', -1, '-1'])]
    public function testFixedBookmarkStylesFallBackToCjkDecimal(string $style, int $value, string $expected): void
    {
        $html = '<h2 style="counter-set:n '.$value.';bookmark-label:counter(n,'.$style.')">Orders</h2>';
        self::assertSame([$expected], self::labels($html));
    }

    public function testFixedStylesUseTheAuthorsCjkDecimalFallback(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style cjk-decimal {system:extends upper-roman}
              h2 {counter-reset:n 13;bookmark-label:counter(n,cjk-heavenly-stem) "/" counter(n,cjk-earthly-branch)}
            </style>
            <h2>Orders</h2>
            HTML;
        self::assertSame(['XIII/XIII'], self::labels($html));
    }

    #[TestWith(['armenian', 'Ա', 9999, 'ՔՋՂԹ'])]
    #[TestWith(['UPPER-ARMENIAN', 'Ա', 9999, 'ՔՋՂԹ'])]
    #[TestWith(['lower-armenian', 'ա', 9999, 'քջղթ'])]
    #[TestWith(['georgian', 'ა', 19999, 'ჵჰშჟთ'])]
    #[TestWith(['hebrew', 'א', 10999, 'י׳תתקצט'])]
    public function testTraditionalNumbersUseTheDefinedRange(
        string $style, string $first, int $maximum, string $last,
    ): void {
        $html = '<style>h2{bookmark-label:counter(n,'.$style.')}</style>';
        foreach ([-1, 0, 1, $maximum, $maximum + 1] as $value) {
            $html .= '<h2 style="counter-set:n '.$value.'">Orders</h2>';
        }
        self::assertSame(['-1', '0', $first, $last, strval($maximum + 1)], self::labels($html));
    }

    public function testHebrewBookmarksUseSpecialFormsForFifteenAndSixteen(): void
    {
        $html = '<style>h1{bookmark-label:counter(n,hebrew)}</style>';
        foreach ([14, 15, 16, 17, 115, 416, 1015] as $value) {
            $html .= '<h1 style="counter-set:n '.$value.'">Part</h1>';
        }
        self::assertSame(['יד', 'טו', 'טז', 'יז', 'קטו', 'תטז', 'א׳טו'], self::labels($html));
    }

    public function testUpperArmenianInheritsTheArmenianStyle(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Armenian {system:cyclic;symbols:X}
              h1 {bookmark-label:counter(page,upper-armenian) "/" counter(page,lower-armenian)}
            </style>
            <h1>Orders</h1>
            HTML;
        self::assertSame(['X/ա'], self::labels($html));
    }

    public function testExtendedStylesKeepTheirSymbolsAndRanges(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Part {system:extends lower-greek;pad:2 "0"}
              @counter-style Code {system:extends armenian;fallback:Part}
              h2 {bookmark-label:counter(n,Code) "/" counter(n,Part)}
            </style>
            <h2 style="counter-set:n 2">Orders</h2>
            <h2 style="counter-set:n 10000">Returns</h2>
            HTML;
        self::assertSame(['Բ/0β', 'ρθπ/ρθπ'], self::labels($html));
    }

    public function testNumberingLeavesPrintedHeadingsAndPageLabelsUnchanged(): void
    {
        $base = '<style>@page{@top-left{content:counter(page,upper-roman)}} h2{break-before:page}</style>';
        $body = '<h1>Index</h1><h2>Returns</h2>';
        $css = '<style>h2{bookmark-label:counter(page,katakana) " " content()}</style>';
        $literal = '<style>h2{bookmark-label:"イ Returns"}</style>';
        self::assertSame(Pdf::html($base.$literal.$body)->output(), Pdf::html($base.$css.$body)->output());
    }

    public function testBookmarkLettersWorkInCrossReferences(): void
    {
        $html = <<<'HTML'
            <style>
              h1 {bookmark-label:target-counter("#orders",n,hiragana-iroha) "/" target-counter("#orders",page,hebrew)}
              h2 {counter-reset:n 3;break-before:page}
            </style>
            <h1>Index</h1><h2 id="orders">Orders</h2>
            HTML;
        self::assertSame(['は/ב', 'Orders'], self::labels($html));
    }

    #[TestWith(['disc', "\x80"])]
    #[TestWith(['circle', '◦'])]
    #[TestWith(['square', '▪'])]
    #[TestWith(['disclosure-open', '▾'])]
    #[TestWith(['disclosure-closed', '▸'])]
    public function testSymbolicBookmarksUseOneSymbolForEveryValue(string $style, string $expected): void
    {
        $html = '<style>body{direction:ltr;writing-mode:horizontal-tb}h1{bookmark-label:counter(n,'
            .strtoupper($style).')}</style>';
        foreach ([-2147483648, -1, 0, 1, 2147483647] as $value) {
            $html .= '<h1 style="counter-set:n '.$value.'">Orders</h1>';
        }
        self::assertSame(array_fill(0, 5, $expected), self::labels($html));
    }

    public function testNestedCountersKeepTheirSeparator(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 3}
              h1 {bookmark-label:target-counters("#fees",n,"/",circle)}
              h2 {counter-reset:n 1;bookmark-label:counters(n,"-",square)}
            </style>
            <h1>Index</h1><h2 id="fees">Fees</h2>
            HTML;
        self::assertSame(['◦/◦', '▪-▪'], self::labels($html));
    }

    #[TestWith(['closed', 'disclosure-open', '▾', -1])]
    #[TestWith(['open', 'disclosure-closed', '▸', 1])]
    public function testDisclosureTrianglesAreIndependentOfBookmarkState(
        string $state, string $style, string $symbol, int $count,
    ): void {
        $css = '<style>h1{bookmark-state:'.$state.';bookmark-label:counter(page,'.$style.') " " content()}</style>';
        $html = $css.'<h1>Orders</h1><h2>Fees</h2>';
        self::assertSame([$symbol.' Orders', 'Fees'], self::labels($html));
        self::assertMatchesRegularExpression('~/Title <[0-9a-f]+> .* /Count '.$count.' ~', Pdf::html($html)->output());
    }

    public function testNamedStylesCanExtendOrFallBackToASymbol(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Badge {system:extends square;range:1 1;fallback:circle}
              h1 {bookmark-label:counter(page,Badge) "/" counter(pages,Badge)}
              h2 {break-before:page}
            </style>
            <h1>Orders</h1><h2>Fees</h2>
            HTML;
        self::assertSame(['▪/◦', 'Fees'], self::labels($html));
    }

    #[TestWith(['disc'])]
    #[TestWith(['circle'])]
    #[TestWith(['square'])]
    #[TestWith(['disclosure-open'])]
    #[TestWith(['disclosure-closed'])]
    public function testSymbolicStylesCannotBeRedefined(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@counter-style '.$name.'{symbols:X}h1{bookmark-label:counter(page,'.$name.')}</style><h1>A</h1>');
    }

    public function testBookmarkSymbolsLeavePrintedListMarkersUnchanged(): void
    {
        $body = '<h1>Orders</h1><ul style="list-style:square inside"><li>Fees</li></ul>';
        $actual = '<style>h1{bookmark-label:counter(page,disc) counter(page,circle) counter(page,square)}</style>';
        $expected = '<style>h1{bookmark-label:"•◦▪"}</style>';
        self::assertSame(Pdf::html($expected.$body)->output(), Pdf::html($actual.$body)->output());
    }

    public function testNestedCountersUseBookmarkDigits(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 12}
              h1 {bookmark-label:target-counters("#orders",n,".",bengali)}
              h2 {counter-reset:n 3;bookmark-label:counters(n,".",arabic-indic)}
            </style>
            <h1>Index</h1><h2 id="orders">Orders</h2>
            HTML;
        self::assertSame(['১২.৩', '١٢.٣'], self::labels($html));
    }
}
