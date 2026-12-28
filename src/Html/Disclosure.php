<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\HTMLDocument;

final readonly class Disclosure
{
    public Element $summary;
    public Element $content;

    public function __construct(HTMLDocument $document, public Element $details)
    {
        $summary = $details->firstElementChild;
        while ($summary !== null && $summary->localName !== 'summary') {
            $summary = $summary->nextElementSibling;
        }
        if ($summary === null) {
            // Author selectors do not match the default summary in the browser's shadow tree.
            $summary = $document->createElement('summary');
            $summary->textContent = 'Details';
        }
        $this->summary = $summary;
        // Keep the content box out of the source tree so selector matching and duplicate ID resolution follow source order.
        $this->content = $document->createElement('div');
    }

    public function contents(): iterable
    {
        foreach ($this->details->childNodes as $child) {
            if ($child !== $this->summary) {
                yield $child;
            }
        }
    }
}
