<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;

enum CounterStyle: string
{
    case Decimal = 'decimal';
    case LeadingZero = 'decimal-leading-zero';
    case LowerRoman = 'lower-roman';
    case UpperRoman = 'upper-roman';
    case LowerAlpha = 'lower-alpha';
    case UpperAlpha = 'upper-alpha';

    public const array ROMAN = [
        1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
        100 => 'C', 90 => 'XC', 50 => 'L', 40 => 'XL',
        10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I',
    ];

    private const array LATIN = ['lower-latin' => 'lower-alpha', 'upper-latin' => 'upper-alpha'];

    private const array PREDEFINED = [
        'decimal', 'decimal-leading-zero', 'arabic-indic', 'armenian', 'upper-armenian', 'lower-armenian',
        'bengali', 'cambodian', 'khmer', 'cjk-decimal', 'devanagari', 'georgian', 'gujarati', 'gurmukhi',
        'hebrew', 'kannada', 'lao', 'malayalam', 'mongolian', 'myanmar', 'oriya', 'persian', 'lower-roman',
        'upper-roman', 'tamil', 'telugu', 'thai', 'tibetan', 'lower-alpha', 'lower-latin', 'upper-alpha',
        'upper-latin', 'lower-greek', 'hiragana', 'hiragana-iroha', 'katakana', 'katakana-iroha', 'disc',
        'circle', 'square', 'disclosure-open', 'disclosure-closed', 'cjk-earthly-branch', 'cjk-heavenly-stem',
        'japanese', 'japanese-formal', 'korean-hangul', 'korean-hanja', 'korean-hanja-formal', 'simp-chinese',
        'simp-chinese-formal', 'trad-chinese', 'trad-chinese-formal', 'ethiopic-numeric', 'nko-ordinal',
    ];

    public static function key(string $name): string
    {
        $lower = strtolower($name);

        return match ($lower) {
            'japanese-informal' => 'japanese',
            'korean-hangul-formal' => 'korean-hangul',
            'korean-hanja-informal' => 'korean-hanja',
            'simp-chinese-informal' => 'simp-chinese',
            'trad-chinese-informal', 'cjk-ideographic' => 'trad-chinese',
            default => in_array($lower, self::PREDEFINED, true) ? $lower : $name,
        };
    }

    public static function referenceName(string $name, array $definedStyles): string
    {
        $name = self::key($name);
        if (!isset($definedStyles[$name]) && in_array($name, self::PREDEFINED, true)
            && self::tryFrom(self::LATIN[$name] ?? $name) === null) {
            throw new InvalidArgumentException("Galley does not support the predefined counter style \"{$name}\".");
        }

        return $name;
    }

    public static function resolveName(string $name, array $styles): string
    {
        $name = self::referenceName($name, $styles);

        return isset($styles[$name]) ? $name : (self::LATIN[$name] ?? $name);
    }

    public static function resolve(string $name, array $styles, array $strings = []): self|CounterSymbols|null
    {
        $style = self::parse($name, $styles) ?? CounterSymbols::parse($name, $strings);

        return $style instanceof CounterSymbols ? $style->withFallbacks($styles) : $style;
    }

    public static function parse(string $name, array $styles = []): self|CounterSymbols|null
    {
        $name = self::resolveName($name, $styles);

        return $styles[$name] ?? self::tryFrom($name);
    }

    public function format(int $number): string
    {
        return match ($this) {
            self::Decimal => strval($number),
            self::LeadingZero => str_pad(strval($number), 2, '0', STR_PAD_LEFT),
            self::LowerRoman => strtolower(self::roman($number)),
            self::UpperRoman => self::roman($number),
            self::LowerAlpha => strtolower(self::letters($number)),
            self::UpperAlpha => self::letters($number),
        };
    }

    private static function roman(int $number): string
    {
        if ($number < 1 || $number > 3999) {
            return strval($number);
        }

        $text = '';
        foreach (self::ROMAN as $value => $symbol) {
            while ($number >= $value) {
                $text .= $symbol;
                $number -= $value;
            }
        }

        return $text;
    }

    private static function letters(int $number): string
    {
        if ($number < 1) {
            return strval($number);
        }

        $text = '';
        while ($number > 0) {
            --$number;
            $text = chr(65 + $number % 26).$text;
            $number = intdiv($number, 26);
        }

        return $text;
    }
}
