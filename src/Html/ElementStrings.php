<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;
use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextSource;
use PocketArc\Galley\Layout\LayoutTarget;

final readonly class ElementStrings
{
    public string $text;
    public ?string $initial;

    public function __construct(
        public array $assignments,
        Element $element,
        Stylesheet $styles,
        public bool $inline = false,
        string $collapse = 'collapse',
        public ?LayoutTarget $target = null,
    ) {
        $needsText = false;
        $needsInitial = $target->initial ?? false;
        foreach ($assignments as [, $parts]) {
            $needsText = $needsText || in_array(TextSource::Text, $parts, true);
            $needsInitial = $needsInitial || in_array(TextSource::FirstLetter, $parts, true);
        }
        if (!$needsInitial) {
            $this->text = $needsText ? self::plainText($element, $styles) : '';
            $this->initial = null;

            return;
        }

        $text = '';
        $languages = [];
        $base = '';
        for ($parent = $element; $parent !== null; $parent = $parent->parentElement) {
            if ($parent->hasAttribute('lang')) {
                $base = $parent->getAttribute('lang') ?? '';
                break;
            }
        }
        self::append($element, $styles, $text, $languages, null, true, $collapse);
        $this->text = $needsText ? trim(preg_replace('/[ \r\n]+/', ' ', $text)) : '';
        $start = strspn($text, " \r");
        $end = $start + strcspn($text, "\r\n", $start);
        $this->initial = FirstLetter::from(str_replace("\r", ' ', substr($text, 0, $end)), $base, $languages);
    }

    public static function plainText(Element $element, Stylesheet $styles): string
    {
        $text = '';
        $languages = [];
        self::append($element, $styles, $text, $languages, null, false, 'collapse');

        return trim(preg_replace('/[ \r\n]+/', ' ', $text));
    }

    public static function originalText(Element $element, Stylesheet $styles, string $collapse): string
    {
        $text = '';
        $languages = [];
        self::append($element, $styles, $text, $languages, null, false, $collapse, original: true);
        $text = trim(preg_replace('/[ \r\n]+/', ' ', $text), ' ');

        return str_replace(["\t", "\u{00a0}"], ' ', $text);
    }

    private static function append(
        Element $parent,
        Stylesheet $styles,
        string &$text,
        array &$languages,
        ?Language $language,
        bool $needsInitial,
        string $collapse,
        bool $original = false,
    ): void {
        $children = $needsInitial ? $styles->childNodes($parent) : $parent->childNodes;
        foreach ($children as $node) {
            if ($node instanceof Text) {
                $data = SpaceMode::convert($node->data, $collapse);
                if ($original) {
                    $value = str_replace(["\u{00ad}", "\u{200b}"], '', $data);
                    $text .= match ($collapse) {
                        'collapse' => strtr($value, "\t\r\n\f", '    '),
                        'preserve-breaks' => strtr($value, "\t\r\f", '   '),
                        default => strtr($value, " \r\f", "\t\t\t"),
                    };
                    continue;
                }
                if ($needsInitial) {
                    $languages[strlen($text)] = $language;
                }
                if ($needsInitial && $collapse !== 'collapse' && str_contains($data, "\n")) {
                    $lines = explode("\n", $data);
                    $text .= implode("\n", array_map(static fn (string $line) => GeneratedText::normalize($line, true), $lines));
                } else {
                    $text .= GeneratedText::normalize($data, true);
                }
            } elseif ($node instanceof Element && !$styles->hidesSubtree($node)) {
                if ($node->localName === 'br') {
                    $text .= "\n";
                } elseif ($node->localName === 'body' || Markup::isInlineText($node->localName) || Markup::isContentBlock($node->localName)) {
                    $block = $styles->isBlock($node);
                    if ($block) {
                        $text .= "\r";
                    }
                    $lang = $needsInitial ? $node->getAttribute('lang') : null;
                    self::append($node, $styles, $text, $languages,
                        $lang === null ? $language : new Language($lang), $needsInitial,
                        $styles->whiteSpaceCollapse($node, $collapse), $original);
                    if ($block) {
                        $text .= "\r";
                    }
                }
            }
        }
    }
}
