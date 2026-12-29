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

    public function testGalleyFormatsBothPageCountersInBookmarksForAUnicodeTarget(): void
    {
        $css = 'h1 {bookmark-label:target-counters("#東京", page, ".", cjk-decimal) "/" target-counter("#東京", pages, thai)}'
            .'p {break-before:page}';
        $body = '<h1>Index</h1><p>A</p><p id="東京">B</p><p>C</p>';
        self::assertSame(['三/๔'], self::labels('<style>'.$css.'</style>'.$body));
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

    public function testAllPredefinedNamesAndAliasesFromWebPlatformTests(): void
    {
        $file = file_get_contents(__DIR__.'/../proof/wpt/css/css-counter-styles/predefined-counter-style-names-parsing.html');
        self::assertIsString($file);
        self::assertSame(1, preg_match('/const predefined = \[(.*?)\];/s', $file, $list));
        preg_match_all("/'([^']+)'/", $list[1], $names);
        self::assertCount(55, $names[1]);
        $labels = [];
        foreach ($names[1] as $name) {
            $html = '<h2 style="counter-set:n 12;bookmark-label:counter(n,'.strtoupper($name).')">Orders</h2>';
            $labels[$name] = self::labels($html);
            self::assertCount(1, $labels[$name], $name);
        }

        preg_match_all("/'([^']+)': '([^']+)'/", $file, $aliases, PREG_SET_ORDER);
        self::assertCount(6, $aliases);
        foreach ($aliases as [, $alias, $canonical]) {
            $html = '<h2 style="counter-set:n 12;bookmark-label:counter(n,'.strtoupper($alias).')">Orders</h2>';
            self::assertSame($labels[$canonical], self::labels($html), $alias);
        }
    }

    #[TestWith(['japanese', 'マイナス十二', '〇', '百一', '六千一'])]
    #[TestWith(['japanese-formal', 'マイナス壱拾弐', '零', '壱百壱', '六阡壱'])]
    #[TestWith(['korean-hangul', '마이너스 일십이', '영', '일백일', '육천일'])]
    #[TestWith(['korean-hanja', '마이너스 十二', '零', '百一', '六千一'])]
    #[TestWith(['korean-hanja-formal', '마이너스 壹拾貳', '零', '壹百壹', '六仟壹'])]
    #[TestWith(['simp-chinese', '负十二', '零', '一百零一', '六千零一'])]
    #[TestWith(['simp-chinese-formal', '负壹拾贰', '零', '壹佰零壹', '陆仟零壹'])]
    #[TestWith(['trad-chinese', '負十二', '零', '一百零一', '六千零一'])]
    #[TestWith(['trad-chinese-formal', '負壹拾貳', '零', '壹佰零壹', '陸仟零壹'])]
    public function testEastAsianBookmarksUseLonghandNumbers(
        string $style, string $negative, string $zero, string $hundreds, string $thousands,
    ): void {
        $html = '<style>h2{bookmark-label:counter(n,'.$style.')}</style>';
        foreach ([-12, 0, 101, 6001] as $number) {
            $html .= '<h2 style="counter-set:n '.$number.'">Orders</h2>';
        }
        self::assertSame([$negative, $zero, $hundreds, $thousands], self::labels($html));
    }

    public function testChineseLabelsCollapseInternalZeros(): void
    {
        $html = '<style>h1{bookmark-label:counter(n,cjk-ideographic)}</style>';
        foreach ([10, 19, 20, 110, 1000, 1001, 1010, 1111] as $number) {
            $html .= '<h1 style="counter-set:n '.$number.'">Part</h1>';
        }
        self::assertSame(['十', '十九', '二十', '一百一十', '一千', '一千零一', '一千零一十', '一千一百一十一'],
            self::labels($html));
    }

    public function testLonghandNumbersRespectRangeAndFallback(): void
    {
        $html = '<style>h2{bookmark-label:counter(n,japanese)}</style>';
        foreach ([-10000, -9999, 9999, 10000] as $number) {
            $html .= '<h2 style="counter-set:n '.$number.'">Orders</h2>';
        }
        self::assertSame(['-10000', 'マイナス九千九百九十九', '九千九百九十九', '一〇〇〇〇'], self::labels($html));
        $override = '<style>@counter-style cjk-decimal {system:cyclic;symbols:X}</style>';
        self::assertSame(['X', 'マイナス九千九百九十九', '九千九百九十九', 'X'], self::labels($override.$html));
    }

    public function testCustomStylesCanReplaceLegacyAliases(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style CJK-Ideographic {system:extends upper-roman}
              h2 {bookmark-label:counter(page,trad-chinese) "/" counter(page,trad-chinese-informal)}
            </style>
            <h2>Orders</h2>
            HTML;
        self::assertSame(['I/I'], self::labels($html));
    }

    public function testExtendedStylesApplySignsAndPaddingOnce(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Code {system:extends japanese-informal;negative:"(" ")"}
              @counter-style Part {system:extends Code;pad:5 "0";range:-20 20;fallback:ethiopic-numeric}
              h1 {bookmark-label:counter(n,Part)}
            </style>
            <h1 style="counter-set:n -12">Orders</h1>
            <h1 style="counter-set:n 21">Fees</h1>
            HTML;
        self::assertSame(['(0十二)', '፳፩'], self::labels($html));
    }

    public function testEthiopicGroupsKeepTheirSeparators(): void
    {
        $html = '<style>h1{bookmark-label:counter(n,ethiopic-numeric)}</style>';
        foreach ([-1, 0, 1, 10, 99, 100, 101, 10000, 10100, 78010092, 100000000] as $number) {
            $html .= '<h1 style="counter-set:n '.$number.'">Part</h1>';
        }
        self::assertSame(['-1', '0', '፩', '፲', '፺፱', '፻', '፻፩', '፼', '፼፻', '፸፰፻፩፼፺፪', '፼፼'], self::labels($html));
    }

    public function testNkoOrdinalsMarkTheLastDigit(): void
    {
        $html = '<style>h1{bookmark-label:counter(n,nko-ordinal)}</style>';
        foreach ([-21, 0, 1, 11, 12, 1234567890] as $number) {
            $html .= '<h1 style="counter-set:n '.$number.'">Part</h1>';
        }
        self::assertSame(["-߂߁\u{0307}", "߀\u{0323}", "߁\u{0307}", "߁߁\u{0307}", "߁߂\u{0323}", "߁߂߃߄߅߆߇߈߉߀\u{0323}"],
            self::labels($html));
    }

    public function testComplexBookmarkStylesWorkInCrossReferences(): void
    {
        $html = <<<'HTML'
            <style>
              body {counter-reset:n 12}
              h1 {bookmark-label:target-counters("#fees",n,"/",japanese) " " target-counter("#fees",page,korean-hangul)}
              h2 {counter-reset:n 101;break-before:page;bookmark-label:counters(n,".",simp-chinese)}
            </style>
            <h1>Index</h1><h2 id="fees">Fees</h2>
            HTML;
        self::assertSame(['十二/百一 이', '十二.一百零一'], self::labels($html));
    }

    public function testComplexStylesLeavePrintedNumbersUnchanged(): void
    {
        $body = '<h1>Orders</h1><h2>Fees</h2>';
        $css = '<style>@counter-style Code {system:extends japanese} h2{break-before:page}'
            .'@page{@top-left{content:counter(page,Code)}}</style>';
        $actual = $css.'<style>h2{bookmark-label:counter(page,Code)}</style>';
        $literal = str_replace('extends japanese', 'extends decimal', $css).'<style>h2{bookmark-label:"二"}</style>';
        self::assertSame(Pdf::html($literal.$body)->output(), Pdf::html($actual.$body)->output());
    }

    public function testNkoPaddingCountsTheMarkedDigitOnce(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Part {system:extends nko-ordinal;pad:3 "0"}
              h1 {bookmark-label:counter(n,Part)}
            </style>
            <h1 style="counter-set:n 1">Orders</h1>
            <h1 style="counter-set:n -2">Fees</h1>
            HTML;
        self::assertSame(["00߁\u{0307}", "-0߂\u{0323}"], self::labels($html));
    }

    #[TestWith(['auto'])]
    #[TestWith(['-20000 20000'])]
    public function testComplexStylesKeepTheDefaultRangeWhenExtended(string $range): void
    {
        $html = '<style>@counter-style Part {system:extends trad-chinese;range:'.$range.';fallback:circle}'
            .'h1 {bookmark-label:counter(n,Part)}</style>';
        foreach ([-10000, -10, 10000] as $value) {
            $html .= '<h1 style="counter-set:n '.$value.'">Part</h1>';
        }
        self::assertSame(['◦', '負十', '◦'], self::labels($html));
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

    #[TestWith(['system:fixed;symbols:甲 乙', 1, '甲'])]
    #[TestWith(['system:cyclic;symbols:"🌱"', 1, '🌱'])]
    #[TestWith(['symbols:\7ae0', 2, '章章'])]
    #[TestWith(['system:extends decimal;pad:3 "〇";negative:負', -2, '負〇2'])]
    #[TestWith(['system:extends decimal;pad:\7ae0  2;prefix:第;suffix:"節"', 1, '章1'])]
    #[TestWith(['system:fixed;symbols:A;fallback:Base', 2, '日本'])]
    #[TestWith(['system:extends Base;pad:4 "🌱"', 2, '🌱🌱日本'])]
    #[TestWith(['system:cyclic;symbols:"\0"', 1, '�'])]
    public function testNamedCounterStylesSupportUnicodeInBookmarks(string $rule, int $value, string $expected): void
    {
        $html = '<style>@counter-style Part {'.$rule.'} @counter-style Base {system:cyclic;symbols:日本}'
            .'h2{counter-set:n '.$value.';--label:counter(n,Part);bookmark-label:var(--label) " " content()}</style>'
            .'<h2>Orders</h2>';
        self::assertSame([$expected.' Orders'], self::labels($html));
    }

    public function testBookmarkAdditiveSymbolsMatchWebPlatformTests(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/system-additive';
        $source = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('~<style[^>]*>(.*?)</style>~s', $source, $css));
        $html = '<style>'.$css[1].'</style>';
        foreach (['a' => [...range(-2, 7), 10, 11, 12, 13, 360], 'b' => range(-2, 2), 'd' => [60]] as $name => $values) {
            foreach ($values as $value) {
                $html .= '<h1 style="counter-set:n '.$value.';bookmark-label:counter(n,'.$name.')">X</h1>';
            }
        }
        preg_match_all('~<div>([&;#x0-9-]+)</div>~', $reference, $matches);
        self::assertCount(19, $matches[1]);
        $expected = array_map(html_entity_decode(...), $matches[1]);
        array_splice($expected, 14, 0, [str_repeat('⚅', 60)]);
        $expected[] = str_repeat('𐌀', 60);
        self::assertSame($expected, self::labels($html));
    }

    public function testBookmarkPaddingCountsEachLetterAndItsCombiningMarksAsOneCharacter(): void
    {
        $path = __DIR__.'/../proof/wpt/css/css-counter-styles/counter-style-at-rule/descriptor-pad';
        $source = file_get_contents($path.'.html');
        $reference = file_get_contents($path.'-ref.html');
        self::assertIsString($source);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('/@counter-style c \{[^}]+\}/', $source, $rule));
        self::assertSame(1, preg_match('/<!-- list-style-type: c -->(.*?)<!--/s', $reference, $section));
        preg_match_all('~<div>(.*?)</div>~', $section[1], $labels);
        self::assertCount(6, $labels[1]);
        $html = '<style>'.$rule[0].' h1{bookmark-label:counter(n,c)}</style>';
        $literal = '';
        foreach ([1, 2, 6, 16, 27, 70] as $i => $value) {
            $html .= '<h1 style="counter-set:n '.$value.'">X</h1>';
            $literal .= '<h1 style="bookmark-label:attr(data-label)" data-label="'.$labels[1][$i].'">X</h1>';
        }
        self::assertSame(Pdf::html($literal)->output(), Pdf::html($html)->output());
    }

    public function testNamedCounterStylesWorkInCrossReferencesAndNestedCounters(): void
    {
        $html = <<<'HTML'
            <style>
              @counter-style Part {system:fixed;symbols:甲 "乙"}
              body {counter-reset:n 1}
              h1 {bookmark-label:target-counters("#fees",n,"/",Part) " " target-counter("#fees",page,Part)}
              h2 {counter-reset:n 2;break-before:page;bookmark-label:counters(n,".",Part)}
            </style>
            <h1>Index</h1><h2 id="fees">Fees</h2>
            HTML;
        self::assertSame(['甲/乙 乙', '甲.乙'], self::labels($html));
    }

    public function testGalleyChecksPageFontsOnlyForPrintedCounterValues(): void
    {
        $css = '<style>@counter-style Part {system:fixed;symbols:A 乙;prefix:第;suffix:章}'
            .'@page{@top-left{content:counter(page,Part)}}'
            .'h2{counter-set:n 2;bookmark-label:counter(n,Part)}'
            .'h2::before{content:counter(n,Part);counter-set:n 1}</style><h2>Orders</h2>';
        $literal = '<style>@counter-style Part {system:fixed;symbols:A}'
            .'@page{@top-left{content:counter(page,Part)}}'
            .'h2{bookmark-label:"乙"}h2::before{content:"A"}</style><h2>Orders</h2>';
        self::assertSame(Pdf::html($literal)->output(), Pdf::html($css)->output());
    }

    #[TestWith(['甲 B C'])]
    #[TestWith(['A 乙 C'])]
    #[TestWith(['甲 乙 C'])]
    public function testGalleyChecksOnlyTheFinalPageNumberForUnsupportedGlyphs(string $symbols): void
    {
        $css = '@page{size:60px 50px;margin:0}body{font:20px/25px Courier}nav{break-before:page}'
            .'@counter-style Base {system:fixed;symbols:A BBB CCC}'
            .'nav::after{content:" " target-counter("#fees",page,Base)}';
        $body = '<p>A</p><nav>AAA</nav><h2 id=fees>Fees</h2>';
        $input = '@counter-style Part {system:fixed;symbols:'.$symbols.'}'
            .'p::after{content:" " target-counter("#fees",page,Part)}';
        $literal = '<style>'.$css.'p::after{content:" C"}</style>'.$body;
        $expected = Pdf::html($literal);
        self::assertCount(3, $expected->papers);
        self::assertSame($expected->output(), Pdf::html('<style>'.$css.$input.'</style>'.$body)->output());
    }

    #[TestWith(['symbols:甲', 'h2::before{content:target-counter("#x",page,Part)}'])]
    #[TestWith(['symbols:甲', 'h2{display:list-item;list-style-position:inside}h2::marker{content:target-counter("#x",page,Part)}'])]
    #[TestWith(['symbols:東京', '@page{@top-center{content:counter(page,Part)}}'])]
    #[TestWith(['symbols:"🌱"', 'h2::after{content:counter(n,Part)}'])]
    #[TestWith(['symbols:\7ae0', 'h2::before{content:target-counter("#x",n,Part)}'])]
    #[TestWith(['symbols:甲', 'h2{string-set:Label counter(n,Part)}@page{@top-left{content:string(Label)}}'])]
    #[TestWith(['symbols:甲', 'h2{display:list-item;list-style:Part inside}'])]
    #[TestWith(['symbols:X;prefix:\0', 'h2{display:list-item;list-style:Part inside}'])]
    #[TestWith(['system:extends decimal;pad:2 \7ae0', '@page{@top-left{content:counter(page,Part)}}'])]
    #[TestWith(['system:extends decimal;negative:\1f', 'h2{counter-set:n -1}h2::after{content:counter(n,Part)}'])]
    #[TestWith(['system:fixed 2;symbols:A;fallback:Base', '@page{@top-left{content:counter(page,Part)}}'])]
    public function testGalleyRejectsUnsupportedCharactersInPrintedCounters(string $rule, string $css): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pdf::html('<style>@counter-style Base {symbols:甲}@counter-style Part {'.$rule.'}'
            .'h2{counter-set:n 1}'.$css.'</style><h2 id="x">Orders</h2>');
    }
}
