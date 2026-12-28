<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use InvalidArgumentException;
use PocketArc\Galley\Font;
use PocketArc\Galley\PageMarks;
use PocketArc\Galley\PageOrientation;
use PocketArc\Galley\WinAnsi;

final class Declarations
{
    private const array RESERVED_IDENTIFIERS = ['initial', 'inherit', 'unset', 'revert', 'revert-layer', 'default'];

    private const array BASELINES = [
        'baseline', 'alphabetic', 'middle', 'text-top', 'text-bottom', 'central', 'ideographic', 'mathematical', 'hanging',
    ];

    private const array VERTICAL_DEFAULTS = [
        'baseline-source' => 'auto', 'alignment-baseline' => 'baseline', 'baseline-shift' => 0,
    ];

    private const array WRAP_STYLES = ['auto', 'balance', 'stable', 'pretty', 'avoid-short-last-line'];

    private const array WHITE_SPACE_COLLAPSE = [
        'collapse', 'discard', 'preserve-breaks', 'preserve', 'preserve-spaces', 'break-spaces',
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
    public const array VISIBLE_LINE_STYLES = ['solid', 'double', 'dotted', 'dashed', 'groove', 'ridge', 'inset', 'outset'];
    private const array OUTLINE_STYLES = [...self::VISIBLE_LINE_STYLES, 'none'];
    private const array LINE_STYLES = [...self::OUTLINE_STYLES, 'hidden'];
    public const int MEDIUM_LINE_WIDTH_PX = 3;
    public const array FONT_LONGHANDS = [
        'font-style', 'font-weight', 'font-size', 'line-height', 'font-family',
    ];

    private const array ALIGNMENT_PROPERTIES = ['text-align', 'text-align-all', 'text-align-last', 'text-justify'];
    public const array BACKGROUND_DEFAULTS = ['background-color' => null, 'background-clip' => 'border-box'];
    private const array BACKGROUND_PROPERTIES = ['background', 'background-color', 'background-clip'];
    private const array SCROLLABLE = ['hidden', 'auto', 'scroll'];
    private const array OVERFLOW_VALUES = ['visible', 'clip', 'overlay', ...self::SCROLLABLE];
    private const array OVERFLOW_AXES = ['overflow-x', 'overflow-y', 'overflow-inline', 'overflow-block'];
    private const array VISUAL_BOXES = ['border-box', 'padding-box', 'content-box'];

    private const string DECLARATION = '/(*UTF)\A('.Tokenizer::ESCAPABLE_IDENTIFIER.')\s*:\s*(.*+)\z/s';
    private const string PRIORITY = '/(*UTF)!\s*('.Tokenizer::ESCAPABLE_IDENTIFIER.')\s*(?:;|\z)/A';
    private const string FUNCTION_NAME = '(?<![a-zA-Z0-9_#@\x1e\x80-\x{10ffff}-])'
        .Tokenizer::ESCAPABLE_IDENTIFIER.'(?=\()';
    private const string VALUE_KEYWORD = '(?:\A|(?<=[\s(),/%*+\x1f]))'.Tokenizer::ESCAPABLE_IDENTIFIER
        .'(?=[\s(),/#%*+\x1f]|\z)';

    private const string REVERSED_COUNTER = '/(*UTF)reversed\(\s*('.Tokenizer::ESCAPABLE_IDENTIFIER.')\s*\)\s*/Air';
    private const string DESCRIPTOR_PART = '/(*UTF)\A(?:\x1f\d++\x1f|[+-]?\d++(?=\s|[+\x1f]|-\d)|'
        .Tokenizer::ESCAPABLE_IDENTIFIER.'(?=\s|\+))/';

    private const array PAPER_SIZES = [
        'a5' => ['148mm', '210mm'],
        'a4' => ['210mm', '297mm'],
        'a3' => ['297mm', '420mm'],
        'b5' => ['176mm', '250mm'],
        'b4' => ['250mm', '353mm'],
        'jis-b5' => ['182mm', '257mm'],
        'jis-b4' => ['257mm', '364mm'],
        'letter' => ['8.5in', '11in'],
        'legal' => ['8.5in', '14in'],
        'ledger' => ['11in', '17in'],
    ];

    private static function split(string $css, array $strings, bool $counterStyle = false): iterable
    {
        $offset = 0;
        while ($offset < strlen($css)) {
            $end = Tokenizer::declarationBoundary($css, ';!', $offset) ?? strlen($css);
            $declaration = trim(substr($css, $offset, $end - $offset));
            $important = ($css[$end] ?? '') === '!';
            if ($important) {
                if ($declaration === '' || !preg_match(self::PRIORITY, $css, $priority, 0, $end)
                    || strtolower(Tokenizer::identifierValue($priority[1], $strings)) !== 'important') {
                    $boundary = Tokenizer::declarationBoundary($css, ';', $end) ?? strlen($css);
                    throw Tokenizer::unsupportedDeclaration(trim(substr($css, $offset, $boundary - $offset)), $strings);
                }
                $offset = $end + strlen($priority[0]);
            } else {
                $offset = $end + 1;
            }
            if ($declaration === '') {
                continue;
            }
            if (!preg_match(self::DECLARATION, $declaration, $parts)) {
                throw Tokenizer::unsupportedDeclaration($declaration, $strings);
            }

            $name = Tokenizer::identifierValue($parts[1], $strings);
            $custom = str_starts_with($name, '--');
            $value = trim($parts[2]);
            if (!$custom) {
                $name = strtolower($name);
                if ($value === '' || !preg_match('/\A[a-z-]+\z/', $name)) {
                    throw Tokenizer::unsupportedDeclaration($declaration, $strings);
                }
            }
            if (str_contains($value, "\x1e")) {
                $value = Tokenizer::dimensionUnits($value, $strings);
                $value = preg_replace_callback('~(*UTF)'.self::VALUE_KEYWORD.'|'.self::FUNCTION_NAME.'~',
                    static fn (array $token) => Tokenizer::keyword($token[0], $strings), $value)
                    ?? throw Tokenizer::unsupportedDeclaration($declaration, $strings);
            }
            // PDF viewers supply the fonts for bookmarks, so only printed counter symbols need glyphs in the page fonts.
            if (!$custom && !$counterStyle && !in_array($name, ['font', 'font-family', 'bookmark-label'], true)) {
                $references = ($name === 'content' || $name === 'string-set') && stripos($value, 'target-') !== false;
                Tokenizer::checkStrings($references ? TargetReference::withoutUrls($value) : $value, $strings);
            }
            if (!$custom && !preg_match('/\A(?:border|margin|padding)(?:-|\z)/', $name) && !in_array($name, [
                'word-spacing', 'letter-spacing', 'text-indent', 'tab-size', 'overflow-clip-margin',
                'font-size', 'font-weight', 'font-style', 'line-height', 'font', 'vertical-align', 'baseline-shift',
                'counter-reset', 'counter-set', 'counter-increment', 'bookmark-level', 'z-index', 'widows', 'orphans',
                'system', 'pad', 'range', 'additive-symbols',
                'text-underline-offset', 'text-decoration-thickness', 'text-decoration',
                'outline', 'outline-width', 'outline-offset', 'size', 'bleed',
                'width', 'min-width', 'max-width', 'inline-size', 'min-inline-size', 'max-inline-size',
                'height', 'min-height', 'max-height', 'block-size', 'min-block-size', 'max-block-size',
                'contain-intrinsic-size', 'contain-intrinsic-width', 'contain-intrinsic-height',
                'contain-intrinsic-inline-size', 'contain-intrinsic-block-size',
            ], true)) {
                $value = Color::normalizeComments($value);
            }
            yield $declaration => [$name, $value, $important];
        }
    }

    public static function parse(
        string $css,
        bool $page = false,
        array $strings = [],
        array $styles = [],
        bool $pseudo = false,
        ?BookmarkCounterStyles $bookmarks = null,
    ): array {
        $declarations = [];
        foreach (self::split($css, $strings) as $declaration => [$name, $value, $important]) {
            $variables = self::variableProperties($name, $value, $declaration, $strings, $page, pseudo: $pseudo);
            if ($variables !== null) {
                foreach ($variables as $property => $parsed) {
                    $declarations[] = [$property, $parsed, $important];
                }
                continue;
            }

            if (!in_array($name, ['page', 'content', 'string-set', 'bookmark-label', 'list-style', 'list-style-type'], true)
                && !str_starts_with($name, 'counter-')) {
                $value = strtolower($value);
            }
            if ($name === 'color-adjust' || $name === '-webkit-print-color-adjust') {
                $name = 'print-color-adjust';
            }
            $defaults = self::textDefaults($name, $value, $page);
            if ($defaults !== null) {
                $properties = $defaults;
            } elseif (in_array($name, ['counter-reset', 'counter-increment', 'counter-set'], true)) {
                $properties = [$name => self::counters($value, $name, $page, $strings)];
            } elseif (!$page && ($name === 'list-style' || str_starts_with($name, 'list-style-'))) {
                $properties = ListStyle::parse($name, $value, $strings, $styles);
            } elseif (!$page && $name === 'text-overflow') {
                $overflow = match ($value) {
                    'initial', 'unset' => 'clip',
                    'inherit' => 'inherit',
                    default => OverflowMarker::parse($value, $strings),
                };
                $properties = $overflow === null ? [] : [$name => $overflow];
            } elseif (!$page && $name === 'hyphenate-character') {
                $properties = self::hyphenateCharacter($value, $strings);
            } elseif ($name === 'quotes') {
                $properties = self::quotes($value, $strings);
            } elseif (!$page && $name === 'contain') {
                $properties = match ($value) {
                    'inherit' => [$name => $value],
                    'none', 'initial', 'unset' => [$name => null],
                    default => ($types = Containment::parse($value)) === null ? [] : [$name => $types],
                };
            } elseif (!$page && $name === 'content-visibility') {
                $properties = match ($value) {
                    'auto', 'visible', 'hidden', 'inherit' => [$name => $value],
                    'initial', 'unset' => [$name => 'visible'],
                    default => [],
                };
            } elseif ($pseudo && $name === 'content') {
                // On ::marker, set content to normal to restore the default label or to none to hide it.
                $content = match (strtolower($value)) {
                    'normal', 'initial', 'unset' => 'normal',
                    'none' => null,
                    default => GeneratedText::parse($value, $strings, $styles, pseudo: true)
                        ?? throw Tokenizer::unsupportedDeclaration($declaration, $strings),
                };
                $properties = [$name => $content];
            } elseif ($name === 'display') {
                $keywords = preg_split('/\s+/', $value, 4);
                sort($keywords, SORT_STRING);
                $properties = match (implode(' ', $keywords)) {
                    'none', 'inherit' => [$name => $value],
                    'block', 'flow', 'block flow' => [$name => 'block'],
                    'inline', 'flow inline', 'initial', 'unset' => [$name => 'inline'],
                    'flow-root', 'block flow-root' => [$name => 'flow-root'],
                    'list-item', 'flow list-item', 'block list-item', 'block flow list-item' => [$name => 'list-item'],
                    'flow-root list-item', 'block flow-root list-item' => [$name => 'flow-root list-item'],
                    default => [],
                };
                if ($page && $properties !== []) {
                    continue;
                }
            } elseif ($name === 'text-indent') {
                $indent = TextIndent::parse($value, viewport: !$page);
                $properties = $indent === null ? [] : [$name => $indent];
            } elseif ($name === 'word-spacing' || $name === 'letter-spacing') {
                $spacing = TextSpacing::parse($value, viewport: !$page);
                $properties = $spacing === null ? [] : [$name => $spacing];
            } elseif ($name === 'text-underline-offset') {
                $properties = self::underlineOffset($value, viewport: !$page);
            } elseif ($name === 'text-underline-position') {
                $properties = self::underlinePosition($value);
            } elseif ($name === 'text-transform') {
                $transform = TextTransform::tryFrom($value);
                $properties = $transform === null ? [] : [$name => $transform];
            } elseif (self::isFont($name)) {
                $properties = self::fontDeclarations($name, $value, $strings);
            } elseif (!$page && $name === 'page') {
                $keyword = strtolower(Tokenizer::keyword($value, $strings));
                if ($keyword === 'inherit') {
                    $properties = [$name => 'inherit'];
                } elseif (in_array($keyword, ['auto', 'initial', 'unset'], true)) {
                    $properties = [$name => null];
                } else {
                    $pageName = self::customIdentifier($value, $strings);
                    $properties = $pageName === null ? [] : [$name => $pageName];
                }
            } elseif (!$page && $name === 'string-set') {
                $assignments = GeneratedText::assignments($value, $strings, $styles);
                $properties = $assignments === null ? [] : [$name => $assignments];
            } elseif (!$page && $name === 'bookmark-label') {
                if (in_array(strtolower($value), ['initial', 'unset'], true)) {
                    $value = 'content(text)';
                }
                $bookmarks ??= new BookmarkCounterStyles($styles);
                $label = GeneratedText::parse($value, $strings, $bookmarks->resolve());
                $properties = $label === null ? [] : [$name => $label];
            } elseif ($name === 'border' || str_starts_with($name, 'border-')) {
                $properties = self::borderOrOutline($name, $value, viewport: !$page);
            } elseif ($name === 'outline' || str_starts_with($name, 'outline-')) {
                $properties = self::outline($name, $value, viewport: !$page);
            } elseif ($name === 'color') {
                $color = Color::paintToken($value, partial: false);
                $properties = $color === null ? [] : [$name => $color];
            } elseif (in_array($name, self::BACKGROUND_PROPERTIES, true)) {
                $properties = self::background($name, $value);
            } else {
                $properties = $page ? self::page($name, $value) : self::element($name, $value);
            }
            if ($properties === []) {
                throw Tokenizer::unsupportedDeclaration($declaration, $strings);
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = [$property, $parsed, $important];
            }
        }

        return $declarations;
    }

    private static function variableProperties(
        string $name, string $value, string $declaration, array $strings,
        bool $page, bool $marginBox = false, bool $pseudo = false,
    ): ?array {
        $rollback = Rollback::tryFrom(strtolower($value));
        if (str_starts_with($name, '--')) {
            if ($name === '--') {
                throw Tokenizer::unsupportedDeclaration($declaration, $strings);
            }

            return [$name => $rollback ?? match (strtolower($value)) {
                'initial' => 'initial',
                'inherit', 'unset' => 'inherit',
                default => VariableValue::parse($name, $value, $strings, declaration: $declaration),
            }];
        }
        if ($rollback === null && stripos($value, 'var(') === false) {
            return null;
        }
        $pending = $rollback ?? VariableValue::parse($name, $value, $strings, declaration: $declaration);
        if ($name === 'all') {
            return $page && !$marginBox ? ['all' => $pending, 'size' => $pending] : ['all' => $pending];
        }
        if ($name === 'content' && ($pseudo || $marginBox)) {
            return [$name => $pending];
        }

        if ($marginBox) {
            $defaults = self::marginBox(null, $name.':initial', []);
        } else {
            try {
                $defaults = self::parse($name.':initial', $page);
            } catch (InvalidArgumentException $error) {
                throw Tokenizer::unsupportedDeclaration($declaration, $strings, $error);
            }
        }

        return array_fill_keys(array_column($defaults, 0), $pending);
    }

    private static function hyphenateCharacter(string $value, array $strings): array
    {
        if ($value === 'auto') {
            return ['hyphenate-character' => '-'];
        }
        if (!preg_match('/\A\x1f(\d+)\x1f\z/', $value, $token) || !isset($strings[$token[1]])) {
            return [];
        }
        $text = WinAnsi::compose($strings[$token[1]]);
        if (preg_match(WinAnsi::NONPRINTING, $text) !== 0) {
            return [];
        }

        // Under CSS Text, engines may truncate a hyphen string.
        // Galley uses 32 characters to bound repeated measurements at each soft hyphen, even when one value applies to a long paragraph.
        return ['hyphenate-character' => substr(WinAnsi::encode($text), 0, 32)];
    }

    private static function quotes(string $value, array $strings): array
    {
        return match ($value) {
            'inherit', 'unset', 'match-parent' => ['quotes' => null],
            'initial', 'auto' => ['quotes' => QuoteMark::DEFAULT_PAIRS],
            'none' => ['quotes' => []],
            default => self::quotePairs($value, $strings),
        };
    }

    private static function quotePairs(string $value, array $strings): array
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

    private static function textDefaults(string $name, string $value, bool $page): ?array
    {
        if (!in_array($value, ['initial', 'inherit', 'unset'], true)) {
            return null;
        }

        // When 'inherit' wins the cascade, null defers the parent lookup until layout.
        $initial = $value === 'initial';
        $shared = match ($name) {
            'box-sizing' => [$name => $value === 'inherit' ? 'inherit' : 'content-box'],
            'color' => [$name => $initial ? Color::BLACK : null],
            'text-transform' => [$name => $initial ? TextTransform::None : null],
            'text-underline-position' => [$name => $initial ? 'auto' : null],
            'text-indent' => [$name => $initial ? TextIndent::parse('0') : null],
            'text-justify' => [$name => $initial ? 'auto' : null],
            'text-align' => [
                'text-align-all' => $initial ? TextAlign::Left : null,
                'text-align-last' => $initial ? TextAlign::Auto : null,
            ],
            'text-align-all' => [$name => $initial ? TextAlign::Left : null],
            'text-align-last' => [$name => $initial ? TextAlign::Auto : null],
            'word-spacing', 'letter-spacing' => [$name => $initial ? TextSpacing::normal() : null],
            default => null,
        };
        if ($page || $shared !== null) {
            return $shared;
        }

        return match ($name) {
            'white-space' => ['white-space-collapse' => $initial ? 'collapse' : null, 'text-wrap-mode' => $initial ? false : null],
            'white-space-collapse' => [$name => $initial ? 'collapse' : null],
            'text-wrap' => ['text-wrap-mode' => $initial ? false : null, 'text-wrap-style' => $initial ? 'auto' : null],
            'text-wrap-mode' => [$name => $initial ? false : null],
            'text-wrap-style' => [$name => $initial ? 'auto' : null],
            'overflow-wrap', 'word-wrap' => ['overflow-wrap' => $initial ? 'normal' : null],
            'word-break' => [$name => $initial ? 'normal' : null],
            'hyphens' => [$name => $initial ? 'manual' : null],
            'hyphenate-character' => [$name => $initial ? '-' : null],
            'line-break' => [$name => $initial ? false : null],
            'widows', 'orphans' => [$name => $initial ? 2 : null],
            'tab-size' => [$name => $initial ? Length::parse('8', unitless: true) : null],
            'print-color-adjust' => [$name => $initial ? 'economy' : null],
            'forced-color-adjust' => [$name => $initial ? 'auto' : null],
            'writing-mode' => [$name => 'horizontal-tb'],
            'direction' => [$name => 'ltr'],
            default => null,
        };
    }

    private static function underlinePosition(string $value): array
    {
        if ($value === 'auto') {
            return ['text-underline-position' => 'auto'];
        }
        $parts = Tokenizer::components($value, 2);
        if (!$parts) {
            return [];
        }
        $position = $side = null;
        foreach ($parts as $part) {
            if ($position === null && ($part === 'under' || $part === 'from-font')) {
                $position = $part;
            } elseif ($side === null && ($part === 'left' || $part === 'right')) {
                $side = $part;
            } else {
                return [];
            }
        }

        return ['text-underline-position' => trim($position.' '.$side)];
    }

    private static function underlineOffset(string $value, bool $viewport): array
    {
        $offset = match ($value) {
            'initial', 'auto' => 'auto',
            'inherit', 'unset' => 'inherit',
            default => LengthComparison::parse($value, $viewport),
        };

        return $offset === null ? [] : ['text-underline-offset' => $offset];
    }

    private static function outline(string $name, string $value, bool $viewport): array
    {
        if ($name !== 'outline-offset') {
            return self::borderOrOutline($name, $value, $viewport);
        }
        $offset = match ($value) {
            'initial', 'unset' => Length::parse('0'),
            'inset', 'inherit' => $value,
            default => self::lineLength($value, $viewport),
        };

        return $offset === null ? [] : [$name => $offset];
    }

    private static function visibility(string $value): array
    {
        return match ($value) {
            'visible', 'hidden', 'collapse' => ['visibility' => $value],
            'initial' => ['visibility' => 'visible'],
            'inherit', 'unset' => ['visibility' => null],
            default => [],
        };
    }

    private static function page(string $name, string $value): array
    {
        if ($name === 'visibility') {
            return self::visibility($value);
        }
        if ($name === 'box-sizing' || in_array($name, self::ALIGNMENT_PROPERTIES, true)) {
            return self::element($name, $value);
        }
        $name = self::physicalDimension($name);
        if (preg_match('/\A(?:(?:min|max)-)?(?:width|height)\z/', $name)) {
            return self::dimension($name, $value, allowZero: $name !== 'width' && $name !== 'height');
        }
        if (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
            return self::spacing($parts[1], $parts[2] ?? null, $value, page: true);
        }
        if ($name === 'marks') {
            $marks = match (Tokenizer::components($value, 2)) {
                ['none'], ['initial'], ['unset'], ['inherit'] => PageMarks::None,
                ['crop'] => PageMarks::Crop,
                ['cross'] => PageMarks::Cross,
                ['crop', 'cross'], ['cross', 'crop'] => PageMarks::CropCross,
                default => null,
            };

            return $marks === null ? [] : [$name => $marks];
        }

        if ($name === 'bleed') {
            if (in_array($value, ['auto', 'initial', 'unset', 'inherit'], true)) {
                return [$name => 'auto'];
            }
            $length = CalculationParser::physicalLength($value);

            return $length === null ? [] : [$name => $length];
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

    private static function counters(string $value, string $property, bool $page, array $strings): array
    {
        $error = $page ? 'Galley does not support this page counter declaration.'
            : 'Galley does not support this counter declaration on an element.';
        if ($value === '') {
            throw new InvalidArgumentException($error);
        }
        $increment = $property === 'counter-increment';
        $allowReversed = !$page && $property === 'counter-reset';
        $counters = [];
        $hasPage = false;
        $offset = 0;
        while ($offset < strlen($value)) {
            if ($allowReversed && preg_match(self::REVERSED_COUNTER, $value, $token, 0, $offset)) {
                $amount = null;
            } elseif (preg_match(Tokenizer::ESCAPABLE_IDENTIFIER_TOKEN, $value, $token, 0, $offset)) {
                $amount = $increment ? 1 : 0;
            } else {
                throw new InvalidArgumentException($error);
            }
            $offset += strlen($token[0]);
            $name = Tokenizer::identifierValue($token[1], $strings);
            if ($value === $token[1] && in_array(strtolower($name), ['none', 'initial', 'unset'], true)) {
                break;
            }
            $reversedList = $amount === null && $name === 'list-item';
            if (self::isReservedName($name)) {
                throw new InvalidArgumentException($error);
            }
            if (!$page && ($name === 'page' || $name === 'pages')) {
                throw new InvalidArgumentException('Use the page and pages counters only in page margins, running titles or bookmarks.');
            }
            // A reversed counter can follow a counter with no explicit amount. Apply `reversed()` to the next name.
            if (preg_match('/([+-]?\d++)(?![a-z0-9_\x1e\x80-\xff-])\s*/Ai', $value, $token, 0, $offset)) {
                $offset += strlen($token[0]);
                $number = $token[1];
                if ($number < -2147483648 || $number > 2147483647) {
                    throw new InvalidArgumentException($error);
                }
                $amount = intval($number);
            } elseif (preg_match('/(?!reversed\()[a-z]++\(/Ai', $value, $token, 0, $offset)) {
                $end = Tokenizer::functionEnd($value, $offset + strlen($token[0]) - 1)
                    ?? throw new InvalidArgumentException($error);
                // Counter names are case-sensitive. Only the calculation may be lowercased.
                $expression = strtolower(substr($value, $offset, $end - $offset));
                $amount = self::calculatedInteger($expression) ?? throw new InvalidArgumentException($error);
                $offset = $end + strspn($value, " \t\r\n\f\v", $end);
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

    private static function intrinsicSize(string $name, string $value): array
    {
        $width = 'contain-intrinsic-width';
        $height = 'contain-intrinsic-height';
        $shorthand = $name === 'contain-intrinsic-size';
        if (in_array($value, ['initial', 'unset', 'inherit'], true)) {
            return array_fill_keys($shorthand ? [$width, $height] : [$name], $value === 'inherit' ? 'inherit' : null);
        }

        $tokens = Tokenizer::components($value, $shorthand ? 4 : 2);
        if (!$tokens) {
            return [];
        }
        $sizes = [];
        while ($tokens !== []) {
            $token = array_shift($tokens);
            if ($token === 'auto') {
                // Static PDF rendering has no previously rendered size for `auto` to reuse.
                $token = array_shift($tokens) ?? '';
            }
            if ($token === 'none') {
                $sizes[] = null;
                continue;
            }
            $length = str_contains($token, '(')
                ? LengthComparison::parse($token, viewport: true, percentage: false)
                : Length::parse($token, viewport: true, signed: true);
            if ($length === null || ($length instanceof Length && str_starts_with($token, '-') && !$length->isZero())) {
                return [];
            }
            $sizes[] = $length;
        }
        if (!$shorthand) {
            return count($sizes) === 1 ? [$name => $sizes[0]] : [];
        }

        return match (count($sizes)) {
            1 => [$width => $sizes[0], $height => $sizes[0]],
            2 => [$width => $sizes[0], $height => $sizes[1]],
            default => [],
        };
    }

    private static function dimension(string $name, string $value, bool $allowZero = true, bool $viewport = false): array
    {
        if ($value === 'inherit') {
            return [$name => $value];
        }
        $default = str_starts_with($name, 'max-') ? 'none' : 'auto';
        if ($value === 'initial' || $value === 'unset' || $value === $default) {
            return [$name => null];
        }
        if (str_contains($value, '(')) {
            $length = LengthComparison::parse($value, $viewport);

            return $length === null ? [] : [$name => $length];
        }
        $length = Length::parse($value, percentage: true, viewport: $viewport);

        return $length === null || (!$allowZero && $length->isZero()) ? [] : [$name => $length];
    }

    private static function pageLiteral(string $value, bool $percentage = false): Length|LengthCalculation|null
    {
        $length = Length::parse($value, percentage: $percentage, physical: true);
        if ($length === null || $length->isPercentage() || $length->isZero() || $length->pagePixels !== null) {
            return $length;
        }

        return LengthSum::single($length);
    }

    private static function pageSize(string $value): array
    {
        if ($value === 'initial' || $value === 'unset') {
            return ['size' => 'auto'];
        }
        if (in_array($value, ['auto', 'portrait', 'landscape'], true)) {
            return ['size' => $value];
        }
        $dimensions = Tokenizer::components($value, 2);
        if (!$dimensions) {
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
        $sizes = [];
        foreach ($dimensions as $dimension) {
            $length = str_contains($dimension, '(')
                ? self::fractionalCalculation($dimension, viewport: false)
                : self::pageLiteral($dimension);
            if ($length === null || ($length instanceof Length && $length->isZero())) {
                return [];
            }
            $sizes[] = $length;
        }

        return ['size' => [$sizes[0], $sizes[1] ?? $sizes[0]]];
    }

    public static function counterStyleName(string $token, array $strings, bool $definition = false): string
    {
        $name = self::customIdentifier($token, $strings);
        if ($name === null || strtolower($name) === 'none' || ($definition && in_array(strtolower($name), [
            'decimal', 'disc', 'circle', 'square', 'disclosure-open', 'disclosure-closed',
        ], true))) {
            throw new InvalidArgumentException('Galley does not support this @counter-style rule.');
        }

        return CounterStyle::key($name);
    }

    public static function counterStyle(string $css, array $strings): CounterSymbols|CounterExtension
    {
        $error = 'Galley does not support this @counter-style rule.';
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
        foreach (self::split($css, $strings, counterStyle: true) as [$descriptor, $value, $important]) {
            if ($important) {
                throw new InvalidArgumentException($error);
            }
            if ($descriptor === 'system') {
                if (preg_match('/\Aextends\s+(\S+)\z/i', $value, $match)) {
                    $base = self::counterStyleName($match[1], $strings);
                    continue;
                }
                $base = null;
                if (!preg_match('/\A(cyclic|numeric|alphabetic|symbolic|fixed|additive)(?:(?:\s++|(?=\+))(.+))?\z/is', $value, $match)) {
                    throw new InvalidArgumentException($error);
                }
                $system = strtolower($match[1]);
                $first = 1;
                if (isset($match[2])) {
                    if ($system !== 'fixed') {
                        throw new InvalidArgumentException($error);
                    }
                    $first = self::integerValue($match[2]) ?? throw new InvalidArgumentException($error);
                }
            } elseif ($descriptor === 'symbols') {
                $symbols = CounterSymbols::parseSymbols($value, $strings) ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'additive-symbols') {
                $additiveSymbols = [];
                foreach (Tokenizer::splitList($value, ',') as $pair) {
                    [$weight, $symbol] = self::weightedSymbol($pair, $strings) ?? throw new InvalidArgumentException($error);
                    if ($additiveSymbols !== [] && $weight >= array_key_last($additiveSymbols)) {
                        throw new InvalidArgumentException($error);
                    }
                    $additiveSymbols[$weight] = $symbol;
                }
            } elseif ($descriptor === 'range') {
                $ranges = self::counterRanges($value) ?? throw new InvalidArgumentException($error);
            } elseif ($descriptor === 'fallback') {
                $fallback = self::counterStyleName($value, $strings);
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
        foreach (Tokenizer::splitList($value, ',') as $range) {
            $parts = self::descriptorPair($range);
            if ($parts === null) {
                return null;
            }
            $low = $parts[0] === 'infinite' ? PHP_INT_MIN : self::integerValue($parts[0], clampLiteral: true);
            $high = $parts[1] === 'infinite' ? PHP_INT_MAX : self::integerValue($parts[1], clampLiteral: true);
            if ($low === null || $high === null || $low > $high) {
                return null;
            }
            $ranges[] = [$low, $high];
        }

        return $ranges;
    }

    private static function descriptorPair(string $value): ?array
    {
        // Adjacent tokens in CSS descriptor pairs remain distinct when no whitespace separates them.
        if (preg_match('/\A[a-z]++\(/i', $value, $match)) {
            $end = Tokenizer::functionEnd($value, strlen($match[0]) - 1);
            if ($end === null) {
                return null;
            }
        } elseif (preg_match(self::DESCRIPTOR_PART, $value, $match)) {
            $end = strlen($match[0]);
        } else {
            return null;
        }

        return [substr($value, 0, $end), ltrim(substr($value, $end))];
    }

    private static function weightedSymbol(string $value, array $strings): ?array
    {
        $parts = self::descriptorPair($value);
        if ($parts === null) {
            return null;
        }
        [$weight, $symbol] = $parts;
        if (self::customIdentifier($weight, $strings) !== null || $weight[0] === "\x1f") {
            [$weight, $symbol] = [$symbol, $weight];
        }
        $width = self::integerValue($weight, 0);
        $symbols = CounterSymbols::parseSymbols($symbol, $strings);
        if ($width === null || count($symbols ?? []) !== 1) {
            return null;
        }

        return [$width, $symbols[0]];
    }

    public static function marginBox(?string $box, string $css, array $strings, array $styles = []): array
    {
        $declarations = [];
        $prefix = $box === null ? '' : '@'.$box.'.';
        foreach (self::split($css, $strings) as $declaration => [$name, $value, $important]) {
            $name = self::physicalDimension($name);
            $defaults = self::variableProperties($name, $value, $declaration, $strings, page: true, marginBox: true)
                ?? self::textDefaults($name, strtolower($value), page: true);
            if ($defaults !== null) {
                $properties = $defaults;
            } elseif (self::isFont($name)) {
                $properties = self::fontDeclarations($name, strtolower($value), $strings);
            } elseif (in_array($name, self::BACKGROUND_PROPERTIES, true)) {
                $properties = self::background($name, strtolower($value));
            } elseif ($name === 'border' || str_starts_with($name, 'border-')) {
                $properties = self::borderOrOutline($name, strtolower($value), viewport: false);
            } elseif ($name === 'outline' || str_starts_with($name, 'outline-')) {
                $properties = self::outline($name, strtolower($value), viewport: false);
            } elseif (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
                $properties = self::spacing($parts[1], $parts[2] ?? null, strtolower($value), marginBox: true);
            } elseif ($name === 'text-underline-offset') {
                $properties = self::underlineOffset(strtolower($value), viewport: false);
            } elseif ($name === 'text-underline-position') {
                $properties = self::underlinePosition(strtolower($value));
            } elseif ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
                $properties = TextDecoration::parse($name, strtolower($value), viewport: false);
            } elseif ($name === 'box-sizing' || in_array($name, self::ALIGNMENT_PROPERTIES, true)) {
                $properties = self::element($name, strtolower($value));
            } elseif (preg_match('/\A(?:(?:min|max)-)?(?:width|height)\z/', $name)) {
                $value = strtolower($value);
                $properties = $value === 'max-content' ? [$name => $value] : self::dimension($name, $value);
            } elseif ($name === 'content') {
                $properties = [$name => MarginContent::parse($value, $strings, $styles)];
            } elseif ($name === 'quotes') {
                $properties = self::quotes(strtolower($value), $strings);
            } elseif ($name === 'visibility') {
                $properties = self::visibility(strtolower($value));
            } elseif ($name === 'vertical-align' && in_array(strtolower($value), ['initial', 'unset'], true)) {
                $properties = [$name => null];
            } else {
                $value = strtolower($value);
                $value = match ($name) {
                    'color' => Color::paintToken($value, partial: false),
                    'text-transform' => TextTransform::tryFrom($value),
                    'text-indent' => TextIndent::parse($value, viewport: false),
                    'letter-spacing', 'word-spacing' => TextSpacing::parse($value, viewport: false),
                    'vertical-align' => in_array($value, ['top', 'middle', 'bottom'], true) ? $value : null,
                    'z-index' => self::stackLevel($value),
                    default => null,
                };
                $properties = $value === null ? [] : [$name => $value];
            }
            if ($properties === []) {
                throw new InvalidArgumentException('Galley does not support this declaration in a page margin box.');
            }
            foreach ($properties as $property => $parsed) {
                $declarations[] = [$prefix.$property, $parsed, $important];
            }
        }

        return $declarations;
    }

    private static function calculatedInteger(string $value, int $minimum = -2147483648): ?int
    {
        // The CSS range is checked after rounding the result. Literal integers must already fit the range.
        $result = CalculationParser::integer($value);

        return $result === null ? null : max($minimum, min(2147483647, $result));
    }

    private static function stackLevel(string $value): ?int
    {
        if (in_array($value, ['auto', 'initial', 'unset', 'inherit'], true)) {
            return 0;
        }

        return self::integerValue($value);
    }

    private static function integerValue(string $value, int $minimum = -2147483648, bool $clampLiteral = false): ?int
    {
        if (str_contains($value, '(')) {
            return self::calculatedInteger(strtolower($value), $minimum);
        }
        if (!preg_match('/\A([+-]?)(\d++)\z/', $value, $parts)) {
            return null;
        }
        $digits = ltrim($parts[2], '0');
        $result = filter_var($parts[1].($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => 2147483647],
        ]);
        if ($result !== false) {
            return $result;
        }

        // Range bounds clamp to the supported interval even for literal integers, while other literal integers are rejected on overflow.
        return $clampLiteral ? ($parts[1] === '-' ? $minimum : 2147483647) : null;
    }

    private static function isFont(string $name): bool
    {
        return $name === 'font' || in_array($name, self::FONT_LONGHANDS, true);
    }

    private static function fontDeclarations(string $name, string $value, array $strings): array
    {
        $keyword = $value;
        if (($name === 'font' || $name === 'font-family') && str_contains($value, "\x1e")
            && preg_match('/\A'.Tokenizer::ESCAPABLE_IDENTIFIER.'\z/u', $value)) {
            $keyword = strtolower(Tokenizer::identifierValue($value, $strings));
        }
        if (in_array($keyword, ['initial', 'inherit', 'unset'], true)) {
            // unset is equivalent to inherit only while every supported font
            // longhand inherits by default.
            return array_fill_keys($name === 'font' ? self::FONT_LONGHANDS : [$name],
                $keyword === 'unset' ? 'inherit' : $keyword);
        }
        if ($name === 'font') {
            return self::fontShorthand($value, $strings);
        }
        $property = self::fontProperty($name, $value, $strings);

        return $property === null ? [] : [$name => $property];
    }

    private static function fontPart(string $value, int &$offset): ?string
    {
        if (!preg_match('~(*UTF)\G(?:'.Tokenizer::ESCAPABLE_IDENTIFIER.'|[^\s/\x1f%]++%?)~', $value, $match, 0, $offset)) {
            return null;
        }
        $end = $offset + strlen($match[0]);
        if (($value[$end] ?? '') === '(') {
            $end = Tokenizer::functionEnd($value, $end);
            if ($end === null) {
                return null;
            }
        }
        $part = substr($value, $offset, $end - $offset);
        $offset = $end + strspn($value, " \t\r\n\f\v", $end);

        return $part;
    }

    private static function fontShorthand(string $value, array $strings): array
    {
        $style = $weight = null;
        $offset = 0;
        // Before the font size, each `normal` can fill one unset slot for
        // style, variant, weight or width.
        for ($i = 0; $i <= 4; ++$i) {
            $part = self::fontPart($value, $offset);
            if ($part === null) {
                break;
            }
            if ($part === 'normal') {
                continue;
            }
            if ($style === null && ($slant = self::fontProperty('font-style', $part, $strings)) !== null) {
                $style = $slant;
                if ($part === 'oblique') {
                    // A calculation after `oblique` may represent the weight or size. Consume it as an angle only when it evaluates to an angle.
                    $next = $offset;
                    $angle = self::fontPart($value, $next);
                    if ($angle !== null && ($face = self::oblique($angle)) !== null) {
                        $style = $face;
                        $offset = $next;
                    }
                }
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
                $offset += strspn($value, " \t\r\n\f\v", $offset);
                $part = self::fontPart($value, $offset);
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

    private static function fontProperty(string $name, string $value, array $strings): Font|FontSizeKeyword|string|Length|LengthCalculation|LengthScale|null
    {
        if ($name === 'font-size' || $name === 'line-height') {
            if ($name === 'font-size' && ($keyword = FontSizeKeyword::tryFrom($value)) !== null) {
                return $keyword;
            }
            if ($name === 'line-height' && $value === 'normal') {
                return $value;
            }
            if (str_contains($value, '(')) {
                return $name === 'line-height'
                    ? LengthComparison::lengthOrNumber($value, viewport: false, percentage: true)
                    : LengthComparison::parse($value, viewport: false);
            }
            $length = Length::parse($value, percentage: true, unitless: $name === 'line-height');

            return $length === null || $length->isZero() ? null : $length;
        }

        return match ($name) {
            'font-family' => self::fontFamily($value, $strings)
                ?? throw new InvalidArgumentException('Use a valid font-family list with at least one supported family.'),
            'font-style' => in_array($value, ['normal', 'italic', 'oblique'], true) ? $value
                : (preg_match('/\Aoblique(?:\s++|(?=[+.]))(.+)\z/s', $value, $match) ? self::oblique($match[1]) : null),
            'font-weight' => FontWeight::parse($value),
            default => null,
        };
    }

    private static function oblique(string $angle): ?string
    {
        if (str_contains($angle, '(')) {
            $value = CalculationParser::angle($angle);
        } elseif (preg_match('/\A([+-]?)('.LengthScale::NUMBER.')(deg|grad|turn|rad)\z/', $angle, $match)) {
            $value = (new LengthScale())->by($match[2], $match[1] === '-', false);
            $limit = match ($match[3]) {
                'deg' => new LengthScale(90),
                'grad' => new LengthScale(100),
                'turn' => new LengthScale(1, 4),
                // At 18 decimal places, this is the largest supported radian literal that does not exceed a right angle.
                'rad' => new LengthScale(1570796326794896619, 1000000000000000000),
            };
            if ($value !== null && $value->absolute()->compare($limit) > 0) {
                return null;
            }
        } else {
            return null;
        }
        if ($value === null) {
            return null;
        }

        // Built-in faces have no negative slant, so preserve the angle's sign when clamping to the CSS range.
        return $value->numerator > 0 && $value->sign > 0 ? 'oblique' : 'normal';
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
                // Check identifier spelling before decoding escapes. Escaped commas and spaces remain part of
                // the family name.
                $words = preg_split('/\s+/', $entry);
                foreach ($words as $index => $token) {
                    if (!preg_match('/\A'.Tokenizer::ESCAPABLE_IDENTIFIER.'\z/u', $token)) {
                        return null;
                    }
                    $word = strtolower(Tokenizer::identifierValue($token, $strings));
                    $words[$index] = $word;
                    if (in_array($word, self::RESERVED_IDENTIFIERS, true)
                        || in_array($word, [
                            'revert-rule', 'caption', 'icon', 'menu', 'message-box', 'small-caption', 'status-bar',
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
                $family = match ($words[0]) {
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

    public static function customIdentifier(string $token, array $strings): ?string
    {
        if (!preg_match('/\A'.Tokenizer::ESCAPABLE_IDENTIFIER.'\z/u', $token)) {
            return null;
        }
        $name = Tokenizer::identifierValue($token, $strings);

        return in_array(strtolower($name), self::RESERVED_IDENTIFIERS, true) ? null : $name;
    }

    public static function isReservedName(string $name): bool
    {
        $keyword = strtolower($name);

        return $keyword === 'none' || in_array($keyword, self::RESERVED_IDENTIFIERS, true);
    }

    public static function isCustomIdentifier(string $value): bool
    {
        return preg_match('/\A'.Tokenizer::IDENTIFIER.'\z/u', $value) === 1
            && !in_array(strtolower($value), self::RESERVED_IDENTIFIERS, true);
    }

    private static function baselineShift(string $value): LengthCalculation|string|null
    {
        return match ($value) {
            'sub', 'super', 'top', 'center', 'bottom' => $value,
            default => LengthComparison::parse($value, viewport: true),
        };
    }

    private static function verticalAlign(string $name, string $value): array
    {
        if ($value === 'initial' || $value === 'unset' || $value === 'inherit') {
            $defaults = $value === 'inherit' ? array_fill_keys(array_keys(self::VERTICAL_DEFAULTS), 'inherit')
                : self::VERTICAL_DEFAULTS;

            return $name === 'vertical-align' ? $defaults : [$name => $defaults[$name]];
        }
        if ($name !== 'vertical-align') {
            $parsed = match ($name) {
                'baseline-source' => in_array($value, ['auto', 'first', 'last'], true) ? $value : null,
                'alignment-baseline' => in_array($value, self::BASELINES, true) ? $value : null,
                'baseline-shift' => self::baselineShift($value),
                default => null,
            };

            return $parsed === null ? [] : [$name => $parsed];
        }

        $parts = Tokenizer::components($value, 3);
        if (!$parts) {
            return [];
        }
        $properties = [];
        foreach ($parts as $part) {
            if ($part === 'first' || $part === 'last') {
                $property = 'baseline-source';
            } elseif (in_array($part, self::BASELINES, true)) {
                $property = 'alignment-baseline';
            } else {
                $property = 'baseline-shift';
                $part = self::baselineShift($part);
            }
            if ($part === null || isset($properties[$property])) {
                return [];
            }
            $properties[$property] = $part;
        }

        return $properties + self::VERTICAL_DEFAULTS;
    }

    private static function colorScheme(string $value): bool
    {
        if (in_array($value, ['normal', 'initial', 'inherit', 'unset', 'revert', 'revert-layer'], true)) {
            return true;
        }

        $schemes = preg_split('/\s+/', $value);
        if ($schemes[0] === 'only') {
            array_shift($schemes);
        } elseif (end($schemes) === 'only') {
            array_pop($schemes);
        }
        foreach ($schemes as $scheme) {
            if (in_array($scheme, ['normal', 'only', 'revert-rule'], true) || !self::isCustomIdentifier($scheme)) {
                return false;
            }
        }

        return $schemes !== [];
    }

    public static function scrollContainer(array $properties): bool
    {
        return in_array($properties['overflow-x'] ?? null, self::SCROLLABLE, true)
            || in_array($properties['overflow-y'] ?? null, self::SCROLLABLE, true);
    }

    private static function element(string $name, string $value): array
    {
        if ($name === 'vertical-align' || isset(self::VERTICAL_DEFAULTS[$name])) {
            return self::verticalAlign($name, $value);
        }
        if ($name === 'text-decoration' || str_starts_with($name, 'text-decoration-')) {
            return TextDecoration::parse($name, $value);
        }
        if ($name === 'color-scheme') {
            // Galley supports only the light scheme.
            // If a valid list includes light, Galley uses light directly. Otherwise, Galley falls back to light.
            return self::colorScheme($value) ? [$name => 'light'] : [];
        }
        if (($name === 'writing-mode' && $value === 'horizontal-tb') || ($name === 'direction' && $value === 'ltr')) {
            return [$name => $value];
        }

        $name = self::physicalDimension($name);
        if (in_array($name, ['contain-intrinsic-size', 'contain-intrinsic-width', 'contain-intrinsic-height'], true)) {
            return self::intrinsicSize($name, $value);
        }
        if (str_starts_with($name, 'page-break-')) {
            if (!in_array($value, ['auto', 'avoid', 'always', 'left', 'right', 'initial', 'unset', 'inherit'], true)) {
                return [];
            }
            $name = substr($name, 5);
        }
        if ($name === 'margin-break') {
            return match ($value) {
                'auto', 'initial', 'unset' => [$name => 'auto'],
                'keep', 'discard', 'inherit' => [$name => $value],
                default => [],
            };
        }
        if (in_array($name, ['break-before', 'break-after', 'break-inside'], true)) {
            if ($value === 'inherit') {
                return [$name => $value];
            }
            $break = match ($value) {
                'initial', 'unset' => PageBreak::Auto,
                'always', 'all' => PageBreak::Forced,
                'avoid-page' => PageBreak::Avoid,
                'recto' => PageBreak::Right,
                'verso' => PageBreak::Left,
                default => PageBreak::tryFrom($value),
            };

            return $break === null || ($name === 'break-inside' && $break->forcesPage())
                ? [] : [$name => $break];
        }
        if (in_array($name, ['bookmark-level', 'widows', 'orphans'], true)) {
            if ($name === 'bookmark-level' && in_array($value, ['none', 'initial', 'unset'], true)) {
                return [$name => null];
            }
            $level = self::integerValue($value, 1);

            return $level === null ? [] : [$name => $level];
        }
        if ($name === 'bookmark-state') {
            return match ($value) {
                'open', 'initial', 'unset' => [$name => 'open'],
                'closed' => [$name => 'closed'],
                default => [],
            };
        }
        if ($name === 'overflow-clip-margin') {
            if ($value === 'inherit') {
                return [$name => $value];
            }
            if ($value === 'initial' || $value === 'unset') {
                return [$name => ['padding-box', null]];
            }
            $parts = Tokenizer::components($value, 2);
            if ($parts === null || $parts === []) {
                return [];
            }
            $box = $length = null;
            foreach ($parts as $part) {
                if ($box === null && in_array($part, self::VISUAL_BOXES, true)) {
                    $box = $part;
                } elseif ($length === null) {
                    $length = LengthComparison::parse($part, viewport: true, percentage: false);
                    if ($length === null) {
                        return [];
                    }
                } else {
                    return [];
                }
            }

            return [$name => [$box ?? 'padding-box', $length]];
        }
        if ($name === 'overflow' || in_array($name, self::OVERFLOW_AXES, true)) {
            if (in_array($value, ['initial', 'unset', 'inherit'], true)) {
                $axes = [$value === 'inherit' ? 'inherit' : 'visible'];
            } else {
                $axes = preg_split('/\s+/', $value, 3);
                if (count($axes) > ($name === 'overflow' ? 2 : 1) || array_diff($axes, self::OVERFLOW_VALUES) !== []) {
                    return [];
                }
            }
            $x = $axes[0] === 'overlay' ? 'auto' : $axes[0];
            if ($name === 'overflow') {
                $y = $axes[1] ?? $x;

                return ['overflow-x' => $x, 'overflow-y' => $y === 'overlay' ? 'auto' : $y];
            }
            $axis = $name === 'overflow-x' || $name === 'overflow-inline' ? 'overflow-x' : 'overflow-y';

            return [$axis => $x];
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
            if (str_contains($value, '(')) {
                $size = LengthComparison::lengthOrNumber($value, viewport: true, percentage: false);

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
        if ($name === 'text-wrap') {
            $wrap = $style = null;
            foreach (preg_split('/\s+/', $value) as $part) {
                if ($wrap === null && ($part === 'wrap' || $part === 'nowrap')) {
                    $wrap = $part === 'nowrap';
                } elseif ($style === null && in_array($part, self::WRAP_STYLES, true)) {
                    $style = $part;
                } else {
                    return [];
                }
            }

            return ['text-wrap-mode' => $wrap ?? false, 'text-wrap-style' => $style ?? 'auto'];
        }
        if ($name === 'text-wrap-mode') {
            return in_array($value, ['wrap', 'nowrap'], true) ? [$name => $value === 'nowrap'] : [];
        }
        if ($name === 'text-wrap-style') {
            return in_array($value, self::WRAP_STYLES, true) ? [$name => $value] : [];
        }
        if ($name === 'white-space-collapse') {
            return in_array($value, self::WHITE_SPACE_COLLAPSE, true) ? [$name => $value] : [];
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
        if ($name === 'print-color-adjust') {
            return in_array($value, ['exact', 'economy'], true) ? [$name => $value] : [];
        }
        if ($name === 'forced-color-adjust') {
            return in_array($value, ['auto', 'none', 'preserve-parent-color'], true) ? [$name => $value] : [];
        }
        if (preg_match('/\A(margin|padding)(?:-(.+))?\z/', $name, $parts)) {
            return self::spacing($parts[1], $parts[2] ?? null, $value);
        }
        if (in_array($name, ['width', 'min-width', 'max-width', 'height', 'min-height', 'max-height'], true)) {
            return self::dimension($name, $value, viewport: true);
        }

        return [];
    }

    private static function physicalDimension(string $name): string
    {
        // Mapping logical properties during parsing assumes every element uses horizontal-tb and ltr.
        return match ($name) {
            'contain-intrinsic-inline-size' => 'contain-intrinsic-width',
            'contain-intrinsic-block-size' => 'contain-intrinsic-height',
            'inline-size' => 'width',
            'min-inline-size' => 'min-width',
            'max-inline-size' => 'max-width',
            'block-size' => 'height',
            'min-block-size' => 'min-height',
            'max-block-size' => 'max-height',
            default => $name,
        };
    }

    private static function lineWidth(string $value, bool $viewport): Length|LengthCalculation|null
    {
        $value = match ($value) {
            'thin' => '1px',
            'medium' => self::MEDIUM_LINE_WIDTH_PX.'px',
            'thick' => '5px',
            default => $value,
        };
        return str_starts_with($value, '-') ? null : self::lineLength($value, $viewport);
    }

    private static function lineLength(string $value, bool $viewport): Length|LengthCalculation|null
    {
        if (!str_contains($value, '(')) {
            return Length::parse($value, viewport: $viewport, signed: true, snapAsLine: true);
        }

        return self::fractionalCalculation($value, $viewport);
    }

    private static function fractionalCalculation(string $value, bool $viewport): ?LengthCalculation
    {
        if (str_contains($value, '%')) {
            return null;
        }
        $length = CalculationParser::parse($value, $viewport, fractional: true);

        return $length instanceof LengthCalculation ? $length : null;
    }

    private static function background(string $name, string $value): array
    {
        if ($value === 'inherit' || $value === 'initial' || $value === 'unset') {
            $defaults = $value === 'inherit'
                ? array_fill_keys(array_keys(self::BACKGROUND_DEFAULTS), 'inherit') : self::BACKGROUND_DEFAULTS;
            return $name === 'background' ? $defaults : [$name => $defaults[$name]];
        }
        if ($name === 'background-clip') {
            return in_array($value, self::VISUAL_BOXES, true) ? [$name => $value] : [];
        }
        if ($name === 'background-color') {
            $color = Color::paintToken($value);

            return $color === null ? [] : [$name => $color === Color::TRANSPARENT ? null : $color];
        }

        $parts = Tokenizer::components($value, 4, paint: true);
        if (!$parts) {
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
                $color = Color::paintToken($part);
                if (array_key_exists('background-color', $properties) || $color === null) {
                    return [];
                }
                $properties['background-color'] = $color === Color::TRANSPARENT ? null : $color;
            }
        }

        return $properties + self::BACKGROUND_DEFAULTS;
    }

    private static function borderOrOutline(string $name, string $value, bool $viewport): array
    {
        if ($value === 'initial' || $value === 'unset') {
            $value = match (true) {
                str_ends_with($name, '-width') => 'medium',
                $name === 'outline-color' => 'auto',
                str_ends_with($name, '-color') => Color::CURRENT,
                default => 'none',
            };
        }
        if (preg_match('/\Aborder(?:-([a-z-]+))?-(width|style|color)\z/', $name, $parts)) {
            $side = $parts[1] === '' ? null : $parts[1];
            $edges = self::edges($side);
            $property = $parts[2];
            $declarations = [];
            foreach (self::edgeValues($edges, $value, $property === 'color') as $edge => $token) {
                $parsed = $value === 'inherit' ? $value : match ($property) {
                    'width' => self::lineWidth($token, $viewport),
                    'style' => in_array($token, self::LINE_STYLES, true) ? $token : null,
                    'color' => Color::paintToken($token),
                };
                if ($parsed === null) {
                    return [];
                }
                $declarations['border-'.$edge.'-'.$property] = $parsed;
            }

            return $declarations;
        }
        if (str_starts_with($name, 'outline-')) {
            $parsed = match ($name) {
                'outline-style' => in_array($value, ['auto', 'inherit', ...self::OUTLINE_STYLES], true) ? $value : null,
                'outline-color' => in_array($value, ['auto', 'inherit'], true) ? $value : Color::paintToken($value),
                'outline-width' => $value === 'inherit' ? $value : self::lineWidth($value, $viewport),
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

        $components = $value === 'inherit'
            ? array_fill_keys(['width', 'style', 'color'], $value)
            : self::lineComponents($value, $viewport, $name === 'outline');
        $declarations = [];
        foreach ($components as $property => $component) {
            foreach ($prefixes as $prefix) {
                $declarations[$prefix.'-'.$property] = $component;
            }
        }

        return $declarations;
    }

    private static function lineComponents(string $value, bool $viewport, bool $outline): array
    {
        $parts = Tokenizer::components($value, 3, paint: true);
        if (!$parts) {
            return [];
        }
        $allowed = $outline ? self::OUTLINE_STYLES : self::LINE_STYLES;
        $width = $style = $color = null;
        $automatic = 0;
        foreach ($parts as $part) {
            if ($outline && $part === 'auto') {
                ++$automatic;
            } elseif ($style === null && in_array($part, $allowed, true)) {
                $style = $part;
            } elseif ($width === null && ($length = self::lineWidth($part, $viewport)) !== null) {
                $width = $length;
            } elseif ($color === null) {
                $color = Color::paintToken($part);
                if ($color === null) {
                    return [];
                }
            } else {
                return [];
            }
        }

        // A lone `auto` sets both the style and color. Adding an explicit style or color leaves only the other
        // component as `auto`, regardless of word order.
        if ($automatic > 0) {
            if ($automatic > ($style === null ? 1 : 0) + ($color === null ? 1 : 0)) {
                return [];
            }
            $style ??= 'auto';
        }

        return [
            'width' => $width ?? self::lineWidth('medium', $viewport),
            'style' => $style ?? 'none',
            'color' => $color ?? ($outline ? 'auto' : Color::CURRENT),
        ];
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

    private static function edgeValues(array $edges, string $value, bool $colors = false): array
    {
        if ($edges === []) {
            return [];
        }
        $values = Tokenizer::components($value, count($edges), paint: $colors);
        if (!$values) {
            return [];
        }

        return array_combine($edges, array_slice(self::expandSides($values), 0, count($edges)));
    }

    private static function spacing(
        string $property, ?string $side, string $value, bool $marginBox = false, bool $page = false,
    ): array {
        $declarations = [];
        if ($value === 'initial' || $value === 'unset') {
            $value = '0';
        }
        foreach (self::edgeValues(self::edges($side), $value) as $edge => $token) {
            $name = $property.'-'.$edge;
            if ($value === 'inherit') {
                $declarations[$name] = 'inherit';
                continue;
            }
            if ($property === 'margin' && $token === 'auto') {
                $declarations[$name] = null;
                continue;
            }
            $block = !$page && !$marginBox;
            $length = match (true) {
                $page && !str_contains($token, '(') => self::pageLiteral($token, percentage: true),
                !str_contains($token, '(') => Length::parse($token, percentage: true, viewport: $block,
                    signed: $marginBox && $property === 'margin'),
                $page && !str_contains($token, '%') => self::fractionalCalculation($token, viewport: false),
                default => LengthComparison::parse($token, viewport: $block),
            };
            if ($length === null) {
                return [];
            }
            $declarations[$name] = $length;
        }

        return $declarations;
    }
}
