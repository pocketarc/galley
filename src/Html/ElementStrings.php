<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;
use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextSource;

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
    ) {
        $needsText = $needsInitial = false;
        foreach ($assignments as [, $parts]) {
            $needsText = $needsText || in_array(TextSource::Text, $parts, true);
            $needsInitial = $needsInitial || in_array(TextSource::FirstLetter, $parts, true);
        }
        $text = '';
        $languages = [];
        $base = '';
        if ($needsInitial) {
            for ($parent = $element; $parent !== null; $parent = $parent->parentElement) {
                if ($parent->hasAttribute('lang')) {
                    $base = $parent->getAttribute('lang') ?? '';
                    break;
                }
            }
        }
        if ($needsText || $needsInitial) {
            self::append($element, $styles, $text, $languages, null, $needsInitial, $collapse);
        }
        $this->text = $needsText ? trim(preg_replace('/[ \r\n]+/', ' ', $text)) : '';
        if ($needsInitial) {
            $start = strspn($text, " \r");
            $end = $start + strcspn($text, "\r\n", $start);
            $this->initial = FirstLetter::from(str_replace("\r", ' ', substr($text, 0, $end)), $base, $languages);
        } else {
            $this->initial = null;
        }
    }

    private static function append(
        Element $parent,
        Stylesheet $styles,
        string &$text,
        array &$languages,
        ?Language $language,
        bool $needsInitial,
        string $collapse,
    ): void {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                if ($needsInitial) {
                    $languages[strlen($text)] = $language;
                }
                if ($needsInitial && $collapse !== 'collapse' && str_contains($node->data, "\n")) {
                    $lines = explode("\n", $node->data);
                    $text .= implode("\n", array_map(static fn (string $line) => GeneratedText::normalize($line, true), $lines));
                } else {
                    $text .= GeneratedText::normalize($node->data, true);
                }
            } elseif ($node instanceof Element && !$styles->hidesSubtree($node)) {
                if ($node->localName === 'br') {
                    $text .= "\n";
                } elseif (Markup::isInlineText($node->localName) || Markup::isContentBlock($node->localName)) {
                    $block = Markup::isContentBlock($node->localName);
                    if ($block) {
                        $text .= "\r";
                    }
                    $lang = $needsInitial ? $node->getAttribute('lang') : null;
                    self::append($node, $styles, $text, $languages,
                        $lang === null ? $language : new Language($lang), $needsInitial,
                        $styles->whiteSpaceCollapse($node, $collapse));
                    if ($block) {
                        $text .= "\r";
                    }
                }
            }
        }
    }
}
