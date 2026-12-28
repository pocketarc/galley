<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\HTMLDocument;
use InvalidArgumentException;

final class Markup
{
    private const string DIRECTION_ERROR = 'Galley supports only left-to-right text. Use dir="ltr" or dir="auto" with left-to-right text.';
    private const array TEXT_ATTRIBUTES = ['lang', 'style'];

    private const array ATTRIBUTES = [
        'html' => self::TEXT_ATTRIBUTES,
        'head' => [],
        'title' => [],
        'style' => ['media', 'type'],
        'meta' => ['charset', 'name', 'content'],
        'link' => ['rel', 'href'],
        'body' => self::TEXT_ATTRIBUTES,
        'details' => [...self::TEXT_ATTRIBUTES, 'open', 'name'],
        'blockquote' => [...self::TEXT_ATTRIBUTES, 'cite'],
        'ol' => [...self::TEXT_ATTRIBUTES, 'start', 'reversed', 'type'],
        'ul' => [...self::TEXT_ATTRIBUTES, 'type'],
        'li' => [...self::TEXT_ATTRIBUTES, 'value', 'type'],
        'a' => [...self::TEXT_ATTRIBUTES, 'name', 'href', 'aria-label', 'aria-labelledby', 'target', 'download', 'ping',
            'rel', 'hreflang', 'type', 'referrerpolicy'],
        'q' => [...self::TEXT_ATTRIBUTES, 'cite'],
        'time' => [...self::TEXT_ATTRIBUTES, 'datetime'],
        'data' => [...self::TEXT_ATTRIBUTES, 'value'],
        'ins' => [...self::TEXT_ATTRIBUTES, 'datetime', 'cite'],
        'del' => [...self::TEXT_ATTRIBUTES, 'datetime', 'cite'],
        'br' => ['style'],
        'wbr' => ['style'],
    ];

    private const string ATTRIBUTE = <<<'REGEX'
        ~[ \t\n\f\r]+ ((?i:data-)[^\x00-\x20\x7f"'<>/=]++ | [a-zA-Z][a-zA-Z0-9_.:-]*)
        (?: [ \t\n\f\r]* = [ \t\n\f\r]*
            (?| "([^"]*)" | '([^']*)' | ([^ \t\n\f\r"'`=<>]+) )
        )?~Ax
        REGEX;

    public static function isContentBlock(string $tag): bool
    {
        return TextRole::tryFrom($tag) !== null || in_array($tag, [
            'div', 'main', 'article', 'section', 'aside', 'nav', 'header', 'footer', 'hgroup', 'search', 'details', 'summary',
            'address', 'blockquote', 'figure', 'figcaption', 'dl', 'dt', 'dd', 'ol', 'ul', 'menu', 'li', 'pre', 'hr',
        ], true);
    }

    public static function isInlineText(string $tag): bool
    {
        return in_array($tag, [
            'span', 'strong', 'b', 'em', 'i', 'cite', 'dfn', 'var', 'code', 'kbd', 'samp', 'abbr', 'u', 's', 'ins', 'del',
            'small', 'sub', 'sup', 'mark', 'time', 'data', 'q', 'a', 'bdi', 'bdo', 'noscript',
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
        // PHP parses the byte order mark as document text when we specify UTF-8 explicitly.
        if (str_starts_with($html, "\u{feff}")) {
            $html = substr($html, 3);
        }
        self::validate($html);

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        // Only the first open disclosure in each nonempty name group remains open.
        $groups = [];
        foreach ($document->querySelectorAll('details[open][name]') as $details) {
            $name = $details->getAttribute('name') ?? '';
            if ($name === '') {
                continue;
            }
            if (isset($groups[$name])) {
                $details->removeAttribute('open');
            }
            $groups[$name] = true;
        }
        foreach ($document->querySelectorAll('bdi, [dir=auto i]') as $element) {
            if (Direction::of($element, 'ltr') !== 'ltr') {
                throw new InvalidArgumentException(self::DIRECTION_ERROR);
            }
        }

        return $document;
    }

    public static function validate(string $html): void
    {
        if (str_contains($html, "\0")) {
            throw new InvalidArgumentException('HTML must not contain null bytes.');
        }

        $offset = 0;
        $seen = [];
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
            $allowed = self::ATTRIBUTES[$tag]
                ?? (self::isContentBlock($tag) || self::isInlineText($tag) ? self::TEXT_ATTRIBUTES : null);
            if ($allowed === null) {
                throw new InvalidArgumentException("Unsupported HTML element: <{$tag}>.");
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
    }

    private static function attributes(string $html, int $offset, string $tag, array $allowed): int
    {
        $seen = [];
        $direction = null;
        while (preg_match(self::ATTRIBUTE, $html, $attribute, 0, $offset)) {
            $name = strtolower($attribute[1]);
            // Validate each attribute name without rescanning the document for UTF-8.
            if (preg_match('/[\p{Cc}\p{Noncharacter_Code_Point}]/u', $name) !== 0) {
                throw new InvalidArgumentException('Invalid HTML markup.');
            }
            if (isset($seen[$name])) {
                throw new InvalidArgumentException("Duplicate HTML attribute: {$name}.");
            }
            if (!in_array($name, $allowed, true)
                && !in_array($name, ['id', 'class', 'title', 'dir', 'hidden'], true) && !str_starts_with($name, 'data-')) {
                throw new InvalidArgumentException("Unsupported HTML attribute: {$name} on <{$tag}>.");
            }
            if ($name === 'dir') {
                $direction = strtolower(self::attributeValue($attribute[2] ?? ''));
            }
            if ($name === 'hidden' && !self::isContentBlock($tag)
                && strtolower(self::attributeValue($attribute[2] ?? '')) === 'until-found') {
                throw new InvalidArgumentException('Unsupported HTML attribute value: hidden="until-found".');
            }
            $seen[$name] = true;
            $offset += strlen($attribute[0]);
        }

        if ($tag === 'bdo' && $direction !== 'ltr') {
            throw new InvalidArgumentException('<bdo> must have dir="ltr" in Galley.');
        }
        if ($direction !== null && !in_array($direction, ['ltr', 'auto'], true)) {
            throw new InvalidArgumentException(self::DIRECTION_ERROR);
        }

        return $offset;
    }

    private static function attributeValue(string $value): string
    {
        if (str_contains($value, '&')) {
            // The HTML parser accepts numeric character references without the semicolon required by html_entity_decode().
            $value = preg_replace('/&#(?:[0-9]++|x[0-9a-f]++)(?!;)/i', '$0;', $value)
                ?? throw new InvalidArgumentException('Invalid HTML markup.');
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $value;
    }
}
