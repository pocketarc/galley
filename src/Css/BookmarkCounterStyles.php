<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

final class BookmarkCounterStyles
{
    private const array DIGITS = [
        'arabic-indic' => '٠١٢٣٤٥٦٧٨٩',
        'bengali' => '০১২৩৪৫৬৭৮৯',
        'cambodian' => '០១២៣៤៥៦៧៨៩',
        'cjk-decimal' => '〇一二三四五六七八九',
        'devanagari' => '०१२३४५६७८९',
        'gujarati' => '૦૧૨૩૪૫૬૭૮૯',
        'gurmukhi' => '੦੧੨੩੪੫੬੭੮੯',
        'kannada' => '೦೧೨೩೪೫೬೭೮೯',
        'lao' => '໐໑໒໓໔໕໖໗໘໙',
        'malayalam' => '൦൧൨൩൪൫൬൭൮൯',
        'mongolian' => '᠐᠑᠒᠓᠔᠕᠖᠗᠘᠙',
        'myanmar' => '၀၁၂၃၄၅၆၇၈၉',
        'oriya' => '୦୧୨୩୪୫୬୭୮୯',
        'persian' => '۰۱۲۳۴۵۶۷۸۹',
        'tamil' => '௦௧௨௩௪௫௬௭௮௯',
        'telugu' => '౦౧౨౩౪౫౬౭౮౯',
        'thai' => '๐๑๒๓๔๕๖๗๘๙',
        'tibetan' => '༠༡༢༣༤༥༦༧༨༩',
    ];

    private const array ALPHABETIC = [
        'lower-greek' => 'αβγδεζηθικλμνξοπρστυφχψω',
        'hiragana' => 'あいうえおかきくけこさしすせそたちつてとなにぬねのはひふへほまみむめもやゆよらりるれろわゐゑをん',
        'hiragana-iroha' => 'いろはにほへとちりぬるをわかよたれそつねならむうゐのおくやまけふこえてあさきゆめみしゑひもせす',
        'katakana' => 'アイウエオカキクケコサシスセソタチツテトナニヌネノハヒフヘホマミムメモヤユヨラリルレロワヰヱヲン',
        'katakana-iroha' => 'イロハニホヘトチリヌルヲワカヨタレソツネナラムウヰノオクヤマケフコエテアサキユメミシヱヒモセス',
    ];

    private const array CYCLIC = [
        'disc' => '•',
        'circle' => '◦',
        'square' => '▪',
        'disclosure-open' => '▾',
        'disclosure-closed' => '▸',
    ];

    private const array FIXED = [
        'cjk-earthly-branch' => '子丑寅卯辰巳午未申酉戌亥',
        'cjk-heavenly-stem' => '甲乙丙丁戊己庚辛壬癸',
    ];

    private const array ADDITIVE = [
        'armenian' => [9999, [
            9000 => 'Ք', 8000 => 'Փ', 7000 => 'Ւ', 6000 => 'Ց', 5000 => 'Ր', 4000 => 'Տ', 3000 => 'Վ',
            2000 => 'Ս', 1000 => 'Ռ', 900 => 'Ջ', 800 => 'Պ', 700 => 'Չ', 600 => 'Ո', 500 => 'Շ', 400 => 'Ն',
            300 => 'Յ', 200 => 'Մ', 100 => 'Ճ', 90 => 'Ղ', 80 => 'Ձ', 70 => 'Հ', 60 => 'Կ', 50 => 'Ծ', 40 => 'Խ',
            30 => 'Լ', 20 => 'Ի', 10 => 'Ժ', 9 => 'Թ', 8 => 'Ը', 7 => 'Է', 6 => 'Զ', 5 => 'Ե', 4 => 'Դ',
            3 => 'Գ', 2 => 'Բ', 1 => 'Ա',
        ]],
        'lower-armenian' => [9999, [
            9000 => 'ք', 8000 => 'փ', 7000 => 'ւ', 6000 => 'ց', 5000 => 'ր', 4000 => 'տ', 3000 => 'վ',
            2000 => 'ս', 1000 => 'ռ', 900 => 'ջ', 800 => 'պ', 700 => 'չ', 600 => 'ո', 500 => 'շ', 400 => 'ն',
            300 => 'յ', 200 => 'մ', 100 => 'ճ', 90 => 'ղ', 80 => 'ձ', 70 => 'հ', 60 => 'կ', 50 => 'ծ', 40 => 'խ',
            30 => 'լ', 20 => 'ի', 10 => 'ժ', 9 => 'թ', 8 => 'ը', 7 => 'է', 6 => 'զ', 5 => 'ե', 4 => 'դ',
            3 => 'գ', 2 => 'բ', 1 => 'ա',
        ]],
        'georgian' => [19999, [
            10000 => 'ჵ', 9000 => 'ჰ', 8000 => 'ჯ', 7000 => 'ჴ', 6000 => 'ხ', 5000 => 'ჭ', 4000 => 'წ',
            3000 => 'ძ', 2000 => 'ც', 1000 => 'ჩ', 900 => 'შ', 800 => 'ყ', 700 => 'ღ', 600 => 'ქ', 500 => 'ფ',
            400 => 'ჳ', 300 => 'ტ', 200 => 'ს', 100 => 'რ', 90 => 'ჟ', 80 => 'პ', 70 => 'ო', 60 => 'ჲ',
            50 => 'ნ', 40 => 'მ', 30 => 'ლ', 20 => 'კ', 10 => 'ი', 9 => 'თ', 8 => 'ჱ', 7 => 'ზ', 6 => 'ვ',
            5 => 'ე', 4 => 'დ', 3 => 'გ', 2 => 'ბ', 1 => 'ა',
        ]],
        'hebrew' => [10999, [
            10000 => 'י׳', 9000 => 'ט׳', 8000 => 'ח׳', 7000 => 'ז׳', 6000 => 'ו׳', 5000 => 'ה׳', 4000 => 'ד׳',
            3000 => 'ג׳', 2000 => 'ב׳', 1000 => 'א׳', 400 => 'ת', 300 => 'ש', 200 => 'ר', 100 => 'ק', 90 => 'צ',
            80 => 'פ', 70 => 'ע', 60 => 'ס', 50 => 'נ', 40 => 'מ', 30 => 'ל', 20 => 'כ', 19 => 'יט', 18 => 'יח',
            17 => 'יז', 16 => 'טז', 15 => 'טו', 10 => 'י', 9 => 'ט', 8 => 'ח', 7 => 'ז', 6 => 'ו', 5 => 'ה',
            4 => 'ד', 3 => 'ג', 2 => 'ב', 1 => 'א',
        ]],
    ];

    private array $styles;

    public function __construct(private readonly array $rules = []) {}

    public function resolve(): array
    {
        static $defaults = self::defaults();
        if ($this->rules === []) {
            static $builtins = CounterExtension::resolve($defaults);

            return $builtins;
        }

        return $this->styles ??= CounterExtension::resolve($this->rules + $defaults);
    }

    private static function symbols(string $characters): array
    {
        return preg_split('//u', $characters, -1, PREG_SPLIT_NO_EMPTY);
    }

    private static function defaults(): array
    {
        $styles = [];
        foreach (self::DIGITS as $name => $digits) {
            $styles[$name] = CounterSymbols::create('numeric', self::symbols($digits),
                ranges: $name === 'cjk-decimal' ? [[0, PHP_INT_MAX]] : []);
        }
        foreach (self::ALPHABETIC as $name => $letters) {
            $styles[$name] = CounterSymbols::create('alphabetic', self::symbols($letters));
        }
        foreach (self::CYCLIC as $name => $symbol) {
            $styles[$name] = CounterSymbols::create('cyclic', [$symbol]);
        }
        foreach (self::FIXED as $name => $symbols) {
            $styles[$name] = CounterSymbols::create('fixed', self::symbols($symbols), fallback: 'cjk-decimal');
        }
        foreach (self::ADDITIVE as $name => [$maximum, $symbols]) {
            $styles[$name] = CounterSymbols::create('additive', $symbols, ranges: [[1, $maximum]]);
        }
        foreach (ComplexCounterStyle::cases() as $style) {
            $styles[$style->value] = CounterSymbols::complex($style);
        }
        $styles['upper-armenian'] = new CounterExtension('armenian', null, null, null, null, []);
        $styles['khmer'] = new CounterExtension('cambodian', null, null, null, null, []);

        return $styles;
    }
}
