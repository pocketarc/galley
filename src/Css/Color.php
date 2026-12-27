<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use LogicException;

final class Color
{
    private const string COLOR_FUNCTION = '/\Acolor\(\s*([a-z0-9-]++)\s++(.*)\)\z/s';
    public const array PREDEFINED = [
        'srgb', 'srgb-linear', 'display-p3', 'display-p3-linear', 'a98-rgb', 'prophoto-rgb', 'rec2020',
        'xyz', 'xyz-d50', 'xyz-d65',
    ];
    private const string CONTRAST_CURRENT = 'contrast-color(currentcolor)';
    private const string DOUBLE_CONTRAST_CURRENT = 'contrast-color(contrast-color(currentcolor))';

    // Use a significant digit limit to keep exact multiplication near a rounding boundary tractable.
    private const int MAX_COMPONENT_DIGITS = 1024;

    public const string BLACK = '000000';
    public const string CURRENT = 'currentcolor';
    public const string TRANSPARENT = 'transparent';
    public const string LINK_TEXT = '0000ff';
    public const string ACCENT = 'b3d7ff';
    public const string MARK = 'ffff00';

    private const array SYSTEM = [
        'canvas' => 'ffffff', 'canvastext' => self::BLACK,
        'linktext' => self::LINK_TEXT, 'visitedtext' => '551a8b', 'activetext' => 'cc0000',
        'buttonface' => 'efefef', 'buttontext' => self::BLACK, 'buttonborder' => '595959',
        'field' => 'ffffff', 'fieldtext' => self::BLACK, 'graytext' => '555555',
        'highlight' => 'b3d7ff', 'highlighttext' => self::BLACK,
        'selecteditem' => 'b3d7ff', 'selecteditemtext' => self::BLACK,
        'accentcolor' => self::ACCENT, 'accentcolortext' => self::BLACK,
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

    public static function hasTransparency(string $resolved): bool
    {
        return $resolved === self::TRANSPARENT || strlen($resolved) === 8;
    }

    public static function resolve(?string $color, string $inherited): string
    {
        if ($color !== null && str_contains($color, 'color-mix(')) {
            return self::composite($color, $inherited, partial: true) ?? throw new LogicException();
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

    public static function paintToken(string $value, bool $partial = true): string|FontRelativeColor|null
    {
        $value = self::normalizeComments(strtolower($value));
        $color = $partial ? self::parsePaint($value, partial: true) : self::parse($value);
        if ($color === null && str_contains($value, 'sign(') && str_contains($value, 'em')) {
            return FontRelativeColor::parse($value, $partial);
        }

        return $color;
    }

    public static function normalizeComments(string $value): string
    {
        // Tokens can be separated by CSS comments. Binary plus and minus in calculations must have spaces
        // around them.
        if (!str_contains($value, "\v") || preg_match('/color-mix\(|\([^()]*\(/i', $value)) {
            return $value;
        }

        return str_replace("\v", ' ', $value);
    }

    public static function parsePaint(string $value, bool $partial = false): ?string
    {
        $value = strtolower($value);

        if (str_contains($value, 'color-mix(')) {
            // An inherited background uses the child's text color. A mix containing `currentColor` can be
            // resolved only after the cascade completes.
            $color = self::composite($value, self::BLACK, $partial);

            return $color !== null && $color !== self::TRANSPARENT && str_contains($value, self::CURRENT) ? $value : $color;
        }

        return str_starts_with($value, 'light-dark(') || str_starts_with($value, 'contrast-color(')
            ? self::composite($value, null, $partial) : self::simplePaint($value, $partial);
    }

    private static function composite(string $value, ?string $current, bool $partial): ?string
    {
        // Use a stack because nested calls must validate both branches independently.
        $whitespace = " \t\r\n\f\v";
        $offset = 0;
        $pending = [];
        // Contrast calculations require an opaque background because the surrounding property can contain a
        // translucent color.
        $contrastDepth = 0;
        while (true) {
            while (true) {
                $parent = end($pending);
                if ($parent instanceof ColorMix && !$parent->readPercentage($value, $offset)) {
                    return null;
                }
                if (!preg_match('/(light-dark|contrast-color|color-mix)\(\s*/A', $value, $function, 0, $offset)) {
                    break;
                }
                $offset += strlen($function[0]);
                if ($function[1] === 'color-mix') {
                    $mix = ColorMix::read($value, $offset);
                    if ($mix === null) {
                        return null;
                    }
                    $pending[] = $mix;
                } else {
                    if ($function[1] === 'contrast-color') {
                        ++$contrastDepth;
                    }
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
            $token = self::normalizeComments(substr($value, $start, $offset - $start));
            $allowPartial = $partial && $contrastDepth === 0;
            $color = $current === null
                ? self::simplePaint($token, $allowPartial)
                : self::mixInput($token, $current, $allowPartial);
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
                    if ($delimiter !== ')' || ($color = $parent->result($partial && $contrastDepth === 0)) === null) {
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
                if ($parent === 'contrast-color') {
                    --$contrastDepth;
                    $color = self::contrast(self::paintValue($color));
                    if ($color === null) {
                        return null;
                    }
                } else {
                    $color = $parent;
                }
            }

            return $offset === strlen($value) ? self::paintValue($color) : null;
        }
    }

    // Keep fractional channel values through the last mix. Rounding a nested mix can change the printed color
    // by one channel value.
    private static function paintValue(ColorCoordinates|string $color): string
    {
        if (is_string($color)) {
            return $color;
        }
        $alpha = round($color->alpha ?? 0);
        if ($alpha === 0.0) {
            return self::TRANSPARENT;
        }

        return SrgbGamut::mixPaint($color->rgb).($alpha === 255.0 ? '' : sprintf('%02x', $alpha));
    }

    private static function colorFunction(string $value): ?array
    {
        if (preg_match('/\A(rgba?|hsla?|hwb|lab|oklab|lch|oklch)\((.*)\)\z/s', $value, $function)) {
            $model = match ($function[1]) {
                'rgba' => 'rgb',
                'hsla' => 'hsl',
                default => $function[1],
            };

            return [$model, $function[2]];
        }
        if (preg_match(self::COLOR_FUNCTION, $value, $function)
            && in_array($function[1], self::PREDEFINED, true)) {
            return [$function[1], $function[2]];
        }

        return null;
    }

    private static function mixInput(string $token, string $current, bool $partial): ColorCoordinates|string|null
    {
        if ($token === self::CURRENT) {
            return $current;
        }
        if (!str_contains($token, '(')) {
            $color = self::simplePaint($token, $partial);
            if ($color !== null && strlen($color) === 8) {
                return ColorCoordinates::hex(substr($color, 0, 6), hexdec(substr($color, 6)));
            }
            if ($color === self::TRANSPARENT && str_starts_with($token, '#')) {
                $opaque = self::simplePaint(substr($token, 0, strlen($token) === 5 ? 4 : 7));

                return $opaque === null ? null : ColorCoordinates::hex($opaque, 0);
            }

            return $color;
        }
        $function = self::colorFunction($token);
        if ($function === null) {
            return null;
        }
        [$model, $arguments] = $function;
        $parts = self::arguments($model, $arguments, $partial, mixing: true);
        if ($parts === null) {
            return null;
        }
        [$channels, $legacy, $opacity] = $parts;
        $values = self::coordinates($model, $channels, $legacy);
        if ($values === null) {
            return null;
        }
        if ($model === 'xyz') {
            $model = 'xyz-d65';
        } elseif ($model === 'rgb') {
            $model = 'srgb';
        } elseif ($model === 'srgb') {
            $values = array_map(static fn (float $value) => $value * 255, $values);
        } elseif ($model === 'hsl' || $model === 'hwb') {
            // Hue must remain the last interpolated component for every polar color space.
            [$hue, $first, $second] = $values;
            $values = [$model === 'hsl' ? max(0, $first) : $first, $second, $hue];
        } elseif (str_ends_with($model, 'lch') || str_ends_with($model, 'lab')) {
            $values[0] = min(str_starts_with($model, 'ok') ? 1 : 100, max(0, $values[0]));
            if (str_ends_with($model, 'lch')) {
                $values[1] = max(0, $values[1]);
            }
        }
        foreach ($channels as $index => $channel) {
            if ($channel === 'none') {
                $position = $model === 'hsl' || $model === 'hwb' ? ($index + 2) % 3 : $index;
                $values[$position] = null;
            }
        }

        return ColorCoordinates::from($model, $values, $opacity, $channels);
    }

    private static function simplePaint(string $value, bool $partial = false): ?string
    {
        if ($value === self::CURRENT || $value === self::TRANSPARENT) {
            return $value;
        }
        $function = self::colorFunction($value);
        if ($function !== null) {
            return self::functional($function[0], $function[1], partial: $partial);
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

        if ($partial && preg_match('/\A#([0-9a-f]{4}|[0-9a-f]{8})\z/', $value, $hex)) {
            $rgba = $hex[1];

            return strlen($rgba) === 8 ? $rgba : $rgba[0].$rgba[0].$rgba[1].$rgba[1].$rgba[2].$rgba[2].$rgba[3].$rgba[3];
        }

        return null;
    }

    private static function arguments(string $model, string $arguments, bool $partial, bool $mixing = false): ?array
    {
        $trim = static fn (string $part): string => trim($part, " \t\r\n\f");
        $legacy = str_contains($arguments, ',');
        if (str_contains($arguments, '(')) {
            $parts = ColorCalculation::split($model, $arguments);
            if ($parts === null) {
                return null;
            }
            [$channels, $legacy, $alpha] = $parts;
        } elseif ($legacy) {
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
        if (count($channels) !== 3) {
            return null;
        }
        if ($model === 'rgb' && $legacy) {
            if (in_array('none', $channels, true)) {
                return null;
            }
            $percent = ColorCalculation::isPercentage($channels[0]);
            if ($percent !== ColorCalculation::isPercentage($channels[1])
                || $percent !== ColorCalculation::isPercentage($channels[2])) {
                return null;
            }
        }
        if ($alpha instanceof ColorCalculation) {
            $opacity = $alpha->component($mixing, normalized: true, partial: $partial);

            return $opacity === null ? null : [$channels, $legacy, $opacity];
        }
        if (!$legacy && $alpha === 'none') {
            return [$channels, false, null];
        }
        if ($mixing && $partial && $alpha !== null) {
            if (!preg_match('/\A([+-]?'.LengthScale::NUMBER.')%?\z/', $alpha, $number)) {
                return null;
            }
            $fraction = ColorDecimal::number($number[1]) / (str_ends_with($alpha, '%') ? 100 : 1);

            return [$channels, $legacy, min(1, max(0, $fraction)) * 255];
        }
        $opacity = $alpha === null ? 255 : self::component($alpha, alpha: !$partial, normalized: $partial);

        return $opacity === null ? null : [$channels, $legacy, $opacity];
    }

    private static function functional(string $model, string $arguments, bool $partial): ?string
    {
        $parts = self::arguments($model, $arguments, $partial);
        if ($parts === null) {
            return null;
        }
        [$channels, $legacy, $opacity] = $parts;
        $color = self::channels($model, $channels, $legacy);

        if ($color === null || $opacity === 255) {
            return $color;
        }

        return $opacity === 0 || $opacity === null ? self::TRANSPARENT : $color.sprintf('%02x', $opacity);
    }

    private static function channels(string $model, array $channels, bool $legacy): ?string
    {
        if ($model === 'rgb') {
            return self::rgb($channels);
        }

        $values = self::coordinates($model, $channels, $legacy);
        if ($values === null) {
            return null;
        }
        if ($model === 'lch' || $model === 'oklch') {
            [$lightness, $chroma, $hue] = $values;

            return SrgbGamut::lab(SrgbGamut::polarToLab($lightness, max(0, $chroma), $hue), $model === 'oklch');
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
            return SrgbGamut::map($values, static fn () => self::rgb($channels, normalized: true));
        }
        if ($model === 'srgb-linear') {
            return SrgbGamut::mapLinear($values, static fn (array $rgb) => self::roundedBytes($rgb,
                static fn (int $index, int $lower) => ColorDecimal::linearRoundsUp($channels[$index], $lower)));
        }
        if (in_array($model, self::PREDEFINED, true)) {
            return SrgbGamut::predefined($model, $values);
        }
        if ($model === 'hwb') {
            return self::hueColor(SrgbHue::hwb($values), $channels, ColorDecimal::hwbRoundsUp(...));
        }
        // CSS Color 4 §7.1 sets a minimum saturation of zero and allows values above 100%, which can affect every RGB channel.
        if ($values[1] <= 0 && ($channels[1] instanceof ColorCalculation || !preg_match('/^\+?[0.]*[1-9]/', $channels[1]))) {
            $lightness = $channels[2];
            $gray = match (true) {
                $lightness instanceof ColorCalculation => $lightness->asPercentage(),
                $lightness === 'none', str_ends_with($lightness, '%') => $lightness,
                default => $lightness.'%',
            };

            return self::rgb([$gray, $gray, $gray]);
        }

        return self::hueColor(SrgbHue::hsl($values, $channels), $channels, ColorDecimal::hslRoundsUp(...));
    }

    private static function hueColor(array $rgb, array $channels, callable $roundsUp): ?string
    {
        return SrgbGamut::map($rgb, static fn () => self::roundedBytes($rgb,
            static fn (int $index, int $lower) => $roundsUp($channels, SrgbHue::OFFSETS[$index], $lower)));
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

    private static function rgb(array $channels, bool $normalized = false): ?string
    {
        $hex = '';
        foreach ($channels as $channel) {
            $byte = match (true) {
                $channel instanceof ColorCalculation => $channel->component(mixing: false, normalized: $normalized),
                $channel === 'none' => 0,
                default => self::component($channel, normalized: $normalized),
            };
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

    private static function coordinates(string $model, array $channels, bool $legacy): ?array
    {
        $values = [];
        foreach ($channels as $index => $channel) {
            if (!$legacy && $channel === 'none') {
                $values[] = 0;
                continue;
            }
            if ($model === 'rgb') {
                if ($channel instanceof ColorCalculation) {
                    $values[] = $channel->component(mixing: true);
                    continue;
                }
                $percent = str_ends_with($channel, '%');
                if (!preg_match('/\A([+-]?'.LengthScale::NUMBER.')%?\z/', $channel, $number)) {
                    return null;
                }
                $value = ColorDecimal::number($number[1]);
                $values[] = max(0, min(255, $percent ? $value / 100 * 255 : $value));
                continue;
            }
            if ($channel instanceof LengthScale) {
                $degrees = $channel->sign * $channel->numerator / $channel->denominator;
                $degrees = $degrees < 0 ? $degrees + 360 : $degrees;
                $values[] = $degrees === 360.0 ? 0 : $degrees;
                continue;
            }
            $value = self::coordinate($channel, $model, $index, $legacy);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }

    private static function coordinate(string|ColorCalculation $value, string $model, int $index, bool $legacy): ?float
    {
        if ($value instanceof ColorCalculation) {
            if ($legacy && !$value->percent) {
                return null;
            }
            $scale = $value->value;
            $number = $scale->sign * $scale->numerator / $scale->denominator;

            return $value->percent ? self::percentage($number, $model, $index) : $number;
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

        return self::percentage($number, $model, $index);
    }

    private static function percentage(float $number, string $model, int $index): float
    {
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
