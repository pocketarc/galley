<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

enum ComplexCounterStyle: string
{
    case Japanese = 'japanese';
    case JapaneseFormal = 'japanese-formal';
    case KoreanHangul = 'korean-hangul';
    case KoreanHanja = 'korean-hanja';
    case KoreanHanjaFormal = 'korean-hanja-formal';
    case SimplifiedChinese = 'simp-chinese';
    case SimplifiedChineseFormal = 'simp-chinese-formal';
    case TraditionalChinese = 'trad-chinese';
    case TraditionalChineseFormal = 'trad-chinese-formal';
    case Ethiopic = 'ethiopic-numeric';
    case NkoOrdinal = 'nko-ordinal';

    private const array HAN = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九'];
    private const array NKO = ['߀', '߁', '߂', '߃', '߄', '߅', '߆', '߇', '߈', '߉'];
    private const array ETHIOPIC_TENS = ['', '፲', '፳', '፴', '፵', '፶', '፷', '፸', '፹', '፺'];
    private const array ETHIOPIC_UNITS = ['', '፩', '፪', '፫', '፬', '፭', '፮', '፯', '፰', '፱'];

    public function negative(): string
    {
        return match ($this) {
            self::Japanese, self::JapaneseFormal => 'マイナス',
            self::KoreanHangul, self::KoreanHanja, self::KoreanHanjaFormal => '마이너스 ',
            self::SimplifiedChinese, self::SimplifiedChineseFormal => '负',
            self::TraditionalChinese, self::TraditionalChineseFormal => '負',
            self::Ethiopic, self::NkoOrdinal => '-',
        };
    }

    public function fallback(): string
    {
        return match ($this) {
            self::Ethiopic, self::NkoOrdinal => 'decimal',
            default => 'cjk-decimal',
        };
    }

    public function initial(int $number): ?string
    {
        if ($this === self::NkoOrdinal) {
            $digits = strtr(ltrim(strval($number), '-'), self::NKO);

            return $digits.(abs($number % 10) === 1 ? "\u{0307}" : "\u{0323}");
        }
        if ($this === self::Ethiopic) {
            return $number > 0 ? self::ethiopic($number) : null;
        }

        // Mandatory longhand styles support up to four digits. Larger values, including extension values, use the fallback.
        if ($number < -9999 || $number > 9999) {
            return null;
        }

        return $this->longhand(abs($number));
    }

    private function longhand(int $number): string
    {
        $digits = match ($this) {
            self::Japanese => ['〇'] + self::HAN,
            self::JapaneseFormal => ['零', '壱', '弐', '参', '四', '伍', '六', '七', '八', '九'],
            self::KoreanHangul => ['영', '일', '이', '삼', '사', '오', '육', '칠', '팔', '구'],
            self::KoreanHanjaFormal => ['零', '壹', '貳', '參', '四', '五', '六', '七', '八', '九'],
            self::SimplifiedChineseFormal => ['零', '壹', '贰', '叁', '肆', '伍', '陆', '柒', '捌', '玖'],
            self::TraditionalChineseFormal => ['零', '壹', '貳', '參', '肆', '伍', '陸', '柒', '捌', '玖'],
            default => self::HAN,
        };
        if ($number < 10) {
            return $digits[$number];
        }
        $markers = match ($this) {
            self::JapaneseFormal => ['', '拾', '百', '阡'],
            self::KoreanHangul => ['', '십', '백', '천'],
            self::KoreanHanjaFormal => ['', '拾', '百', '仟'],
            self::SimplifiedChineseFormal, self::TraditionalChineseFormal => ['', '拾', '佰', '仟'],
            default => ['', '十', '百', '千'],
        };
        $omitOne = match ($this) {
            self::Japanese, self::KoreanHanja => true,
            self::SimplifiedChinese, self::TraditionalChinese => $number < 20,
            default => false,
        };
        $chinese = match ($this) {
            self::SimplifiedChinese, self::SimplifiedChineseFormal,
            self::TraditionalChinese, self::TraditionalChineseFormal => true,
            default => false,
        };

        $result = '';
        $zero = '';
        foreach ([1000, 100, 10, 1] as $index => $weight) {
            $digit = intdiv($number, $weight) % 10;
            if ($digit === 0) {
                if ($chinese && $result !== '') {
                    $zero = $digits[0];
                }
                continue;
            }
            $result .= $zero;
            $zero = '';
            if ($digit !== 1 || $weight === 1 || !$omitOne) {
                $result .= $digits[$digit];
            }
            $result .= $markers[3 - $index];
        }

        return $result;
    }

    private static function ethiopic(int $number): string
    {
        if ($number === 1) {
            return '፩';
        }

        // Ethiopic groups of two digits alternate between multiples of a hundred and multiples of ten thousand.
        // Empty groups can still contribute separators.
        $result = '';
        for ($index = 0; $number > 0; ++$index) {
            $group = $number % 100;
            $number = intdiv($number, 100);
            $odd = $index % 2 === 1;
            if ($odd && $group > 0) {
                $result = '፻'.$result;
            } elseif (!$odd && $index > 0) {
                $result = '፼'.$result;
            }
            if ($group === 0 || ($group === 1 && ($odd || $number === 0))) {
                continue;
            }
            $result = self::ETHIOPIC_TENS[intdiv($group, 10)].self::ETHIOPIC_UNITS[$group % 10].$result;
        }

        return $result;
    }
}
