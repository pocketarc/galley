<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Generator;
use InvalidArgumentException;
use PocketArc\Galley\Css\PseudoElement;
use PocketArc\Galley\Css\Stylesheet;

final class Markup
{
    private const array TEXT_ATTRIBUTES = ['lang', 'style'];

    private const array ATTRIBUTES = [
        'html' => self::TEXT_ATTRIBUTES,
        'head' => [],
        'title' => [],
        'style' => ['media', 'type'],
        'meta' => ['charset', 'name', 'content'],
        'link' => ['rel', 'href'],
        'body' => self::TEXT_ATTRIBUTES,
        'blockquote' => [...self::TEXT_ATTRIBUTES, 'cite'],
        'ol' => [...self::TEXT_ATTRIBUTES, 'start', 'reversed', 'type'],
        'ul' => [...self::TEXT_ATTRIBUTES, 'type'],
        'li' => [...self::TEXT_ATTRIBUTES, 'value', 'type'],
        'q' => [...self::TEXT_ATTRIBUTES, 'cite'],
        'time' => [...self::TEXT_ATTRIBUTES, 'datetime'],
        'data' => [...self::TEXT_ATTRIBUTES, 'value'],
        'ins' => [...self::TEXT_ATTRIBUTES, 'datetime', 'cite'],
        'del' => [...self::TEXT_ATTRIBUTES, 'datetime', 'cite'],
        'br' => ['style'],
        'wbr' => ['style'],
    ];

    private const string ATTRIBUTE = <<<'REGEX'
        ~[ \t\n\f\r]+ ([a-zA-Z][a-zA-Z0-9_.:-]*)
        (?: [ \t\n\f\r]* = [ \t\n\f\r]*
            (?| "([^"]*)" | '([^']*)' | ([^ \t\n\f\r"'`=<>]+) )
        )?~Ax
        REGEX;

    public static function nodes(HTMLDocument|Element|PseudoElement $parent, Stylesheet $styles): iterable
    {
        if ($parent instanceof PseudoElement) {
            return [$parent->text];
        }

        $sides = $parent instanceof Element ? $styles->pseudoElements($parent) : [];

        return $sides === [] ? $parent->childNodes : self::withGeneratedText($parent, $sides);
    }

    private static function withGeneratedText(Element $element, array $sides): Generator
    {
        if (isset($sides['before'])) {
            yield PseudoElement::expand($element, $sides['before'], $sides['before::marker'] ?? []);
        }
        yield from $element->childNodes;
        if (isset($sides['after'])) {
            yield PseudoElement::expand($element, $sides['after'], $sides['after::marker'] ?? []);
        }
    }

    public static function isContentBlock(string $tag): bool
    {
        return TextRole::tryFrom($tag) !== null || in_array($tag, [
            'div', 'main', 'article', 'section', 'aside', 'nav', 'header', 'footer', 'hgroup', 'search',
            'address', 'blockquote', 'figure', 'figcaption', 'dl', 'dt', 'dd', 'ol', 'ul', 'menu', 'li', 'pre', 'hr',
        ], true);
    }

    public static function isInlineText(string $tag): bool
    {
        return in_array($tag, [
            'span', 'strong', 'b', 'em', 'i', 'cite', 'dfn', 'var', 'code', 'kbd', 'samp', 'abbr', 'u', 's', 'ins', 'del',
            'small', 'sub', 'sup', 'mark', 'time', 'data', 'q',
        ], true);
    }

    public static function isMetadata(string $tag): bool
    {
        return in_array($tag, ['head', 'title', 'style', 'meta', 'link'], true);
    }

    public static function defaultDisplay(string $tag): ?string
    {
        return match (true) {
            $tag === 'html', $tag === 'body', self::isContentBlock($tag) => 'block',
            $tag === 'br', $tag === 'wbr', self::isInlineText($tag) => 'inline',
            self::isMetadata($tag) => 'none',
            default => null,
        };
    }

    public static function parse(string $html): HTMLDocument
    {
        // With an explicit UTF-8 override, PHP can parse a leading BOM as body text.
        if (str_starts_with($html, "\u{feff}")) {
            $html = substr($html, 3);
        }
        $html = self::validate($html);

        return HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
    }

    public static function validate(string $html): string
    {
        if (str_contains($html, "\0")) {
            throw new InvalidArgumentException('HTML must not contain null bytes.');
        }

        $offset = 0;
        $seen = [];
        $heading = null;
        $paragraphOpen = false;
        $normalized = '';
        $copied = 0;
        while (preg_match('~<[a-zA-Z!?/]~', $html, $start, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $start[0][1];
            if (preg_match('~<!--(?!-?>).*?(--!?>)~As', $html, $comment, 0, $offset) && $comment[1] === '-->') {
                $offset += strlen($comment[0]);
                continue;
            }
            if (preg_match('~<!doctype[ \t\n\f\r]+html[ \t\n\f\r]*>~Ai', $html, $doctype, 0, $offset)) {
                $offset += strlen($doctype[0]);
                continue;
            }
            if (!preg_match('~<(/?)([a-zA-Z][^ \t\n\f\r/>]*)~A', $html, $opening, 0, $offset)) {
                throw new InvalidArgumentException('Invalid HTML markup.');
            }

            $offset += strlen($opening[0]);
            $closing = $opening[1] === '/';
            $tag = strtolower($opening[2]);
            $block = self::isContentBlock($tag);
            $allowed = self::ATTRIBUTES[$tag] ?? ($block || self::isInlineText($tag) ? self::TEXT_ATTRIBUTES : null);
            if ($allowed === null) {
                throw new InvalidArgumentException("Unsupported HTML element: <{$tag}>.");
            }

            // The parser can close a hidden heading at a block element and expose the remaining text.
            if (!$closing && $block && $heading !== null) {
                throw new InvalidArgumentException('Use only text and inline elements inside a heading.');
            }
            $role = TextRole::tryFrom($tag);
            if ($role !== null && $role !== TextRole::P) {
                if ($closing && $heading !== $role) {
                    throw new InvalidArgumentException('Invalid HTML markup.');
                }
                $heading = $closing ? null : $role;
            }
            if ($block) {
                if ($closing && $tag === 'p' && !$paragraphOpen) {
                    throw new InvalidArgumentException('No paragraph is open at </p>. Starting a block element closes the current paragraph.');
                }
                // Some HTML parsers nest <search> inside the preceding paragraph.
                if (!$closing && $tag === 'search' && $paragraphOpen) {
                    $normalized .= substr($html, $copied, $start[0][1] - $copied).'</p>';
                    $copied = $start[0][1];
                }
                $paragraphOpen = !$closing && $tag === 'p';
            }

            if (!$closing) {
                if (in_array($tag, ['html', 'head', 'body'], true)) {
                    if (isset($seen[$tag])) {
                        throw new InvalidArgumentException('Invalid HTML markup.');
                    }
                    $seen[$tag] = true;
                }
                $offset = self::attributes($html, $offset, $tag, $allowed);
            }

            $void = in_array($tag, ['br', 'wbr', 'hr', 'link', 'meta'], true);
            if (!preg_match('~[ \t\n\f\r]*(/?)>~A', $html, $end, 0, $offset)
                || ($closing && $void) || (!$void && $end[1] === '/')) {
                throw new InvalidArgumentException('Invalid HTML markup.');
            }
            $offset += strlen($end[0]);

            if (!$closing && ($tag === 'title' || $tag === 'style')) {
                if (!preg_match("~</{$tag}(?=[ \t\n\f\r/>])~i", $html, $endTag, PREG_OFFSET_CAPTURE, $offset)) {
                    throw new InvalidArgumentException('Invalid HTML markup.');
                }
                $offset = $endTag[0][1];
            }
        }

        return $copied === 0 ? $html : $normalized.substr($html, $copied);
    }

    private static function attributes(string $html, int $offset, string $tag, array $allowed): int
    {
        $seen = [];
        while (preg_match(self::ATTRIBUTE, $html, $attribute, 0, $offset)) {
            $name = strtolower($attribute[1]);
            if (isset($seen[$name])) {
                throw new InvalidArgumentException("Duplicate HTML attribute: {$name}.");
            }
            if (!in_array($name, $allowed, true)
                && !in_array($name, ['id', 'class', 'title', 'hidden'], true) && !str_starts_with($name, 'data-')) {
                throw new InvalidArgumentException("Unsupported HTML attribute: {$name} on <{$tag}>.");
            }
            if ($name === 'hidden' && isset($attribute[2])) {
                self::validateHidden($attribute[2]);
            }
            $seen[$name] = true;
            $offset += strlen($attribute[0]);
        }

        return $offset;
    }

    private static function validateHidden(string $value): void
    {
        if (str_contains($value, '&')) {
            // The HTML parser accepts numeric character references without the semicolon required by html_entity_decode().
            $value = preg_replace('/&#(?:[0-9]++|x[0-9a-f]++)(?!;)/i', '$0;', $value)
                ?? throw new InvalidArgumentException('Invalid HTML markup.');
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (strcasecmp($value, 'until-found') === 0) {
            throw new InvalidArgumentException('Unsupported HTML attribute value: hidden="until-found".');
        }
    }
}
