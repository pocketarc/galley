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

    private array $styles;

    public function __construct(private readonly array $rules = []) {}

    public function resolve(): array
    {
        static $defaults = self::defaults();

        return $this->styles ??= CounterExtension::resolve($this->rules + $defaults);
    }

    private static function defaults(): array
    {
        $styles = [];
        foreach (self::DIGITS as $name => $digits) {
            $styles[$name] = CounterSymbols::create('numeric', preg_split('//u', $digits, -1, PREG_SPLIT_NO_EMPTY),
                ranges: $name === 'cjk-decimal' ? [[0, PHP_INT_MAX]] : []);
        }
        $styles['khmer'] = new CounterExtension('cambodian', null, null, null, null, []);

        return $styles;
    }
}
