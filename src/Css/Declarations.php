<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\PageOrientation;

final class Declarations
{
    private const array WHITE_SPACE_COLLAPSE = ['collapse', 'preserve-breaks', 'preserve', 'break-spaces'];

    public const array PAGE_DIMENSIONS = [
        'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height',
    ];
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

    private const array ALIGNMENT_PROPERTIES = ['text-align', 'text-align-all', 'text-align-last', 'text-justify'];
    private const array BACKGROUND_PROPERTIES = ['background', 'background-color', 'background-clip'];
    private const array VISUAL_BOXES = ['border-box', 'padding-box', 'content-box'];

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

            $name = self::physicalDimension(strtolower($parts[1]));
            $value = trim($parts[2]);
            if (!in_array($name, [
                'word-spacing', 'letter-spacing', 'text-indent', 'tab-size', 'overflow-clip-margin',
                'font-size', 'line-height', 'font', 'vertical-align',
                'text-underline-offset', 'text-decoration-thickness', 'text-decoration',
                'outline', 'outline-width', 'outline-offset',
            ], true)) {
                $value = str_replace("\v", ' ', $value);
            }
            yield str_replace("\v", ' ', $declaration) => [$name, $value, isset($parts[3])];
        }
    }

    public static function parse(
        string $css,
        DeclarationContext $context = DeclarationContext::Element,
        array $strings = [],
        array $counterStyles = [],
    ): array {
        $viewport = $context->isElement();
        $declarations = [];
        foreach (self::split($css) as $declaration => [$name, $value, $important]) {
            if (!in_array($name, ['page', 'content', 'string-set', 'bookmark-label', 'list-style', 'list-style-type'], true)
                && !str_starts_with($name, 'counter-')) {
                $value = strtolower($value);
            }
            $defaults = self::textDefaults($name, $value, $context);
            if ($defaults !== null) {
                $properties = $defaults;
            } elseif ($context !== DeclarationContext::MarginBox
                && in_array($name, ['counter-reset', 'counter-increment', 'counter-set'], true)) {
                $properties = [$name => self::counters($value, $name, $context)];
            } elseif ($context->isElement()
                && ($name === 'list-style' || str_starts_with($name, 'list-style-'))) {
                $properties = ListStyle::parse($name, $value, $strings, $counterStyles);
            } elseif ($context->isElement() && $name === 'hyphenate-character') {
                $properties = self::hyphenateCharacter($value, $strings);
            } elseif ($context->isElement() && $name === 'quotes') {
                $properties = match ($value) {
                    'match-parent' => [$name => null],
                    'auto' => [$name => QuoteMark::DEFAULT_PAIRS],
                    'none' => [$name => []],
                    default => self::quotes($value, $strings),
                };
            } elseif ($context === DeclarationContext::PseudoElement && $name === 'content') {
                // Only ::marker distinguishes normal from none. Neither value generates text for other pseudo-elements.
                $content = match (strtolower($value)) {
                    'normal' => 'normal',
                    'none' => null,
                    default => GeneratedText::parse($value, $strings, $counterStyles, pseudo: true)
                        ?? throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}."),
                };
                $properties = [$name => $content];
            } elseif ($name === 'display' && $context !== DeclarationContext::MarginBox) {
                $keywords = preg_split('/\s+/', $value, 4);
                sort($keywords, SORT_STRING);
                $properties = match (implode(' ', $keywords)) {
                    'none' => [$name => 'none'],
                    'block', 'flow', 'block flow' => [$name => 'block'],
                    'inline', 'flow inline' => [$name => 'inline'],
                    'flow-root', 'block flow-root' => [$name => 'flow-root'],
                    'list-item', 'flow list-item', 'block list-item', 'block flow list-item' => [$name => 'list-item'],
                    'flow-root list-item', 'block flow-root list-item' => [$name => 'flow-root list-item'],
                    default => [],
                };
                if ($context === DeclarationContext::Page && $properties !== []) {
                    continue;
                }
            } elseif ($name === 'text-indent') {
                $indent = TextIndent::parse($value, $viewport);
                $properties = $indent === null ? [] : [$name => $indent];
            } elseif ($name === 'word-spacing' || $name === 'letter-spacing') {
                $spacing = $value === 'normal' ? LengthSum::zero() : LengthSum::parse($value, $viewport);
                $properties = $spacing === null ? [] : [$name => $spacing];
            } elseif ($name === 'text-underline-offset') {
                $properties = self::underlineOffset($value, $viewport);
            } elseif (in_array($name, self::ALIGNMENT_PROPERTIES, true)) {
                $properties = self::alignment($name, $value);
            } elseif ($name === 'text-transform') {
                $transform = TextTransform::tryFrom($value);
                $properties = $transform === null ? [] : [$name => $transform];
            } elseif (self::isFont($name)) {
                $properties = self::fontDeclarations($name, $value, $strings);
            } elseif ($context === DeclarationContext::Element && $name === 'string-set') {
                $assignments = GeneratedText::assignments($value, $strings, $counterStyles);
                $properties = $assignments === null ? [] : [$name => $assignments];
            } elseif ($context === DeclarationContext::Element && $name === 'bookmark-label') {
                $label = GeneratedText::parse($value, $strings, $counterStyles);
                $properties = $label === null ? [] : [$name => $label];
            } elseif ($name === 'border' || str_starts_with($name, 'border-')) {
                $properties = self::borderOrOutline($name, $value, $viewport);
            } elseif ($name === 'outline' || str_starts_with($name, 'outline-')) {
                $properties = self::outline($name, $value, $viewport);
            } elseif (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
                $properties = self::spacing($parts[1], $parts[2] ?? null, $value, $context);
            } elseif ($name === 'box-sizing') {
                $properties = in_array($value, ['content-box', 'border-box'], true) ? [$name => $value] : [];
            } elseif (!$context->isElement() && in_array($name, self::PAGE_DIMENSIONS, true)) {
                $properties = self::pageDimension($name, $value, $context);
            } elseif ($name === 'color') {
                $color = Color::parse($value);
                $properties = $color === null ? [] : [$name => $color];
            } elseif (in_array($name, self::BACKGROUND_PROPERTIES, true)) {
                $properties = self::background($name, $value);
            } else {
                $properties = match ($context) {
                    DeclarationContext::Element, DeclarationContext::PseudoElement => self::element($name, $value),
                    DeclarationContext::Page => self::page($name, $value),
                    DeclarationContext::MarginBox => self::marginProperty($name, $value, $strings, $counterStyles),
                };
            }
            if ($properties === []) {
                if ($context === DeclarationContext::MarginBox) {
                    throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.');
                }
                throw new InvalidArgumentException("Unsupported CSS declaration: {$declaration}.");
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = [$property, $parsed, $important];
            }
        }

        return $declarations;
    }

    private static function hyphenateCharacter(string $value, array $strings): array
    {
        if ($value === 'auto') {
            return ['hyphenate-character' => '-'];
        }
        if (!preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token) || !isset($strings[$token[1]])
            || preg_match('/[^\x20-\x7e]/', $strings[$token[1]])) {
            return [];
        }

        // CSS permits engines to truncate a hyphen string. Galley bounds repeated soft-hyphen measurements at 32 characters.
        return ['hyphenate-character' => substr($strings[$token[1]], 0, 32)];
    }

    private static function quotes(string $value, array $strings): array
    {
        $pairs = [];
        $offset = 0;
        while ($offset < strlen($value)) {
            if (!preg_match('/\x1f(\d+)\x1f\s*\x1f(\d+)\x1f\s*/A', $value, $pair, 0, $offset)
                || !isset($strings[$pair[1]], $strings[$pair[2]])) {
                return [];
            }
            $pairs[] = [$strings[$pair[1]], $strings[$pair[2]]];
            $offset += strlen($pair[0]);
        }

        return $pairs === [] ? [] : ['quotes' => $pairs];
    }

    private static function expandSides(array $values): array
    {
        $top = $values[0];
        $right = $values[1] ?? $top;
        $bottom = $values[2] ?? $top;
        $left = $values[3] ?? $right;

        return [$top, $right, $bottom, $left];
    }

    private static function textDefaults(string $name, string $value, DeclarationContext $context): ?array
    {
        if (!in_array($value, ['initial', 'inherit', 'unset'], true)) {
            return null;
        }

        // When 'inherit' wins the cascade, null defers the parent lookup until layout.
        $initial = $value === 'initial';
        $shared = match ($name) {
            'color' => [$name => $initial ? Color::BLACK : null],
            'text-transform' => [$name => $initial ? TextTransform::None : null],
            'text-indent' => [$name => $initial ? TextIndent::parse('0') : null],
            'text-justify' => [$name => $initial ? 'auto' : null],
            'text-align' => [
                'text-align-all' => $initial ? TextAlign::Left : null,
                'text-align-last' => $initial ? TextAlign::Auto : null,
            ],
            'text-align-all' => [$name => $initial ? TextAlign::Left : null],
            'text-align-last' => [$name => $initial ? TextAlign::Auto : null],
            'word-spacing', 'letter-spacing' => [$name => $initial ? LengthSum::zero() : null],
            default => null,
        };
        if (!$context->isElement() || $shared !== null) {
            return $shared;
        }

        return match ($name) {
            'white-space' => ['white-space-collapse' => $initial ? 'collapse' : null, 'text-wrap-mode' => $initial ? false : null],
            'white-space-collapse' => [$name => $initial ? 'collapse' : null],
            'text-wrap', 'text-wrap-mode' => ['text-wrap-mode' => $initial ? false : null],
            'overflow-wrap', 'word-wrap' => ['overflow-wrap' => $initial ? 'normal' : null],
            'word-break' => [$name => $initial ? 'normal' : null],
            'hyphens' => [$name => $initial ? 'manual' : null],
            'hyphenate-character' => [$name => $initial ? '-' : null],
            'line-break' => [$name => $initial ? false : null],
            'tab-size' => [$name => $initial ? Length::parse('8', unitless: true) : null],
            'quotes' => [$name => $initial ? QuoteMark::DEFAULT_PAIRS : null],
            'writing-mode' => [$name => $initial ? 'horizontal-tb' : null],
            'direction' => [$name => $initial ? 'ltr' : null],
            default => null,
        };
    }

    private static function underlineOffset(string $value, bool $viewport): array
    {
        $offset = match ($value) {
            'initial', 'auto' => 'auto',
            'inherit', 'unset' => 'inherit',
            default => LengthSum::parse($value, $viewport),
        };

        return $offset === null ? [] : ['text-underline-offset' => $offset];
    }

    private static function outline(string $name, string $value, bool $viewport): array
    {
        if ($name !== 'outline-offset') {
            return self::borderOrOutline($name, $value, $viewport);
        }
        $offset = match ($value) {
            'initial', 'unset' => LengthSum::zero(),
            'inset' => 'inset',
            default => LengthSum::parse($value, $viewport, percentage: false),
        };

        return $offset === null ? [] : [$name => $offset];
    }

    private static function page(string $name, string $value): array
    {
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

    private static function counters(string $value, string $property, DeclarationContext $context): array
    {
        $page = $context === DeclarationContext::Page;
        $error = $page ? 'Galley does not support this page counter declaration.'
            : 'Galley does not support this counter declaration on an element.';
        if ($value === '') {
            throw new InvalidArgumentException($error);
        }
        $increment = $property === 'counter-increment';
        $allowReversed = !$page && $property === 'counter-reset';
        $counters = [];
        $hasPage = false;
        $offset = strtolower($value) === 'none' ? strlen($value) : 0;
        while ($offset < strlen($value)) {
            if ($allowReversed && preg_match('/reversed\(\s*([a-z0-9_-]++)\s*\)\s*/Ai', $value, $token, 0, $offset)) {
                $amount = null;
            } elseif (preg_match('/([a-z0-9_-]++)\s*/Ai', $value, $token, 0, $offset)) {
                $amount = $increment ? 1 : 0;
            } else {
                throw new InvalidArgumentException($error);
            }
            $offset += strlen($token[0]);
            $name = $token[1];
            $reversedList = $amount === null && $name === 'list-item';
            if (!self::isCounterName($name)) {
                throw new InvalidArgumentException($error);
            }
            if (!$page) {
                self::validateElementCounter($name);
            }
            if (preg_match('/([+-]?\d++)(?![a-z0-9_-])\s*/Ai', $value, $token, 0, $offset)) {
                $offset += strlen($token[0]);
                $amount = self::signedInteger($token[1]) ?? throw new InvalidArgumentException($error);
            }
            if ($name !== 'pages') {
                $counters[] = $reversedList ? [$name, $amount, true] : [$name, $amount];
                $hasPage = $hasPage || $name === 'page';
            }
        }
        // The page counter advances by one per sheet unless the winning counter-increment declaration names it.
        if ($page && $increment && !$hasPage) {
            $counters[] = ['page', 1];
        }

        return $counters;
    }

    private static function pageDimension(string $name, string $value, DeclarationContext $context): array
    {
        if ($value === (str_starts_with($name, 'max-') ? 'none' : 'auto')) {
            return [$name => null];
        }
        $length = Length::parse($value, percentage: true);
        $mustBePositive = $context === DeclarationContext::Page && ($name === 'width' || $name === 'height');

        return $length === null || ($mustBePositive && $length->isZero()) ? [] : [$name => $length];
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

    public static function counterStyle(
        string $name,
        string $css,
        array $strings,
        array $definedStyles = [],
    ): CounterSymbols|CounterExtension {
        $error = 'Galley does not support this @counter-style rule.';
        if (!self::isCounterName($name) || in_array(strtolower($name), [
            'decimal', 'disc', 'circle', 'square', 'disclosure-open', 'disclosure-closed',
        ], true)) {
            throw new InvalidArgumentException($error);
        }

        $system = 'symbolic';
        $first = 1;
        $symbols = [];
        $additiveSymbols = [];
        $base = null;
        $pad = null;
        $negative = null;
        $ranges = null;
        $fallback = null;
        $affixes = [];
        foreach (self::split($css) as [$descriptor, $value, $important]) {
            if ($important) {
                throw new InvalidArgumentException($error);
            }
            if ($descriptor === 'system') {
                if (preg_match('/\Aextends\s+(\S+)\z/i', $value, $match)) {
                    if (!self::isCounterName($match[1])) {
                        throw new InvalidArgumentException($error);
                    }
                    $base = CounterStyle::referenceName($match[1], $definedStyles);
                    continue;
                }
                $base = null;
                if (!preg_match('/\A(cyclic|numeric|alphabetic|symbolic|fixed|additive)(?:(?:\s+|(?=\+))([+-]?\d+))?\z/i', $value, $match)) {
                    throw new InvalidArgumentException($error);
                }
                $system = strtolower($match[1]);
                if (isset($match[2]) && $system !== 'fixed') {
                    throw new InvalidArgumentException($error);
                }
                $first = self::signedInteger($match[2] ?? '1') ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'symbols') {
                $symbols = CounterSymbols::parseSymbols($value, $strings) ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'additive-symbols') {
                $additiveSymbols = [];
                foreach (explode(',', $value) as $pair) {
                    [$weight, $symbol] = self::weightedSymbol(trim($pair), $strings) ?? throw new InvalidArgumentException($error);
                    if ($additiveSymbols !== [] && $weight >= array_key_last($additiveSymbols)) {
                        throw new InvalidArgumentException($error);
                    }
                    $additiveSymbols[$weight] = $symbol;
                }
            } elseif ($descriptor === 'range') {
                $ranges = self::counterRanges($value) ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'fallback') {
                if (!self::isCounterName($value)) {
                    throw new InvalidArgumentException($error);
                }
                $fallback = CounterStyle::referenceName($value, $definedStyles);
            } elseif ($descriptor === 'pad') {
                $pad = self::weightedSymbol($value, $strings) ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'negative') {
                $parts = CounterSymbols::parseSymbols($value, $strings);
                if (!$parts || count($parts) > 2) {
                    throw new InvalidArgumentException($error);
                }
                $negative = [$parts[0], $parts[1] ?? ''];
            } elseif ($descriptor === 'prefix' || $descriptor === 'suffix') {
                $parts = CounterSymbols::parseSymbols($value, $strings);
                if (count($parts ?? []) !== 1) {
                    throw new InvalidArgumentException($error);
                }
                $affixes[$descriptor] = $parts[0];
            } else {
                throw new InvalidArgumentException($error);
            }
        }

        if ($base !== null) {
            if ($symbols !== [] || $additiveSymbols !== []) {
                throw new InvalidArgumentException($error);
            }

            return new CounterExtension($base, $pad, $negative, $ranges, $fallback, $affixes);
        }

        return CounterSymbols::create($system, $system === 'additive' ? $additiveSymbols : $symbols, $first,
            $pad ?? [0, ''], $negative ?? ['-', ''], $ranges ?? [], $fallback ?? 'decimal', $affixes)
            ?? throw new InvalidArgumentException($error);
    }

    private static function counterRanges(string $value): ?array
    {
        $value = strtolower($value);
        if ($value === 'auto') {
            return [];
        }
        $ranges = [];
        foreach (explode(',', $value) as $range) {
            if (!preg_match('/\A(infinite|[+-]?\d++)(?:\s+|(?=\+)|(?<=\d)(?=-))(infinite|[+-]?\d+)\z/', trim($range), $parts)) {
                return null;
            }
            $low = self::counterBound($parts[1], PHP_INT_MIN);
            $high = self::counterBound($parts[2], PHP_INT_MAX);
            if ($low > $high) {
                return null;
            }
            $ranges[] = [$low, $high];
        }

        return $ranges;
    }

    private static function counterBound(string $value, int $infinity): int
    {
        if ($value === 'infinite') {
            return $infinity;
        }

        return self::signedInteger($value) ?? ($value[0] === '-' ? -2147483647 - 1 : 2147483647);
    }

    private static function weightedSymbol(string $value, array $strings): ?array
    {
        if (preg_match('/\A([+-]?\d++)(?:\s+|(?=\x1f))(.+)\z/', $value, $parts)) {
            [, $weight, $symbol] = $parts;
        } elseif (preg_match('/\A(\x1f\d+\x1f|[a-z0-9_-]++)\s*([+-]?\d+)\z/i', $value, $parts)) {
            [, $symbol, $weight] = $parts;
        } else {
            return null;
        }
        $symbols = CounterSymbols::parseSymbols($symbol, $strings);
        $weight = self::signedInteger($weight);
        if (count($symbols ?? []) !== 1 || $weight === null || $weight < 0) {
            return null;
        }

        return [$weight, $symbols[0]];
    }

    public static function marginBox(string $box, string $css, array $strings, array $counterStyles = []): array
    {
        $declarations = [];
        $properties = self::parse($css, DeclarationContext::MarginBox, $strings, $counterStyles);
        foreach ($properties as [$property, $parsed, $important]) {
            $declarations[] = ['@'.$box.'.'.$property, $parsed, $important];
        }

        return $declarations;
    }

    private static function marginProperty(string $name, string $value, array $strings, array $counterStyles): array
    {
        if ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
            return TextDecoration::parse($name, $value, viewport: false);
        }
        if ($name === 'content') {
            return [$name => MarginContent::parse($value, $strings, $counterStyles)];
        }

        $parsed = match ($name) {
            'vertical-align' => in_array($value, ['top', 'middle', 'bottom'], true) ? $value : null,
            'z-index' => in_array($value, ['auto', 'initial', 'unset', 'inherit'], true)
                ? 0 : self::signedInteger($value),
            default => null,
        };

        return $parsed === null ? [] : [$name => $parsed];
    }

    public static function signedInteger(string $value): ?int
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

    private static function shorthandToken(string $value, int &$offset): ?string
    {
        $pattern = <<<'REGEX'
            ~\G\s*(
                calc\([^()]*+\)
                | [a-z][a-z0-9_-]*+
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
            $part = self::shorthandToken($value, $offset);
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
                $part = self::shorthandToken($value, $offset);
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

    private static function fontProperty(string $name, string $value, array $strings): Font|FontSizeKeyword|string|Length|LengthSum|null
    {
        if ($name === 'font-size' || $name === 'line-height') {
            if ($name === 'font-size' && ($keyword = FontSizeKeyword::tryFrom($value)) !== null) {
                return $keyword;
            }
            if ($name === 'line-height' && $value === 'normal') {
                return $value;
            }
            if (str_starts_with($value, 'calc(')) {
                return $name === 'font-size'
                    ? LengthSum::parse($value, viewport: false)
                    : LengthSum::lengthOrNumber($value, viewport: false, percentage: true);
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

    public static function validateElementCounter(string $name): void
    {
        if ($name === 'page' || $name === 'pages') {
            throw new InvalidArgumentException('Use the page and pages counters only in page margins, running titles or bookmarks.');
        }
    }

    public static function isCounterName(string $value): bool
    {
        return strtolower($value) !== 'none' && self::isCustomIdentifier($value);
    }

    public static function isCustomIdentifier(string $value): bool
    {
        return preg_match('/\A(?:--|-?[a-zA-Z_])[a-zA-Z0-9_-]*\z/', $value) === 1
            && !in_array(strtolower($value), ['initial', 'inherit', 'unset', 'revert', 'revert-layer', 'default'], true);
    }

    private static function verticalAlign(string $value): LengthSum|string|null
    {
        if ($value === 'initial' || $value === 'unset' || $value === 'inherit') {
            return $value === 'inherit' ? 'inherit' : 'baseline';
        }
        // Galley uses a single alphabetic baseline for inline text.
        $source = $baseline = false;
        $shift = null;
        $offset = 0;
        do {
            $part = self::shorthandToken($value, $offset);
            if ($part === null) {
                return null;
            }
            if (!$source && ($part === 'first' || $part === 'last')) {
                $source = true;
            } elseif (!$baseline && ($part === 'baseline' || $part === 'alphabetic')) {
                $baseline = true;
            } elseif ($shift === null) {
                $shift = match ($part) {
                    'sub', 'super' => $part,
                    default => LengthSum::parse($part, viewport: true),
                };
                if ($shift === null) {
                    return null;
                }
            } else {
                return null;
            }
        } while ($offset < strlen($value));

        return $shift ?? 'baseline';
    }

    private static function element(string $name, string $value): array
    {
        if ($name === 'vertical-align') {
            $alignment = self::verticalAlign($value);

            return $alignment === null ? [] : [$name => $alignment];
        }
        if ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
            return TextDecoration::parse($name, $value);
        }
        if (($name === 'writing-mode' && $value === 'horizontal-tb') || ($name === 'direction' && $value === 'ltr')) {
            return [$name => $value];
        }

        if ($name === 'page' && self::isCustomIdentifier($value)) {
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
        if ($name === 'overflow-clip-margin') {
            $parts = LengthSum::components($value, 2);
            if ($parts === null || $parts === []) {
                return [];
            }
            $box = $length = null;
            foreach ($parts as $part) {
                if ($box === null && in_array($part, self::VISUAL_BOXES, true)) {
                    $box = $part;
                } elseif ($length === null) {
                    $length = LengthSum::parse($part, viewport: true, percentage: false);
                    if ($length === null) {
                        return [];
                    }
                } else {
                    return [];
                }
            }

            return [$name => [$box ?? 'padding-box', $length]];
        }
        if ($name === 'overflow') {
            if (!preg_match('/\A(clip|visible)(?:\s+(clip|visible))?\z/', $value, $axes)) {
                return [];
            }

            return ['overflow-x' => $axes[1], 'overflow-y' => $axes[2] ?? $axes[1]];
        }
        if (in_array($name, ['overflow-x', 'overflow-y', 'overflow-inline', 'overflow-block'], true)) {
            $axis = $name === 'overflow-x' || $name === 'overflow-inline' ? 'overflow-x' : 'overflow-y';

            return in_array($value, ['clip', 'visible'], true) ? [$axis => $value] : [];
        }
        if ($name === 'overflow-wrap' || $name === 'word-wrap') {
            return in_array($value, ['normal', 'anywhere', 'break-word'], true) ? ['overflow-wrap' => $value] : [];
        }
        if ($name === 'hyphens') {
            return in_array($value, ['manual', 'none'], true) ? [$name => $value] : [];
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
            if (str_starts_with($value, 'calc(')) {
                $size = LengthSum::lengthOrNumber($value, viewport: true, percentage: false);

                return $size === null ? [] : [$name => $size];
            }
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
        if ($name === 'print-color-adjust' && $value === 'exact') {
            return [$name => $value];
        }
        if (($value === 'auto' && in_array($name, ['width', 'min-width', 'height', 'min-height'], true))
            || (in_array($name, ['max-width', 'max-height'], true) && $value === 'none')) {
            return [$name => null];
        }
        if (!in_array($name, ['width', 'min-width', 'max-width', 'height', 'min-height', 'max-height'], true)) {
            return [];
        }
        $length = Length::parse($value, percentage: true, viewport: true);

        return $length === null ? [] : [$name => $length];
    }

    private static function physicalDimension(string $name): string
    {
        // Mapping logical properties before the cascade assumes horizontal, left-to-right layout.
        return match ($name) {
            'inline-size' => 'width',
            'min-inline-size' => 'min-width',
            'max-inline-size' => 'max-width',
            'block-size' => 'height',
            'min-block-size' => 'min-height',
            'max-block-size' => 'max-height',
            default => $name,
        };
    }

    private static function lineWidth(string $value, bool $viewport, bool $outline = false): Length|LengthSum|null
    {
        $value = match ($value) {
            'thin' => '1px',
            'medium' => self::MEDIUM_LINE_WIDTH_PX.'px',
            'thick' => '5px',
            default => $value,
        };
        if (!$outline) {
            return Length::parse($value, viewport: $viewport);
        }
        if (str_starts_with($value, '-')) {
            return Length::parse($value, viewport: $viewport, signed: true)?->isZero() ? LengthSum::zero() : null;
        }

        return LengthSum::parse($value, $viewport, percentage: false);
    }

    private static function paintParts(string $value, int $limit): array
    {
        // Spaces inside a color function don't separate shorthand components.
        // The dot starts a width after the color in red.5em and #000080.5em but falls within the width in 0.5em.
        $pattern = '/\([^()]*+\)(*SKIP)(*F)|\s+|(?=[#+])|(?<=\))|(?:[a-z]|#[0-9a-f]++)\K(?=\.\d)/';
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
            return in_array($value, self::VISUAL_BOXES, true) ? [$name => $value] : [];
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
            if (in_array($part, self::VISUAL_BOXES, true)) {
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

    private static function borderOrOutline(string $name, string $value, bool $viewport): array
    {
        if ($value === 'initial' || $value === 'unset') {
            $value = match (true) {
                str_ends_with($name, '-width') => 'medium',
                str_ends_with($name, '-color') => Color::CURRENT,
                default => 'none',
            };
        }
        if (preg_match('/\Aborder(?:-([a-z-]+))?-(width|style|color)\z/', $name, $parts)) {
            $side = $parts[1] === '' ? null : $parts[1];
            $edges = self::edges($side);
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
                'outline-width' => self::lineWidth($value, $viewport, outline: true),
                default => null,
            };

            return $parsed === null ? [] : [$name => $parsed];
        }

        $prefixes = ['outline'];
        if ($name !== 'outline') {
            $edges = self::edges($name === 'border' ? null : substr($name, 7));
            if ($edges === []) {
                return [];
            }
            $prefixes = array_map(static fn (string $edge) => 'border-'.$edge, $edges);
        }

        $parts = self::paintParts($value, 3);
        if ($parts === []) {
            return [];
        }
        $outline = $name === 'outline';
        $allowed = $outline ? self::OUTLINE_STYLES : self::LINE_STYLES;
        $width = $style = $color = null;
        foreach ($parts as $part) {
            if ($style === null && in_array($part, $allowed, true)) {
                $style = $part;
            } elseif ($width === null && ($length = self::lineWidth($part, $viewport, $outline)) !== null) {
                $width = $length;
            } elseif ($color === null) {
                $color = Color::parsePaint(str_replace("\v", ' ', $part));
                if ($color === null) {
                    return [];
                }
            } else {
                return [];
            }
        }

        $components = [
            'width' => $width ?? self::lineWidth('medium', $viewport, $outline),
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
        if ($name === 'text-justify') {
            return match ($value) {
                'auto', 'none', 'inter-word', 'inter-character' => [$name => $value],
                'distribute' => [$name => 'inter-character'],
                default => [],
            };
        }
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

    private static function edges(?string $side): array
    {
        $physical = ['top', 'right', 'bottom', 'left'];
        if ($side === null) {
            return $physical;
        }
        if (in_array($side, $physical, true)) {
            return [$side];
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

    private static function spacing(
        string $property,
        ?string $side,
        string $value,
        DeclarationContext $context,
    ): array {
        $edges = self::edges($side);
        $values = preg_split('/\s+/', $value, count($edges) + 1);
        if (!$values || count($values) > count($edges)) {
            return [];
        }

        $element = $context->isElement();
        $declarations = [];
        $values = self::expandSides($values);
        foreach ($edges as $index => $edge) {
            $token = $values[$index];
            $name = $property.'-'.$edge;
            if ($property === 'margin' && $token === 'auto') {
                $declarations[$name] = null;
                continue;
            }
            $length = Length::parse($token, percentage: true, viewport: $element,
                signed: $context === DeclarationContext::MarginBox && $property === 'margin');
            if ($length === null) {
                return [];
            }
            $vertical = $edge === 'top' || $edge === 'bottom';
            if ($element && $vertical && !$length->isZero() && $length->isPercentage()) {
                return [];
            }
            $declarations[$name] = $length;
        }

        return $declarations;
    }
}
