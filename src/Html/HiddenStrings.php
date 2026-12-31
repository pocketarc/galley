<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\Text;
use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\GeneratedText;
use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Css\TextSource;

final readonly class HiddenStrings
{
    public function __construct(
        private Element $element,
        private Stylesheet $styles,
        private string $collapse = 'collapse',
        public int $order = 0,
    ) {}

    public function at(int $order): self
    {
        return new self($this->element, $this->styles, $this->collapse, $order);
    }

    public function resolve(): ?array
    {
        $assignments = GeneratedText::resolveAssignments($this->styles->stringSet($this->element),
            $this->element, $this->styles->stringNames);
        if ($assignments === null) {
            return null;
        }
        $needsText = $needsInitial = false;
        foreach ($assignments as [, $parts]) {
            $needsText = $needsText || in_array(TextSource::Text, $parts, true);
            $needsInitial = $needsInitial || in_array(TextSource::FirstLetter, $parts, true);
        }
        $text = '';
        $languages = [];
        if ($needsText || $needsInitial) {
            $this->append($this->element, $text, $languages, null, $needsInitial, $needsText, $this->collapse);
        }

        $initial = null;
        if ($needsInitial) {
            $base = null;
            for ($parent = $this->element; $parent !== null; $parent = $parent->parentElement) {
                if ($parent->hasAttribute('lang')) {
                    $base = $parent->getAttribute('lang');
                    break;
                }
            }
            // A hidden block boundary separates words but cannot start the first line on its own.
            $leading = strspn($text, " \r");
            $line = $leading === 0 ? $text : str_repeat(' ', $leading).substr($text, $leading);
            [$start, $length] = FirstLetter::range($line, $base, $languages);
            $initial = MarginContent::collapseWhitespace(substr($text, $start, $length));
        }

        return [$assignments, $needsText ? trim(MarginContent::collapseWhitespace($text), ' ') : '', $initial];
    }

    private function append(
        Element $parent,
        string &$text,
        array &$languages,
        ?Language $language,
        bool $needsInitial,
        bool $needsText,
        string $collapse,
    ): bool {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                if ($needsInitial) {
                    $languages[strlen($text)] = $language;
                }
                $value = $node->data;
                $break = $needsInitial && $collapse !== 'collapse' ? strpos($value, "\n") : false;
                if ($break !== false) {
                    $text .= GeneratedText::normalize(substr($value, 0, $break), named: true);
                    if (!$needsText) {
                        return false;
                    }
                    $text .= "\n";
                    $value = substr($value, $break + 1);
                }
                $text .= GeneratedText::normalize($value, named: true);
            } elseif ($node instanceof Element && !$this->styles->hidesSubtree($node)) {
                if ($node->localName === 'br') {
                    if (!$needsText) {
                        return false;
                    }
                    $text .= "\n";
                } elseif (Markup::isInlineText($node->localName) || Markup::isContentBlock($node->localName)) {
                    $block = Markup::isContentBlock($node->localName);
                    if ($block) {
                        $text .= "\r";
                    }
                    $lang = $needsInitial ? $node->getAttribute('lang') : null;
                    if (!$this->append($node, $text, $languages, $lang === null ? $language : new Language($lang),
                        $needsInitial, $needsText, $this->styles->whiteSpaceCollapse($node, $collapse))) {
                        return false;
                    }
                    if ($block) {
                        $text .= "\r";
                    }
                }
            }
        }

        return true;
    }
}
