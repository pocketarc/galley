<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use PocketArc\Galley\Layout\StructureGroup;

final class DescriptionList
{
    private ?StructureGroup $list = null;
    private ?StructureGroup $item = null;
    private bool $seenDescription = false;

    public function __construct(private readonly ?StructureGroup $parent) {}

    public function interrupt(): void
    {
        $this->list = $this->item = null;
    }

    public function entry(Element $entry, int &$nextGroup): StructureGroup
    {
        $this->list ??= new StructureGroup(++$nextGroup, 'L', $this->parent);
        if ($this->item === null || ($entry->localName === 'dt' && $this->seenDescription)) {
            $this->item = new StructureGroup(++$nextGroup, 'LI', $this->list);
        }
        $this->seenDescription = $entry->localName === 'dd';
        if ($this->seenDescription) {
            return new StructureGroup(++$nextGroup, 'LBody', $this->item);
        }
        // Lbl must wrap any blocks in the term.
        for ($child = $entry->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            if (Markup::isContentBlock($child->localName)) {
                return new StructureGroup(++$nextGroup, 'Lbl', $this->item);
            }
        }

        return $this->item;
    }
}
