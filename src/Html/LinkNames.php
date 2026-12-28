<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use PocketArc\Galley\Css\Stylesheet;
use SplObjectStorage;

final class LinkNames
{
    private array $labels = [];

    public function __construct(private readonly HTMLDocument $document, private readonly Stylesheet $styles)
    {
    }

    public function forAnchor(Element $anchor): string
    {
        $ids = self::normalize($anchor->getAttribute('aria-labelledby') ?? '');
        if ($ids !== '') {
            $label = $this->labels[$ids] ??= $this->referencedText($ids);
            if ($label !== '') {
                return $label;
            }
        }

        return self::normalize($anchor->getAttribute('aria-label') ?? '');
    }

    private static function normalize(string $value): string
    {
        return trim(preg_replace('/[ \t\r\n\f]+/', ' ', $value), ' ');
    }

    private function referencedText(string $ids): string
    {
        $text = '';
        $seen = new SplObjectStorage();
        foreach (explode(' ', $ids) as $id) {
            $element = $this->document->getElementById($id);
            if ($element === null || $element->id !== $id || Markup::isMetadata($element->localName)) {
                continue;
            }
            // Direct references to hidden labels include text from hidden descendants. Visible labels exclude that text.
            $this->append($element, $text, $seen, !$this->styles->visibleTarget($element));
            $text .= ' ';
        }

        return self::normalize($text);
    }

    private function append(Element $element, string &$text, SplObjectStorage $seen, bool $includeHidden): void
    {
        if (isset($seen[$element])) {
            return;
        }
        $seen[$element] = true;
        $label = self::normalize($element->getAttribute('aria-label') ?? '');
        if ($label !== '') {
            $text .= $label;
            return;
        }
        $start = strlen($text);
        $text .= $this->styles->markerLabel($element);
        foreach ($this->styles->childNodes($element) as $child) {
            if ($child instanceof Text) {
                $text .= str_replace(["\u{00ad}", "\u{200b}"], '', $child->data);
            } elseif ($child instanceof Element && !Markup::isMetadata($child->localName)
                && ($includeHidden || !$this->styles->hidesSubtree($child))) {
                if ($child->localName === 'br') {
                    $text .= ' ';
                    continue;
                }
                $block = $this->styles->isBlock($child);
                if ($block) {
                    $text .= ' ';
                }
                $this->append($child, $text, $seen, $includeHidden);
                if ($block) {
                    $text .= ' ';
                }
            }
        }
        if (strlen($text) === $start) {
            $text .= $element->getAttribute('title') ?? '';
        }
    }
}
