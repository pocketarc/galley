<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use LogicException;

final readonly class Selector
{
    private function __construct(
        private string $tag,
        private string $qualifiers,
        private array $positions,
        public array $specificity,
    ) {}

    public static function parse(string $selector): self
    {
        if (strtolower($selector) === ':root') {
            return new self('', ':root', [], [0, 0, 1, 0]);
        }
        if ($selector === '') {
            throw new InvalidArgumentException("Unsupported CSS selector: {$selector}.");
        }

        $tag = preg_match('/\A(?:html|body|p|div|span|br)/i', $selector, $type) ? strtolower($type[0]) : '';
        $offset = strlen($tag);
        $qualifiers = '';
        $positions = [];
        while ($offset < strlen($selector)) {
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
                    ?? throw new InvalidArgumentException("Unsupported CSS selector: {$selector}.");
            } else {
                throw new InvalidArgumentException("Unsupported CSS selector: {$selector}.");
            }
            $offset += strlen($token[0]);
        }
        $classes = substr_count($selector, '.') + substr_count($selector, ':');
        $specificity = [0, substr_count($selector, '#'), $classes, $tag === '' ? 0 : 1];

        return new self($tag, $qualifiers, $positions, $specificity);
    }

    public function elements(HTMLDocument $document): iterable
    {
        if ($this->positions === []) {
            return $document->querySelectorAll($this->tag.$this->qualifiers);
        }

        return $this->descendants($document);
    }

    private function descendants(HTMLDocument|Element $parent): iterable
    {
        $total = 0;
        $totals = [];
        if (isset($this->positions['last-child']) || isset($this->positions['last-of-type'])) {
            for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
                ++$total;
                $tag = $child->localName;
                $totals[$tag] = ($totals[$tag] ?? 0) + 1;
            }
        }

        $index = 0;
        $indices = [];
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            ++$index;
            $tag = $child->localName;
            $indices[$tag] = ($indices[$tag] ?? 0) + 1;
            if (($this->tag === '' || $this->tag === $tag)
                && $this->matchesPosition($index, $indices[$tag], $total, $totals[$tag] ?? 0)
                && ($this->qualifiers === '' || $child->matches($this->qualifiers))) {
                yield $child;
            }
            if ($child->firstElementChild !== null) {
                yield from $this->descendants($child);
            }
        }
    }

    private function matchesPosition(int $index, int $typeIndex, int $total, int $typeTotal): bool
    {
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

        return true;
    }
}
