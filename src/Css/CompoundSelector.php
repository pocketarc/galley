<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use LogicException;
use PocketArc\Galley\Html\Markup;

final readonly class CompoundSelector
{
    private function __construct(
        public string $tag,
        private string $qualifiers,
        private array $positions,
        private array $attributes = [],
    ) {}

    public static function read(string $selector, int &$offset, array $strings): self
    {
        if (preg_match('/:root/Ai', $selector, $token, 0, $offset)) {
            $offset += strlen($token[0]);

            return new self('', ':root', []);
        }

        $start = $offset;
        $tag = '';
        if (preg_match('/[a-z][a-z0-9_-]*|\*/Ai', $selector, $type, 0, $offset)) {
            $tag = $type[0] === '*' ? '' : strtolower($type[0]);
            if ($tag !== '' && Markup::defaultDisplay($tag) === null) {
                throw Selector::unsupported($selector, $strings);
            }
            $offset += strlen($type[0]);
        }
        $qualifiers = '';
        $positions = [];
        $attributes = [];
        while ($offset < strlen($selector)) {
            if ($selector[$offset] === '[') {
                $attributes[] = AttributeSelector::read($selector, $offset, $strings);
                continue;
            }
            if (preg_match('/[.#][a-z_][a-z0-9_-]*/Ai', $selector, $token, 0, $offset)) {
                $qualifiers .= $token[0];
            } elseif (preg_match('/:(first|last|only)-(child|of-type)/Ai', $selector, $token, 0, $offset)) {
                $which = strtolower($token[1]);
                $axis = strtolower($token[2]);
                if ($which !== 'last') {
                    $positions[$axis][] = AnPlusB::first();
                }
                if ($which !== 'first') {
                    $positions['last-'.$axis][] = AnPlusB::first();
                }
            } elseif (preg_match('/:nth-((?:last-)?(?:child|of-type))\(([^()]*)\)/Ai', $selector, $token, 0, $offset)) {
                $positions[strtolower($token[1])][] = AnPlusB::parse($token[2])
                    ?? throw Selector::unsupported($selector, $strings);
            } else {
                break;
            }
            $offset += strlen($token[0]);
        }
        if ($offset === $start) {
            throw Selector::unsupported($selector, $strings);
        }

        return new self($tag, $qualifiers, $positions, $attributes);
    }

    public function query(): ?string
    {
        if ($this->positions !== [] || $this->attributes !== []) {
            return null;
        }

        return $this->tag.$this->qualifiers ?: '*';
    }

    public function needsTotals(): bool
    {
        return isset($this->positions['last-child']) || isset($this->positions['last-of-type']);
    }

    public function matches(Element $element, int $index, int $typeIndex, int $total, int $typeTotal): bool
    {
        if ($this->tag !== '' && $this->tag !== $element->localName) {
            return false;
        }
        foreach ($this->attributes as $attribute) {
            if (!$attribute->matches($element)) {
                return false;
            }
        }
        foreach ($this->positions as $axis => $formulas) {
            $position = match ($axis) {
                'child' => $index,
                'of-type' => $typeIndex,
                'last-child' => $total - $index + 1,
                'last-of-type' => $typeTotal - $typeIndex + 1,
                default => throw new LogicException("Unknown sibling position: {$axis}."),
            };
            foreach ($formulas as $formula) {
                if (!$formula->matches($position)) {
                    return false;
                }
            }
        }

        return $this->qualifiers === '' || $element->matches($this->qualifiers);
    }
}
