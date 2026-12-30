<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\PageOrientation;

final class Declarations
{
    private const array WHITE_SPACE_COLLAPSE = ['collapse', 'preserve-breaks', 'preserve', 'break-spaces'];

    public const array BORDER_WIDTHS = [
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
    ];
    public const array BORDER_STYLES = [
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
    ];
    public const array BORDER_COLORS = [
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
    ];
    private const array OUTLINE_STYLES = ['solid', 'double', 'none'];
    private const array LINE_STYLES = [...self::OUTLINE_STYLES, 'hidden'];
    public const int MEDIUM_LINE_WIDTH_PX = 3;
    public const array FONT_LONGHANDS = [
        'font-style', 'font-weight', 'font-size', 'line-height', 'font-family',
    ];

    private const array BACKGROUND_PROPERTIES = ['background', 'background-color', 'background-clip'];
    private const array BACKGROUND_BOXES = ['border-box', 'padding-box', 'content-box'];

    private const array PAPER_SIZES = [
        'letter' => ['8.5in', '11in'],
        'legal' => ['8.5in', '14in'],
        'ledger' => ['11in', '17in'],
    ];

    private static function split(string $css): iterable
    {
        foreach (explode(';', $css) as $declaration) {
            $declaration = trim($declaration);
            if ($declaration === '') {
                continue;
            }
            if (!preg_match('/\A([a-z-]+)\s*:\s*([^!]+?)(?:\s*!\s*(important))?\z/i', $declaration, $parts)) {
                throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}.");
            }

            yield $declaration => [strtolower($parts[1]), trim($parts[2]), isset($parts[3])];
        }
    }

    public static function parse(
        string $css,
        bool $page = false,
        array $strings = [],
    ): array {
        $declarations = [];
        foreach (self::split($css) as $declaration => [$name, $value, $important]) {
            if ($name !== 'page' && !str_starts_with($name, 'counter-')) {
                $value = strtolower($value);
            }
            $defaults = self::textDefaults($name, $value, $page);
            if ($defaults !== null) {
                $properties = $defaults;
            } elseif ($name === 'display') {
                $properties = match (preg_replace('/\s+/', ' ', $value)) {
                    'none' => [$name => 'none'],
                    'block', 'flow', 'block flow', 'flow block' => [$name => 'block'],
                    'inline', 'inline flow', 'flow inline' => [$name => 'inline'],
                    default => [],
                };
                if ($page && $properties !== []) {
                    continue;
                }
            } elseif ($name === 'word-spacing' || $name === 'letter-spacing') {
                $spacing = self::textSpacing($value, viewport: !$page);
                $properties = $spacing === null ? [] : [$name => $spacing];
            } elseif ($name === 'text-underline-offset') {
                $properties = self::underlineOffset($value, viewport: !$page);
            } elseif ($name === 'text-transform') {
                $transform = TextTransform::tryFrom($value);
                $properties = $transform === null ? [] : [$name => $transform];
            } elseif (self::isFont($name)) {
                $properties = self::fontDeclarations($name, $value, $strings);
            } elseif (!$page && $name === 'bookmark-label') {
                $properties = self::bookmarkLabel($value, $strings);
            } elseif ($name === 'border' || str_starts_with($name, 'border-')) {
                $properties = self::borderOrOutline($name, $value, $page);
            } elseif ($name === 'color') {
                $color = Color::parse($value);
                $properties = $color === null ? [] : [$name => $color];
            } elseif (in_array($name, self::BACKGROUND_PROPERTIES, true)) {
                $properties = self::background($name, $value);
            } else {
                $properties = $page ? self::page($name, $value) : self::element($name, $value);
            }
            if ($properties === []) {
                throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}.");
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = [$property, $parsed, $important];
            }
        }

        return $declarations;
    }

    private static function expandSides(array $values): array
    {
        $top = $values[0];
        $right = $values[1] ?? $top;
        $bottom = $values[2] ?? $top;
        $left = $values[3] ?? $right;

        return [$top, $right, $bottom, $left];
    }

    private static function textDefaults(string $name, string $value, bool $page, bool $margin = false): ?array
    {
        if (!in_array($value, ['initial', 'inherit', 'unset'], true)) {
            return null;
        }

        // When 'inherit' wins the cascade, null defers the parent lookup until layout.
        $initial = $value === 'initial';
        $shared = match ($name) {
            'color' => [$name => $initial ? Color::BLACK : null],
            'text-transform' => [$name => $initial ? TextTransform::None : null],
            'word-spacing', 'letter-spacing' => [$name => $initial ? self::textSpacing('normal', viewport: false) : null],
            default => null,
        };
        if ($margin && $name === 'text-align') {
            return [$name => $initial ? TextAlign::Left : null];
        }
        if ($page || $shared !== null) {
            return $shared;
        }

        return match ($name) {
            'white-space' => ['white-space-collapse' => $initial ? 'collapse' : null, 'text-wrap-mode' => $initial ? false : null],
            'white-space-collapse' => [$name => $initial ? 'collapse' : null],
            'text-wrap', 'text-wrap-mode' => ['text-wrap-mode' => $initial ? false : null],
            'overflow-wrap', 'word-wrap' => ['overflow-wrap' => $initial ? 'normal' : null],
            'word-break' => [$name => $initial ? 'normal' : null],
            'line-break' => [$name => $initial ? false : null],
            'tab-size' => [$name => $initial ? Length::parse('8', unitless: true) : null],
            'text-indent' => [$name => $initial ? TextIndent::parse('0') : null],
            'text-justify' => [$name => $initial ? 'auto' : null],
            'text-align' => [
                'text-align-all' => $initial ? TextAlign::Left : null,
                'text-align-last' => $initial ? TextAlign::Auto : null,
            ],
            'text-align-all' => [$name => $initial ? TextAlign::Left : null],
            'text-align-last' => [$name => $initial ? TextAlign::Auto : null],
            'writing-mode' => [$name => $initial ? 'horizontal-tb' : null],
            'direction' => [$name => $initial ? 'ltr' : null],
            default => null,
        };
    }

    private static function textSpacing(string $value, bool $viewport): ?SignedLength
    {
        return SignedLength::parse($value === 'normal' ? '0' : $value, $viewport);
    }

    private static function underlineOffset(string $value, bool $viewport): array
    {
        $offset = match ($value) {
            'initial', 'auto' => 'auto',
            'inherit', 'unset' => 'inherit',
            default => SignedLength::parse($value, $viewport, percentage: true),
        };

        return $offset === null ? [] : ['text-underline-offset' => $offset];
    }

    private static function page(string $name, string $value): array
    {
        if ($name === 'outline-offset') {
            $offset = SignedLength::parse($value === 'initial' || $value === 'unset' ? '0' : $value, viewport: false);

            return $offset === null ? [] : [$name => $offset];
        }
        if ($name === 'outline' || str_starts_with($name, 'outline-')) {
            return self::borderOrOutline($name, $value, page: true);
        }
        if (in_array($name, ['counter-reset', 'counter-increment', 'counter-set'], true)) {
            $initial = $name === 'counter-increment' ? 1 : null;
            if (strtolower($value) === 'none') {
                return [$name => $initial];
            }
            if (preg_match('/\A(pages?)(?:(?:\s+|(?=\+))(\S+))?\z/', $value, $parts)) {
                $amount = isset($parts[2]) ? self::signedInteger($parts[2]) : ($initial ?? 0);
                if ($amount !== null) {
                    return [$name => $parts[1] === 'pages' ? $initial : $amount];
                }
            }

            throw new InvalidArgumentException('Galley does not support this page counter declaration.');
        }
        if ($name === 'width' || $name === 'height') {
            return self::pageDimension($name, $value);
        }
        if (preg_match('/\A(margin|padding)-(top|right|bottom|left)\z/', $name)) {
            $length = Length::parse($value, percentage: true);

            return $length === null ? [] : [$name => $length];
        }
        if ($name === 'margin' || $name === 'padding') {
            return self::sideLengths($name, $value);
        }
        if ($name === 'page-orientation') {
            $orientation = match ($value) {
                'initial', 'unset' => PageOrientation::Upright,
                default => PageOrientation::tryFrom($value),
            };

            return $orientation === null ? [] : [$name => $orientation];
        }
        if ($name === 'size') {
            return self::pageSize($value);
        }

        return [];
    }

    private static function pageDimension(string $name, string $value, bool $allowZero = false): array
    {
        if ($value === (str_starts_with($name, 'max-') ? 'none' : 'auto')) {
            return [$name => null];
        }
        $length = Length::parse($value, percentage: true);

        return $length === null || (!$allowZero && $length->isZero()) ? [] : [$name => $length];
    }

    private static function pageSize(string $value): array
    {
        if (in_array($value, ['auto', 'portrait', 'landscape'], true)) {
            return ['size' => $value];
        }
        $dimensions = preg_split('/\s+/', $value, 3);
        if (count($dimensions) > 2) {
            return [];
        }
        if (isset($dimensions[1]) && isset(self::PAPER_SIZES[$dimensions[1]])) {
            $dimensions = array_reverse($dimensions);
        }
        if (isset(self::PAPER_SIZES[$dimensions[0]])) {
            $orientation = $dimensions[1] ?? 'portrait';
            if (!in_array($orientation, ['portrait', 'landscape'], true)) {
                return [];
            }
            $size = self::PAPER_SIZES[$dimensions[0]];
            $dimensions = $orientation === 'landscape' ? array_reverse($size) : $size;
        }
        $width = Length::parse($dimensions[0]);
        $height = isset($dimensions[1]) ? Length::parse($dimensions[1]) : $width;
        if ($width === null || $width->isZero() || $height === null || $height->isZero()) {
            return [];
        }

        return ['size' => [$width, $height]];
    }

    public static function marginBox(string $box, string $css, array $strings): array
    {
        $declarations = [];
        foreach (self::split($css) as [$name, $value, $important]) {
            $defaults = self::textDefaults($name, strtolower($value), page: true, margin: true);
            if ($defaults !== null) {
                $properties = $defaults;
            } elseif (self::isFont($name)) {
                $properties = self::fontDeclarations($name, strtolower($value), $strings);
            } elseif (in_array($name, self::BACKGROUND_PROPERTIES, true)) {
                $properties = self::background($name, strtolower($value));
            } elseif ($name === 'border' || str_starts_with($name, 'border-')) {
                $properties = self::borderOrOutline($name, strtolower($value), page: true);
            } elseif ($name === 'outline' || str_starts_with($name, 'outline-')) {
                $properties = self::page($name, strtolower($value));
            } elseif (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
                $properties = self::spacing($parts[1], $parts[2] ?? null, strtolower($value), marginBox: true);
            } elseif ($name === 'text-underline-offset') {
                $properties = self::underlineOffset(strtolower($value), viewport: false);
            } elseif ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
                $properties = TextDecoration::parse($name, strtolower($value), viewport: false);
            } elseif ($name === 'box-sizing') {
                $properties = self::element($name, strtolower($value));
            } elseif (preg_match('/\A(?:(?:min|max)-)?(?:width|height)\z/', $name)) {
                $properties = self::pageDimension($name, strtolower($value), allowZero: true);
            } elseif ($name === 'content') {
                $properties = [$name => MarginContent::parse($value, $strings)];
            } else {
                $value = strtolower($value);
                $value = match ($name) {
                    'color' => Color::parse($value),
                    'text-align' => TextAlign::position($value),
                    'text-transform' => TextTransform::tryFrom($value),
                    'letter-spacing', 'word-spacing' => self::textSpacing($value, viewport: false),
                    'vertical-align' => in_array($value, ['top', 'middle', 'bottom'], true) ? $value : null,
                    'z-index' => in_array($value, ['auto', 'initial', 'unset', 'inherit'], true)
                        ? 0 : self::signedInteger($value),
                    default => null,
                };
                $properties = $value === null ? [] : [$name => $value];
            }
            if ($properties === []) {
                throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.');
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = ['@'.$box.'.'.$property, $parsed, $important];
            }
        }

        return $declarations;
    }

    private static function signedInteger(string $value): ?int
    {
        return preg_match('/\A[+-]?\d+\z/', $value) && $value >= -2147483648 && $value <= 2147483647
            ? intval($value) : null;
    }

    private static function isFont(string $name): bool
    {
        return $name === 'font' || in_array($name, self::FONT_LONGHANDS, true);
    }

    private static function fontDeclarations(string $name, string $value, array $strings): array
    {
        if (in_array($value, ['initial', 'inherit', 'unset'], true)) {
            // unset is equivalent to inherit only while every supported font
            // longhand inherits by default.
            return array_fill_keys($name === 'font' ? self::FONT_LONGHANDS : [$name],
                $value === 'unset' ? 'inherit' : $value);
        }
        if ($name === 'font') {
            return self::fontShorthand($value, $strings);
        }
        $property = self::fontProperty($name, $value, $strings);

        return $property === null ? [] : [$name => $property];
    }

    private static function fontToken(string $value, int &$offset): ?string
    {
        $pattern = <<<'REGEX'
            ~\G\s*(
                [a-z][a-z0-9_-]*+
                | [+-]? (?:\d++(?:\.\d++)?|\.\d++) (?:e[+-]?\d++)?
                  (?:%|(?:--|-?[a-z_])[a-z0-9_-]*+)?
            )\s*~x
            REGEX;
        if (!preg_match($pattern, $value, $match, 0, $offset)) {
            return null;
        }
        $offset += strlen($match[0]);

        return $match[1];
    }

    private static function fontShorthand(string $value, array $strings): array
    {
        $style = $weight = null;
        $offset = 0;
        // Before the font size, each `normal` can fill one unset slot for
        // style, variant, weight or width.
        for ($i = 0; $i <= 4; ++$i) {
            $part = self::fontToken($value, $offset);
            if ($part === null) {
                break;
            }
            if ($part === 'normal') {
                continue;
            }
            if ($style === null && ($slant = self::fontProperty('font-style', $part, $strings)) !== null) {
                $style = $slant;
                continue;
            }
            if ($weight === null && ($number = FontWeight::parse($part)) !== null) {
                $weight = $number;
                continue;
            }
            $size = self::fontProperty('font-size', $part, $strings);
            if ($size === null) {
                break;
            }
            $height = 'normal';
            if (($value[$offset] ?? '') === '/') {
                ++$offset;
                $part = self::fontToken($value, $offset);
                if ($part === null) {
                    break;
                }
                $height = self::fontProperty('line-height', $part, $strings);
                if ($height === null) {
                    break;
                }
            }

            return [
                'font-style' => $style ?? 'normal',
                'font-weight' => $weight ?? 'normal',
                'font-size' => $size,
                'line-height' => $height,
                'font-family' => self::fontProperty('font-family', substr($value, $offset), $strings),
            ];
        }

        throw new InvalidArgumentException('Unsupported CSS font shorthand.');
    }

    private static function fontProperty(string $name, string $value, array $strings): Font|FontSizeKeyword|string|Length|null
    {
        if ($name === 'font-size' || $name === 'line-height') {
            if ($name === 'font-size' && ($keyword = FontSizeKeyword::tryFrom($value)) !== null) {
                return $keyword;
            }
            if ($name === 'line-height' && $value === 'normal') {
                return $value;
            }
            $length = Length::parse($value, percentage: true, unitless: $name === 'line-height');

            return $length === null || $length->isZero() ? null : $length;
        }

        return match ($name) {
            'font-family' => self::fontFamily($value, $strings)
                ?? throw new InvalidArgumentException('Use a valid font-family list with at least one supported family.'),
            'font-style' => in_array($value, ['normal', 'italic', 'oblique'], true) ? $value : null,
            'font-weight' => FontWeight::parse($value),
            default => null,
        };
    }

    private static function fontFamily(string $value, array $strings): ?Font
    {
        $font = null;
        // A malformed entry invalidates the entire list, even after a match.
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            if (preg_match('/\A\x1f(\d+)\x1f\z/', $entry, $token) && isset($strings[$token[1]])) {
                // Quoted generic names such as "serif" are literal family names.
                $family = strtolower($strings[$token[1]]);
            } else {
                $words = preg_split('/\s+/', $entry);
                foreach ($words as $word) {
                    if (!preg_match('/\A(?:--|-?[a-z_])[a-z0-9_-]*\z/', $word)
                        || in_array($word, [
                            'initial', 'inherit', 'unset', 'revert', 'revert-layer', 'revert-rule', 'default',
                            'caption', 'icon', 'menu', 'message-box', 'small-caption', 'status-bar',
                        ], true)) {
                        return null;
                    }
                    if (count($words) > 1 && in_array($word, [
                        'serif', 'sans-serif', 'monospace', 'system-ui', 'cursive', 'fantasy', 'math', 'emoji',
                        'ui-serif', 'ui-sans-serif', 'ui-monospace', 'ui-rounded',
                    ], true)) {
                        return null;
                    }
                }
                $family = match ($entry) {
                    'monospace' => 'courier',
                    'serif' => 'times',
                    'sans-serif' => 'helvetica',
                    default => implode(' ', $words),
                };
            }
            $font ??= match ($family) {
                'courier' => Font::Courier,
                'times', 'times roman', 'times-roman' => Font::TimesRoman,
                'helvetica' => Font::Helvetica,
                default => null,
            };
        }

        return $font;
    }

    private static function bookmarkLabel(string $value, array $strings): array
    {
        if (preg_match('/\Acontent\(\s*(?:text\s*)?\)\z/', $value)) {
            return ['bookmark-label' => null];
        }
        if (preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token) && isset($strings[$token[1]])) {
            $label = str_replace(["\t", "\r", "\n", "\f", "\u{00a0}"], ' ', $strings[$token[1]]);
            $label = str_replace("\u{200b}", '', $label);

            return ['bookmark-label' => $label];
        }

        return [];
    }

    public static function isPageName(string $value): bool
    {
        return preg_match('/\A(?:--|-?[a-zA-Z_])[a-zA-Z0-9_-]*\z/', $value) === 1
            && !in_array(strtolower($value), ['initial', 'inherit', 'unset', 'revert', 'revert-layer', 'default'], true);
    }

    private static function element(string $name, string $value): array
    {
        if ($name === 'vertical-align') {
            $alignment = match ($value) {
                'initial', 'unset', 'baseline' => 'baseline',
                'sub', 'super', 'inherit' => $value,
                default => SignedLength::parse($value, viewport: true, percentage: true),
            };

            return $alignment === null ? [] : [$name => $alignment];
        }
        if ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
            return TextDecoration::parse($name, $value);
        }
        if (($name === 'writing-mode' && $value === 'horizontal-tb') || ($name === 'direction' && $value === 'ltr')) {
            return [$name => $value];
        }

        // Mapping logical properties during parsing assumes every element uses horizontal-tb and ltr.
        $name = match ($name) {
            'inline-size' => 'width',
            'min-inline-size' => 'min-width',
            'max-inline-size' => 'max-width',
            'block-size' => 'height',
            'min-block-size' => 'min-height',
            default => $name,
        };
        if ($name === 'page' && self::isPageName($value)) {
            return [$name => strtolower($value) === 'auto' ? null : $value];
        }
        if (str_starts_with($name, 'page-break-')) {
            if (!in_array($value, ['auto', 'avoid', 'always'], true)) {
                return [];
            }
            $name = substr($name, 5);
        }
        if (in_array($name, ['break-before', 'break-after', 'break-inside'], true)) {
            $break = match ($value) {
                'always', 'all' => PageBreak::Forced,
                'avoid-page' => PageBreak::Avoid,
                default => PageBreak::tryFrom($value),
            };

            return $break === null || ($name === 'break-inside' && $break === PageBreak::Forced)
                ? [] : [$name => $break];
        }
        if ($name === 'bookmark-level') {
            if ($value === 'none') {
                return [$name => null];
            }

            return preg_match('/\A\+?\d+\z/', $value) && $value > 0 && $value <= 2147483647
                ? [$name => intval($value)] : [];
        }
        if ($name === 'bookmark-state') {
            return in_array($value, ['open', 'closed'], true) ? [$name => $value] : [];
        }
        if ($name === 'overflow-wrap' || $name === 'word-wrap') {
            return in_array($value, ['normal', 'anywhere', 'break-word'], true) ? ['overflow-wrap' => $value] : [];
        }
        if ($name === 'word-break') {
            return in_array($value, ['normal', 'break-all', 'keep-all', 'break-word'], true) ? [$name => $value] : [];
        }
        if ($name === 'line-break') {
            return match ($value) {
                'auto' => [$name => false],
                'anywhere' => [$name => true],
                default => [],
            };
        }
        if ($name === 'tab-size') {
            $signed = str_starts_with($value, '+') || str_starts_with($value, '-');
            $size = Length::parse($signed ? substr($value, 1) : $value, viewport: true, unitless: true);

            return $size === null || (str_starts_with($value, '-') && !$size->isZero()) ? [] : [$name => $size];
        }
        if ($name === 'white-space') {
            $parts = match ($value) {
                'normal' => ['collapse'],
                'pre' => ['preserve', 'nowrap'],
                'pre-wrap' => ['preserve'],
                'pre-line' => ['preserve-breaks'],
                default => preg_split('/\s+/', $value),
            };
            $collapse = $wrap = null;
            foreach ($parts as $part) {
                if ($wrap === null && ($part === 'wrap' || $part === 'nowrap')) {
                    $wrap = $part === 'nowrap';
                } elseif ($collapse === null && in_array($part, self::WHITE_SPACE_COLLAPSE, true)) {
                    $collapse = $part;
                } else {
                    return [];
                }
            }

            return ['white-space-collapse' => $collapse ?? 'collapse', 'text-wrap-mode' => $wrap ?? false];
        }
        if ($name === 'text-wrap' || $name === 'text-wrap-mode') {
            return match ($value) {
                'wrap' => ['text-wrap-mode' => false],
                'nowrap' => ['text-wrap-mode' => true],
                default => [],
            };
        }
        if ($name === 'white-space-collapse') {
            return in_array($value, self::WHITE_SPACE_COLLAPSE, true) ? [$name => $value] : [];
        }
        if ($name === 'text-indent') {
            $indent = TextIndent::parse($value);

            return $indent === null ? [] : [$name => $indent];
        }
        if ($name === 'text-align' || $name === 'text-align-all' || $name === 'text-align-last') {
            return self::alignment($name, $value);
        }
        if ($name === 'text-justify') {
            return match ($value) {
                'auto', 'none', 'inter-word', 'inter-character' => [$name => $value],
                'distribute' => [$name => 'inter-character'],
                default => [],
            };
        }
        if ($name === 'box-sizing') {
            return in_array($value, ['content-box', 'border-box'], true) ? [$name => $value] : [];
        }
        if ($name === 'print-color-adjust' && $value === 'exact') {
            return [$name => $value];
        }
        if (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
            return self::spacing($parts[1], $parts[2] ?? null, $value);
        }
        if (($value === 'auto' && in_array($name, ['width', 'min-width', 'height'], true))
            || ($name === 'max-width' && $value === 'none')) {
            return [$name => null];
        }
        $width = in_array($name, ['width', 'min-width', 'max-width'], true);
        $length = Length::parse($value, percentage: $width, viewport: true);

        return ($width || $name === 'height' || $name === 'min-height') && $length !== null ? [$name => $length] : [];
    }

    private static function sideLengths(string $name, string $value): array
    {
        $values = preg_split('/\s+/', $value, 5);
        if (count($values) > 4) {
            return [];
        }
        $lengths = [];
        foreach ($values as $side) {
            $length = Length::parse($side, percentage: true);
            if ($length === null) {
                return [];
            }
            $lengths[] = $length;
        }
        $sides = [$name.'-top', $name.'-right', $name.'-bottom', $name.'-left'];

        return array_combine($sides, self::expandSides($lengths));
    }

    private static function lineWidth(string $value, bool $viewport): ?Length
    {
        return Length::parse(match ($value) {
            'thin' => '1px',
            'medium' => self::MEDIUM_LINE_WIDTH_PX.'px',
            'thick' => '5px',
            default => $value,
        }, viewport: $viewport);
    }

    private static function paintParts(string $value, int $limit): array
    {
        // Spaces inside a color function don't separate shorthand components.
        // The dot starts a width after the color in red.5em and #000080.5em but falls within the width in 0.5em.
        $pattern = '/\([^()]*+\)(*SKIP)(*F)|\s+|(?=#)|(?<=\))|(?:[a-z]|#[0-9a-f]++)\K(?=\.\d)/';
        $parts = preg_split($pattern, $value, $limit + 1, PREG_SPLIT_NO_EMPTY);

        return !$parts || count($parts) > $limit ? [] : $parts;
    }

    private static function background(string $name, string $value): array
    {
        $defaults = ['background-color' => null, 'background-clip' => 'border-box'];
        if ($value === 'initial' || $value === 'unset') {
            return $name === 'background' ? $defaults : [$name => $defaults[$name]];
        }
        if ($name === 'background-clip') {
            return in_array($value, self::BACKGROUND_BOXES, true) ? [$name => $value] : [];
        }
        if ($name === 'background-color') {
            $color = Color::parsePaint($value);

            return $color === null ? [] : [$name => $color === Color::TRANSPARENT ? null : $color];
        }

        $parts = self::paintParts($value, 4);
        if ($parts === []) {
            return [];
        }
        $properties = [];
        $none = false;
        $boxes = 0;
        foreach ($parts as $part) {
            if (in_array($part, self::BACKGROUND_BOXES, true)) {
                if (++$boxes > 2) {
                    return [];
                }
                $properties['background-clip'] = $part;
            } elseif ($part === 'none' && !$none) {
                $none = true;
            } else {
                $color = Color::parsePaint($part);
                if (array_key_exists('background-color', $properties) || $color === null) {
                    return [];
                }
                $properties['background-color'] = $color === Color::TRANSPARENT ? null : $color;
            }
        }

        return $properties + $defaults;
    }

    private static function borderOrOutline(string $name, string $value, bool $page): array
    {
        if ($value === 'initial' || $value === 'unset') {
            $value = match (true) {
                str_ends_with($name, '-width') => 'medium',
                str_ends_with($name, '-color') => Color::CURRENT,
                default => 'none',
            };
        }
        $viewport = !$page;
        if (preg_match('/\Aborder(?:-([a-z-]+))?-(width|style|color)\z/', $name, $parts)) {
            $side = $parts[1] === '' ? null : $parts[1];
            $edges = self::edges($side, $page);
            if ($edges === []) {
                return [];
            }
            $property = $parts[2];
            $tokens = $property === 'color' ? self::paintParts($value, count($edges))
                : preg_split('/\s+/', $value, count($edges) + 1);
            if (!$tokens || count($tokens) > count($edges)) {
                return [];
            }
            $values = [];
            foreach ($tokens as $token) {
                $parsed = match ($property) {
                    'width' => self::lineWidth($token, $viewport),
                    'style' => in_array($token, self::LINE_STYLES, true) ? $token : null,
                    'color' => Color::parsePaint($token),
                };
                if ($parsed === null) {
                    return [];
                }
                $values[] = $parsed;
            }

            $declarations = [];
            $values = self::expandSides($values);
            foreach ($edges as $index => $edge) {
                $declarations['border-'.$edge.'-'.$property] = $values[$index];
            }

            return $declarations;
        }
        if (str_starts_with($name, 'outline-')) {
            $parsed = match ($name) {
                'outline-style' => in_array($value, self::OUTLINE_STYLES, true) ? $value : null,
                'outline-color' => Color::parsePaint($value),
                'outline-width' => self::lineWidth($value, $viewport),
                default => null,
            };

            return $parsed === null ? [] : [$name => $parsed];
        }

        $prefixes = ['outline'];
        if ($name !== 'outline') {
            $edges = self::edges($name === 'border' ? null : substr($name, 7), $page);
            if ($edges === []) {
                return [];
            }
            $prefixes = array_map(static fn (string $edge) => 'border-'.$edge, $edges);
        }

        $parts = self::paintParts($value, 3);
        if ($parts === []) {
            return [];
        }
        $allowed = $name === 'outline' ? self::OUTLINE_STYLES : self::LINE_STYLES;
        $width = $style = $color = null;
        foreach ($parts as $part) {
            if ($style === null && in_array($part, $allowed, true)) {
                $style = $part;
            } elseif ($width === null && ($length = self::lineWidth($part, $viewport)) !== null) {
                $width = $length;
            } elseif ($color === null) {
                $color = Color::parsePaint($part);
                if ($color === null) {
                    return [];
                }
            } else {
                return [];
            }
        }

        $components = [
            'width' => $width ?? self::lineWidth('medium', $viewport),
            'style' => $style ?? 'none',
            'color' => $color ?? Color::CURRENT,
        ];
        $declarations = [];
        foreach ($components as $property => $component) {
            foreach ($prefixes as $prefix) {
                $declarations[$prefix.'-'.$property] = $component;
            }
        }

        return $declarations;
    }

    private static function alignment(string $name, string $value): array
    {
        if ($value === 'match-parent') {
            return match ($name) {
                'text-align' => ['text-align-all' => null, 'text-align-last' => $value],
                'text-align-last' => [$name => $value],
                default => [$name => null],
            };
        }
        if ($name === 'text-align' && $value === 'justify-all') {
            return ['text-align-all' => TextAlign::Justify, 'text-align-last' => TextAlign::Justify];
        }
        if ($name === 'text-align-last' && $value === 'auto') {
            return [$name => TextAlign::Auto];
        }
        $align = $value === 'justify' ? TextAlign::Justify : TextAlign::position($value);
        if ($align === null) {
            return [];
        }

        return $name === 'text-align' ? ['text-align-all' => $align, 'text-align-last' => TextAlign::Auto] : [$name => $align];
    }

    private static function edges(?string $side, bool $page = false): array
    {
        $physical = ['top', 'right', 'bottom', 'left'];
        if ($side === null) {
            return $physical;
        }
        if (in_array($side, $physical, true)) {
            return [$side];
        }
        if ($page) {
            return [];
        }

        return match ($side) {
            'inline' => ['left', 'right'],
            'block' => ['top', 'bottom'],
            'inline-start' => ['left'],
            'inline-end' => ['right'],
            'block-start' => ['top'],
            'block-end' => ['bottom'],
            default => [],
        };
    }

    private static function spacing(string $property, ?string $side, string $value, bool $marginBox = false): array
    {
        $edges = self::edges($side, page: $marginBox);
        $values = preg_split('/\s+/', $value, count($edges) + 1);
        if (!$values || count($values) > count($edges)) {
            return [];
        }

        $declarations = [];
        $values = self::expandSides($values);
        foreach ($edges as $index => $edge) {
            $token = $values[$index];
            $name = $property.'-'.$edge;
            if ($property === 'margin' && $token === 'auto') {
                $declarations[$name] = null;
                continue;
            }
            $length = Length::parse($token, percentage: true, viewport: !$marginBox,
                signed: $marginBox && $property === 'margin');
            if ($length === null) {
                return [];
            }
            $vertical = $edge === 'top' || $edge === 'bottom';
            if (!$marginBox && $vertical && !$length->isZero() && ($property === 'margin' || $length->isPercentage())) {
                return [];
            }
            $declarations[$name] = $length;
        }

        return $declarations;
    }
}
