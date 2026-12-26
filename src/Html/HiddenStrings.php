<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;
use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextSource;

final readonly class HiddenStrings
{
    public string $text;
    public ?string $initial;

    public function __construct(public array $assignments, Element $element, Stylesheet $styles)
    {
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
            self::append($element, $styles, $text, $languages, null, $needsInitial);
        }
        $this->text = $needsText ? trim(preg_replace('/[ \n]+/', ' ', $text)) : '';
        $this->initial = $needsInitial
            ? FirstLetter::from(explode("\n", $text, 2)[0], $base, $languages) : null;
    }

    private static function append(
        Element $parent,
        Stylesheet $styles,
        string &$text,
        array &$languages,
        ?Language $language,
        bool $needsInitial,
    ): void {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                if ($needsInitial) {
                    $languages[strlen($text)] = $language;
                }
                $text .= GeneratedText::normalize($node->data, true);
            } elseif ($node instanceof Element && !$styles->hidesSubtree($node)) {
                if ($node->localName === 'br') {
                    $text .= "\n";
                } elseif (Markup::isInlineText($node->localName)) {
                    $lang = $needsInitial ? $node->getAttribute('lang') : null;
                    self::append($node, $styles, $text, $languages,
                        $lang === null ? $language : new Language($lang), $needsInitial);
                }
            }
        }
    }
}
