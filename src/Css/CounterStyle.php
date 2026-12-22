<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum CounterStyle: string
{
    case Decimal = 'decimal';
    case LeadingZero = 'decimal-leading-zero';
    case LowerRoman = 'lower-roman';
    case UpperRoman = 'upper-roman';
    case LowerAlpha = 'lower-alpha';
    case UpperAlpha = 'upper-alpha';

    public static function parse(string $name): ?self
    {
        $name = strtolower($name);

        return match ($name) {
            'lower-latin' => self::LowerAlpha,
            'upper-latin' => self::UpperAlpha,
            default => self::tryFrom($name),
        };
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

        $symbols = [
            1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
            100 => 'C', 90 => 'XC', 50 => 'L', 40 => 'XL',
            10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I',
        ];
        $text = '';
        foreach ($symbols as $value => $symbol) {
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
