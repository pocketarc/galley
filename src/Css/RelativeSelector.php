<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\HTMLDocument;
use SplObjectStorage;

final readonly class RelativeSelector
{
    public function __construct(private array $steps) {}

    public function anchors(HTMLDocument $document): SplObjectStorage
    {
        $targets = null;
        foreach (array_reverse($this->steps) as [$combinator, $selector]) {
            $anchors = new SplObjectStorage();
            $sibling = $combinator === '+' || $combinator === '~';
            $direct = $combinator === '>' || $combinator === '+';
            foreach ($selector->elements($document) as $element) {
                if ($targets !== null && !isset($targets[$element])) {
                    continue;
                }
                $node = $sibling ? $element->previousElementSibling : $element->parentElement;
                // If an ancestor or sibling is already marked, so is the rest of that path.
                while ($node !== null && !isset($anchors[$node])) {
                    $anchors[$node] = true;
                    if ($direct) {
                        break;
                    }
                    $node = $sibling ? $node->previousElementSibling : $node->parentElement;
                }
            }
            if (count($anchors) === 0) {
                return $anchors;
            }
            $targets = $anchors;
        }

        return $targets ?? new SplObjectStorage();
    }
}
