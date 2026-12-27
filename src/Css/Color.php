<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use LogicException;

final class Color
{
    private const array PREDEFINED = [
        'srgb', 'srgb-linear', 'display-p3', 'display-p3-linear', 'a98-rgb', 'prophoto-rgb', 'rec2020',
        'xyz', 'xyz-d50', 'xyz-d65',
    ];
    private const array HUE_OFFSETS = [0, 240, 120];
    private const string CONTRAST_CURRENT = 'contrast-color(currentcolor)';
    private const string DOUBLE_CONTRAST_CURRENT = 'contrast-color(contrast-color(currentcolor))';

    // Use a significant digit limit to keep exact multiplication near a rounding boundary tractable.
    private const int MAX_COMPONENT_DIGITS = 1024;

    public const string BLACK = '000000';
    public const string CURRENT = 'currentcolor';
    public const string TRANSPARENT = 'transparent';
    public const string LINK_TEXT = '0000ff';
    public const string MARK = 'ffff00';

    private const array SYSTEM = [
        'canvas' => 'ffffff', 'canvastext' => self::BLACK,
        'linktext' => self::LINK_TEXT, 'visitedtext' => '551a8b', 'activetext' => 'cc0000',
        'buttonface' => 'efefef', 'buttontext' => self::BLACK, 'buttonborder' => '595959',
        'field' => 'ffffff', 'fieldtext' => self::BLACK, 'graytext' => '555555',
        'highlight' => 'b3d7ff', 'highlighttext' => self::BLACK,
        'selecteditem' => 'b3d7ff', 'selecteditemtext' => self::BLACK,
        'accentcolor' => 'b3d7ff', 'accentcolortext' => self::BLACK,
        'mark' => self::MARK, 'marktext' => self::BLACK,
    ];

    private const array SYSTEM_ALIASES = [
        'activeborder' => 'buttonborder',
        'activecaption' => 'canvas',
        'appworkspace' => 'canvas',
        'background' => 'canvas',
        'buttonhighlight' => 'buttonface',
        'buttonshadow' => 'buttonface',
        'captiontext' => 'canvastext',
        'inactiveborder' => 'buttonborder',
        'inactivecaption' => 'canvas',
        'inactivecaptiontext' => 'graytext',
        'infobackground' => 'canvas',
        'infotext' => 'canvastext',
        'menu' => 'canvas',
        'menutext' => 'canvastext',
        'scrollbar' => 'canvas',
        'threeddarkshadow' => 'buttonborder',
        'threedface' => 'buttonface',
        'threedhighlight' => 'buttonborder',
        'threedlightshadow' => 'buttonborder',
        'threedshadow' => 'buttonborder',
        'window' => 'canvas',
        'windowframe' => 'buttonborder',
        'windowtext' => 'canvastext',
    ];

    private const array NAMED = [
        'aliceblue' => 'f0f8ff', 'antiquewhite' => 'faebd7', 'aqua' => '00ffff',
        'aquamarine' => '7fffd4', 'azure' => 'f0ffff', 'beige' => 'f5f5dc',
        'bisque' => 'ffe4c4', 'black' => '000000', 'blanchedalmond' => 'ffebcd',
        'blue' => '0000ff', 'blueviolet' => '8a2be2', 'brown' => 'a52a2a',
        'burlywood' => 'deb887', 'cadetblue' => '5f9ea0', 'chartreuse' => '7fff00',
        'chocolate' => 'd2691e', 'coral' => 'ff7f50', 'cornflowerblue' => '6495ed',
        'cornsilk' => 'fff8dc', 'crimson' => 'dc143c', 'cyan' => '00ffff',
        'darkblue' => '00008b', 'darkcyan' => '008b8b', 'darkgoldenrod' => 'b8860b',
        'darkgray' => 'a9a9a9', 'darkgreen' => '006400', 'darkgrey' => 'a9a9a9',
        'darkkhaki' => 'bdb76b', 'darkmagenta' => '8b008b', 'darkolivegreen' => '556b2f',
        'darkorange' => 'ff8c00', 'darkorchid' => '9932cc', 'darkred' => '8b0000',
        'darksalmon' => 'e9967a', 'darkseagreen' => '8fbc8f', 'darkslateblue' => '483d8b',
        'darkslategray' => '2f4f4f', 'darkslategrey' => '2f4f4f', 'darkturquoise' => '00ced1',
        'darkviolet' => '9400d3', 'deeppink' => 'ff1493', 'deepskyblue' => '00bfff',
        'dimgray' => '696969', 'dimgrey' => '696969', 'dodgerblue' => '1e90ff',
        'firebrick' => 'b22222', 'floralwhite' => 'fffaf0', 'forestgreen' => '228b22',
        'fuchsia' => 'ff00ff', 'gainsboro' => 'dcdcdc', 'ghostwhite' => 'f8f8ff',
        'gold' => 'ffd700', 'goldenrod' => 'daa520', 'gray' => '808080',
        'green' => '008000', 'greenyellow' => 'adff2f', 'grey' => '808080',
        'honeydew' => 'f0fff0', 'hotpink' => 'ff69b4', 'indianred' => 'cd5c5c',
        'indigo' => '4b0082', 'ivory' => 'fffff0', 'khaki' => 'f0e68c',
        'lavender' => 'e6e6fa', 'lavenderblush' => 'fff0f5', 'lawngreen' => '7cfc00',
        'lemonchiffon' => 'fffacd', 'lightblue' => 'add8e6', 'lightcoral' => 'f08080',
        'lightcyan' => 'e0ffff', 'lightgoldenrodyellow' => 'fafad2', 'lightgray' => 'd3d3d3',
        'lightgreen' => '90ee90', 'lightgrey' => 'd3d3d3', 'lightpink' => 'ffb6c1',
        'lightsalmon' => 'ffa07a', 'lightseagreen' => '20b2aa', 'lightskyblue' => '87cefa',
        'lightslategray' => '778899', 'lightslategrey' => '778899', 'lightsteelblue' => 'b0c4de',
        'lightyellow' => 'ffffe0', 'lime' => '00ff00', 'limegreen' => '32cd32',
        'linen' => 'faf0e6', 'magenta' => 'ff00ff', 'maroon' => '800000',
        'mediumaquamarine' => '66cdaa', 'mediumblue' => '0000cd', 'mediumorchid' => 'ba55d3',
        'mediumpurple' => '9370db', 'mediumseagreen' => '3cb371', 'mediumslateblue' => '7b68ee',
        'mediumspringgreen' => '00fa9a', 'mediumturquoise' => '48d1cc', 'mediumvioletred' => 'c71585',
        'midnightblue' => '191970', 'mintcream' => 'f5fffa', 'mistyrose' => 'ffe4e1',
        'moccasin' => 'ffe4b5', 'navajowhite' => 'ffdead', 'navy' => '000080',
        'oldlace' => 'fdf5e6', 'olive' => '808000', 'olivedrab' => '6b8e23',
        'orange' => 'ffa500', 'orangered' => 'ff4500', 'orchid' => 'da70d6',
        'palegoldenrod' => 'eee8aa', 'palegreen' => '98fb98', 'paleturquoise' => 'afeeee',
        'palevioletred' => 'db7093', 'papayawhip' => 'ffefd5', 'peachpuff' => 'ffdab9',
        'peru' => 'cd853f', 'pink' => 'ffc0cb', 'plum' => 'dda0dd',
        'powderblue' => 'b0e0e6', 'purple' => '800080', 'rebeccapurple' => '663399',
        'red' => 'ff0000', 'rosybrown' => 'bc8f8f', 'royalblue' => '4169e1',
        'saddlebrown' => '8b4513', 'salmon' => 'fa8072', 'sandybrown' => 'f4a460',
        'seagreen' => '2e8b57', 'seashell' => 'fff5ee', 'sienna' => 'a0522d',
        'silver' => 'c0c0c0', 'skyblue' => '87ceeb', 'slateblue' => '6a5acd',
        'slategray' => '708090', 'slategrey' => '708090', 'snow' => 'fffafa',
        'springgreen' => '00ff7f', 'steelblue' => '4682b4', 'tan' => 'd2b48c',
        'teal' => '008080', 'thistle' => 'd8bfd8', 'tomato' => 'ff6347',
        'turquoise' => '40e0d0', 'violet' => 'ee82ee', 'wheat' => 'f5deb3',
        'white' => 'ffffff', 'whitesmoke' => 'f5f5f5', 'yellow' => 'ffff00',
        'yellowgreen' => '9acd32',
    ];

    public static function resolve(?string $color, string $inherited): string
    {
        if ($color !== null && str_contains($color, 'color-mix(')) {
            return self::composite($color, $inherited) ?? throw new LogicException();
        }

        return match ($color) {
            null, self::CURRENT => $inherited,
            self::CONTRAST_CURRENT => SrgbGamut::contrastColor($inherited),
            self::DOUBLE_CONTRAST_CURRENT => SrgbGamut::contrastColor($inherited) === self::BLACK ? 'ffffff' : self::BLACK,
            default => $color,
        };
    }

    private static function contrast(string $color): ?string
    {
        // Resolve `currentColor` after the cascade because nesting depth determines candidate parity.
        return match ($color) {
            self::TRANSPARENT => null,
            self::CURRENT, self::DOUBLE_CONTRAST_CURRENT => self::CONTRAST_CURRENT,
            self::CONTRAST_CURRENT => self::DOUBLE_CONTRAST_CURRENT,
            default => SrgbGamut::contrastColor($color),
        };
    }

    public static function parse(string $value): ?string
    {
        $color = self::parsePaint($value);

        return $color === self::TRANSPARENT ? null : $color;
    }

    public static function parsePaint(string $value): ?string
    {
        $value = strtolower($value);

        if (str_contains($value, 'color-mix(')) {
            // An inherited background uses the child's text color. A mix containing `currentColor` can be
            // resolved only after the cascade completes.
            $color = self::composite($value, self::BLACK);

            return $color !== null && $color !== self::TRANSPARENT && str_contains($value, self::CURRENT) ? $value : $color;
        }

        return str_starts_with($value, 'light-dark(') || str_starts_with($value, 'contrast-color(')
            ? self::composite($value, null) : self::simplePaint($value);
    }

    private static function composite(string $value, ?string $current): ?string
    {
        // Use a stack because nested calls must validate both branches independently.
        $whitespace = " \t\r\n\f";
        $offset = 0;
        $pending = [];
        while (true) {
            while (true) {
                $parent = end($pending);
                if ($parent instanceof ColorMix && !$parent->readPercentage($value, $offset)) {
                    return null;
                }
                if (!preg_match('/(light-dark|contrast-color|color-mix)\([ \t\r\n\f]*/A', $value, $function, 0, $offset)) {
                    break;
                }
                $offset += strlen($function[0]);
                if ($function[1] === 'color-mix') {
                    if (!preg_match('/in[ \t\r\n\f]++srgb[ \t\r\n\f]*+,[ \t\r\n\f]*+/A', $value, $space, 0, $offset)) {
                        return null;
                    }
                    $offset += strlen($space[0]);
                    $pending[] = new ColorMix();
                } else {
                    $pending[] = $function[1];
                }
            }
            $start = $offset;
            $offset += strcspn($value, '(),'.$whitespace, $offset);
            if (($value[$offset] ?? '') === '(') {
                $offset = Tokenizer::functionEnd($value, $offset);
                if ($offset === null) {
                    return null;
                }
            }
            $token = substr($value, $start, $offset - $start);
            $color = $current === null ? self::simplePaint($token) : self::mixInput($token, $current);
            if ($color === null) {
                return null;
            }

            while ($pending !== []) {
                $offset += strspn($value, $whitespace, $offset);
                $parent = array_pop($pending);
                if ($parent instanceof ColorMix) {
                    if (!$parent->readPercentage($value, $offset) || !$parent->add($color)) {
                        return null;
                    }
                    $delimiter = $value[$offset] ?? '';
                    ++$offset;
                    if ($delimiter === ',') {
                        $pending[] = $parent;
                        $offset += strspn($value, $whitespace, $offset);
                        continue 2;
                    }
                    if ($delimiter !== ')' || ($color = $parent->result()) === null) {
                        return null;
                    }
                    continue;
                }
                $expected = $parent === 'light-dark' ? ',' : ')';
                if (($value[$offset] ?? '') !== $expected) {
                    return null;
                }
                ++$offset;
                if ($parent === 'light-dark') {
                    $pending[] = $color;
                    $offset += strspn($value, $whitespace, $offset);
                    continue 2;
                }
                $color = $parent === 'contrast-color' ? self::contrast(self::paintValue($color)) : $parent;
                if ($color === null) {
                    return null;
                }
            }

            return $offset === strlen($value) ? self::paintValue($color) : null;
        }
    }

    // Keep fractional channel values through the last mix. Rounding a nested mix can change the printed color
    // by one channel value.
    private static function paintValue(array|string $color): string
    {
        return is_array($color) ? sprintf('%02x%02x%02x', ...array_map(round(...), $color)) : $color;
    }

    private static function mixInput(string $token, string $current): array|string|null
    {
        if ($token === self::CURRENT) {
            return $current;
        }
        if (!str_contains($token, '(')) {
            return self::simplePaint($token);
        }
        if (!preg_match('/\A(rgba?\(|color\([ \t\r\n\f]*srgb[ \t\r\n\f]++)([^()]*+)\)\z/', $token, $match)) {
            return null;
        }
        $normalized = str_starts_with($match[1], 'color');
        $model = $normalized ? 'srgb' : 'rgb';
        $parts = self::arguments($model, $match[2]);
        if ($parts === null) {
            return null;
        }
        [$channels, $legacy, $opacity] = $parts;
        $rgb = [];
        foreach ($channels as $channel) {
            $percent = str_ends_with($channel, '%');
            if (($legacy && $percent !== str_ends_with($channels[0], '%'))
                || !preg_match('/\A([+-]?'.LengthScale::NUMBER.')%?\z/', $channel, $number)) {
                return null;
            }
            $component = ColorDecimal::number($number[1]);
            if ($percent) {
                $component /= 100;
            }
            if ($normalized && ($component < 0 || $component > 1)) {
                return null;
            }
            $rgb[] = max(0, min(255, $percent || $normalized ? $component * 255 : $component));
        }

        return $opacity === 0 ? self::TRANSPARENT : $rgb;
    }

    private static function simplePaint(string $value): ?string
    {
        if ($value === self::CURRENT || $value === self::TRANSPARENT) {
            return $value;
        }
        if (preg_match('/\A(rgba?|hsla?|hwb|lab|oklab|lch|oklch)\(([^()]*+)\)\z/', $value, $function)) {
            $model = match ($function[1]) {
                'rgba' => 'rgb',
                'hsla' => 'hsl',
                default => $function[1],
            };

            return self::functional($model, $function[2]);
        }
        if (preg_match('/\Acolor\([ \t\r\n\f]*([a-z0-9-]++)[ \t\r\n\f]++([^()]*+)\)\z/', $value, $function)
            && in_array($function[1], self::PREDEFINED, true)) {
            return self::functional($function[1], $function[2]);
        }
        if (!str_starts_with($value, '#')) {
            return self::NAMED[$value] ?? self::SYSTEM[self::SYSTEM_ALIASES[$value] ?? $value] ?? null;
        }

        if (preg_match('/\A#(?:[0-9a-f]{3}0|[0-9a-f]{6}00)\z/', $value)) {
            return self::TRANSPARENT;
        }
        if (preg_match('/\A#([0-9a-f]{6})(?:ff)?\z/', $value, $hex)) {
            return $hex[1];
        }
        if (preg_match('/\A#([0-9a-f]{3})f?\z/', $value, $hex)) {
            $rgb = $hex[1];

            return $rgb[0].$rgb[0].$rgb[1].$rgb[1].$rgb[2].$rgb[2];
        }

        return null;
    }

    private static function arguments(string $model, string $arguments): ?array
    {
        $trim = static fn (string $part): string => trim($part, " \t\r\n\f");
        $legacy = str_contains($arguments, ',');
        if ($legacy) {
            if ($model !== 'rgb' && $model !== 'hsl') {
                return null;
            }
            $channels = array_map($trim, explode(',', $arguments, 5));
            $alpha = count($channels) === 4 ? array_pop($channels) : null;
        } else {
            $parts = explode('/', $arguments, 2);
            $channels = preg_split('/[ \t\r\n\f]+/', $parts[0], 4, PREG_SPLIT_NO_EMPTY);
            $alpha = isset($parts[1]) ? $trim($parts[1]) : null;
        }
        $opacity = match (true) {
            $alpha === null => 255,
            !$legacy && $alpha === 'none' => 0,
            default => self::component($alpha, alpha: true),
        };
        return count($channels) === 3 && $opacity !== null ? [$channels, $legacy, $opacity] : null;
    }

    private static function functional(string $model, string $arguments): ?string
    {
        $parts = self::arguments($model, $arguments);
        if ($parts === null) {
            return null;
        }
        [$channels, $legacy, $opacity] = $parts;
        $color = self::channels($model, $channels, $legacy);

        return $color !== null && $opacity === 0 ? self::TRANSPARENT : $color;
    }

    private static function channels(string $model, array $channels, bool $legacy): ?string
    {
        if ($model === 'rgb') {
            return self::rgb($channels, $legacy);
        }

        $values = [];
        foreach ($channels as $index => $channel) {
            $value = self::coordinate($channel, $model, $index, $legacy);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }
        if ($model === 'lch' || $model === 'oklch') {
            [$lightness, $chroma, $hue] = $values;

            return SrgbGamut::lab(self::polarToLab($lightness, max(0, $chroma), $hue), $model === 'oklch');
        }
        if ($model === 'lab' || $model === 'oklab') {
            return SrgbGamut::lab($values, $model === 'oklab');
        }
        if (($model === 'display-p3' || $model === 'display-p3-linear')
            && $values[0] === $values[1] && $values[1] === $values[2]) {
            // Keep the original decimals for neutral grays because Display P3 and sRGB use the same white
            // point and transfer curve, and rounding twice shifts their channels.
            $model = $model === 'display-p3' ? 'srgb' : 'srgb-linear';
        }
        if ($model === 'srgb') {
            return SrgbGamut::map($values, static fn () => self::rgb($channels, false, normalized: true));
        }
        if ($model === 'srgb-linear') {
            return SrgbGamut::mapLinear($values, static fn (array $rgb) => self::roundedBytes($rgb,
                static fn (int $index, int $lower) => ColorDecimal::linearRoundsUp($channels[$index], $lower)));
        }
        if (in_array($model, self::PREDEFINED, true)) {
            return SrgbGamut::predefined($model, $values);
        }
        if ($model === 'hwb') {
            return self::hueColor(self::hwb($values), $channels, ColorDecimal::hwbRoundsUp(...));
        }
        // CSS Color 4 §7.1 sets a minimum saturation of zero and allows values above 100%, which can affect every RGB channel.
        if ($values[1] <= 0 && !preg_match('/^\+?[0.]*[1-9]/', $channels[1])) {
            $lightness = $channels[2];
            $gray = $lightness === 'none' || str_ends_with($lightness, '%') ? $lightness : $lightness.'%';

            return self::rgb([$gray, $gray, $gray], false);
        }

        return self::hueColor(self::hsl($values, $channels), $channels, ColorDecimal::hslRoundsUp(...));
    }

    private static function polarToLab(float $lightness, float $chroma, float $hue): array
    {
        // Quarter-turn hues must use exact axis coordinates.
        return match ($hue) {
            0.0, 360.0 => [$lightness, $chroma, 0],
            90.0 => [$lightness, 0, $chroma],
            180.0 => [$lightness, -$chroma, 0],
            270.0 => [$lightness, 0, -$chroma],
            default => [$lightness, $chroma * cos(deg2rad($hue)), $chroma * sin(deg2rad($hue))],
        };
    }

    private static function hueColor(array $rgb, array $channels, callable $roundsUp): ?string
    {
        return SrgbGamut::map($rgb, static fn () => self::roundedBytes($rgb,
            static fn (int $index, int $lower) => $roundsUp($channels, self::HUE_OFFSETS[$index], $lower)));
    }

    private static function roundedBytes(array $rgb, callable $roundsUp): string
    {
        $hex = '';
        foreach ($rgb as $index => $channel) {
            $byte = min(1, max(0, $channel)) * 255;
            $lower = intval($byte);
            // Use the original decimal near a half-byte boundary to avoid rounding the converted value twice.
            if (abs($byte - $lower - 0.5) < 1e-9) {
                $byte = $roundsUp($index, $lower) ? $lower + 1 : $lower;
            }
            $hex .= sprintf('%02x', round($byte));
        }

        return $hex;
    }

    private static function rgb(array $channels, bool $legacy, bool $normalized = false): ?string
    {
        $hex = '';
        foreach ($channels as $channel) {
            if ($legacy && str_ends_with($channel, '%') !== str_ends_with($channels[0], '%')) {
                return null;
            }
            $byte = !$legacy && $channel === 'none' ? 0 : self::component($channel, normalized: $normalized);
            if ($byte === null) {
                return null;
            }
            $hex .= sprintf('%02x', $byte);
        }

        return $hex;
    }

    private static function decimalFits(string $number): bool
    {
        [$mantissa, $exponent] = array_pad(explode('e', $number, 2), 2, '0');
        $digits = trim(str_replace('.', '', ltrim($mantissa, '+-')), '0');

        // The exponent limit prevents integer overflow in digit indices.
        return strlen($digits) <= self::MAX_COMPONENT_DIGITS && $exponent >= -intdiv(PHP_INT_MAX, 2);
    }

    private static function coordinate(string $value, string $model, int $index, bool $legacy): ?float
    {
        if (!$legacy && $value === 'none') {
            return 0;
        }
        if (!preg_match('/\A([+-]?(?:\d++(?:\.\d++)?|\.\d++)(?:e[+-]?\d++)?)(deg|grad|rad|turn|%)?\z/', $value, $parts)) {
            return null;
        }
        if (($model === 'hwb' || $model === 'srgb-linear' || $model === 'display-p3-linear') && !self::decimalFits($parts[1])) {
            return null;
        }
        $number = ColorDecimal::number($parts[1]);
        if (!is_finite($number)) {
            return null;
        }
        $unit = $parts[2] ?? '';
        $polar = $model === 'lch' || $model === 'oklch';
        if (($polar && $index === 2) || (($model === 'hsl' || $model === 'hwb') && $index === 0)) {
            return self::hue($value, $number, $unit);
        }
        if ($unit !== '%') {
            return !$legacy && $unit === '' ? $number : null;
        }

        return match ($model) {
            'lab' => $index === 0 ? $number : $number * 1.25,
            'lch' => $index === 0 ? $number : $number * 1.5,
            'oklab', 'oklch' => $number / ($index === 0 ? 100 : 250),
            'hsl', 'hwb' => $number,
            default => $number / 100,
        };
    }

    private static function hue(string $value, float $number, string $unit): ?float
    {
        if ($unit === '%') {
            return null;
        }
        if ($number === 0.0 || (($unit === '' || $unit === 'deg') && abs($number) < 360)) {
            return $number < 0 ? $number + 360 : $number;
        }

        return ColorDecimal::degrees($value);
    }

    private static function hueFactor(float $hue, int $offset): float
    {
        $k = fmod($offset + $hue, 360);

        return max(-30, min($k - 90, 270 - $k, 30));
    }

    private static function hsl(array $values, array $channels): array
    {
        [$hue, $saturation, $lightness] = $values;
        // CSS HSL saturation can exceed 100% by enough to make even a tiny
        // difference from 100% lightness visible.
        $amplitude = $saturation > 100
            ? ColorDecimal::normalizedAmplitude($channels)
            : ($saturation / 100) * (min($lightness, 100 - $lightness) / 100);
        $rgb = [];
        foreach (self::HUE_OFFSETS as $offset) {
            $factor = self::hueFactor($hue, $offset) / 30;
            $rgb[] = $lightness / 100 - $amplitude * $factor;
        }

        return $rgb;
    }

    private static function hwb(array $values): array
    {
        [$hue, $white, $black] = $values;
        // The gray ratio and every hue mixture clip to the same endpoint here.
        // Large inputs of opposite signs can cancel to zero in floating point
        // even when their exact sum is nonzero.
        if ($white >= 100 && $black <= 0) {
            return [1, 1, 1];
        }
        if ($black >= 100 && $white <= 0) {
            return [0, 0, 0];
        }

        $halfTotal = $white / 2 + $black / 2;
        if ($halfTotal >= 50) {
            $gray = min(1, max(0, ($white / 2) / $halfTotal));

            return [$gray, $gray, $gray];
        }

        $rgb = [];
        foreach (self::HUE_OFFSETS as $offset) {
            $weight = (30 - self::hueFactor($hue, $offset)) / 60;
            $rgb[] = ((1 - $weight) * $white + $weight * (100 - $black)) / 100;
        }

        return $rgb;
    }

    private static function component(string $value, bool $alpha = false, bool $normalized = false): ?int
    {
        if (!preg_match('/\A([+-]?)(\d*+)(?:\.(\d++))?(?:e([+-]?\d++))?(%?)\z/', $value, $number)) {
            return null;
        }
        [, $sign, $whole, $fraction, $exponent, $unit] = $number;
        if ($whole === '' && $fraction === '') {
            return null;
        }

        // Floating-point rounding can make a fractional alpha equal to 1 or shift a color channel by one.
        $digits = ltrim($whole.$fraction, '0');
        if ($sign === '-' || $digits === '') {
            return 0;
        }
        // In PHP 8.4 through 8.6, intval() returns 0 for an exponent of 309 nines.
        if (strlen(ltrim($exponent, '+-0')) > strlen(strval(PHP_INT_MAX))) {
            return str_starts_with($exponent, '-') ? ($alpha ? null : 0) : 255;
        }
        $point = strlen($digits) - strlen($fraction) + intval($exponent);
        if ($alpha) {
            return $point > ($unit === '%' ? 2 : 0) ? 255 : null;
        }
        if ($normalized && $unit === '') {
            $point += 2;
            $unit = '%';
        }
        if ($point < 0) {
            return 0;
        }
        if ($point > ($unit === '%' ? 2 : 3)) {
            return 255;
        }

        $digits = str_pad($digits, $point, '0');
        $integer = intval(substr($digits, 0, $point));
        if ($unit !== '%') {
            return min(255, $integer + (($digits[$point] ?? '0') >= '5' ? 1 : 0));
        }

        // Only a carry from the fractional digits can affect rounding after division by 100.
        $carry = 0;
        for ($i = strlen($digits) - 1; $i >= $point; --$i) {
            $carry = intdiv($carry + 255 * intval($digits[$i]), 10);
        }

        return intdiv($integer * 255 + $carry + 50, 100);
    }
}
