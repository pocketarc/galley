<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\Text;

final readonly class CompoundSelector
{
    private const string HTML = 'http://www.w3.org/1999/xhtml';

    public function __construct(
        private array $requiredPrefixes,
        private string $tag,
        private string $qualifiers,
        private array $positions = [],
        private array $attributes = [],
        private array $conditions = [],
        private ?array $allowedTags = null,
        private bool $empty = false,
        private bool $withoutNamespace = false,
    ) {}

    public function query(): ?string
    {
        if ($this->requiredPrefixes !== [0] || $this->positions !== [] || $this->attributes !== [] || $this->conditions !== []
            || $this->allowedTags !== null || $this->empty || $this->withoutNamespace
            || ($this->tag !== '' && !preg_match('/\A[a-z][a-z0-9_-]*+\z/i', $this->tag))) {
            return null;
        }

        return $this->tag.$this->qualifiers ?: '*';
    }

    public function matches(Element $element, array $positions, array $prefixes): bool
    {
        foreach ($this->requiredPrefixes as $prefix) {
            if (!isset($prefixes[$prefix])) {
                return false;
            }
        }
        if ($this->withoutNamespace && $element->namespaceURI !== null) {
            return false;
        }
        if ($this->tag !== '') {
            $tag = $element->namespaceURI === self::HTML ? strtolower($this->tag) : $this->tag;
            if ($tag !== $element->localName) {
                return false;
            }
        }
        if ($this->allowedTags !== null
            && ($element->namespaceURI !== self::HTML || !isset($this->allowedTags[$element->localName]))) {
            return false;
        }
        if ($this->empty && !self::isEmpty($element)) {
            return false;
        }
        foreach ($this->attributes as $attribute) {
            if (!$attribute->matches($element)) {
                return false;
            }
        }
        foreach ($this->positions as $axis => $formulas) {
            // The formula n accepts zero, so zero can't stand for a missing position.
            if (!isset($positions[$axis])) {
                return false;
            }
            foreach ($formulas as $formula) {
                if (!$formula->matches($positions[$axis])) {
                    return false;
                }
            }
        }
        if ($this->qualifiers !== '' && !$element->matches($this->qualifiers)) {
            return false;
        }
        foreach ($this->conditions as [$negated, $options]) {
            $matched = array_any($options, static fn (self $option) => $option->matches($element, $positions, $prefixes));
            if ($matched === $negated) {
                return false;
            }
        }

        return true;
    }

    private static function isEmpty(Element $element): bool
    {
        // Under Selectors Level 4, :empty ignores document white space.
        // In an HTML DOM, that means only spaces, tabs and line feeds.
        foreach ($element->childNodes as $child) {
            if ($child instanceof Element || ($child instanceof Text && trim($child->data, " \t\n") !== '')) {
                return false;
            }
        }

        return true;
    }
}
