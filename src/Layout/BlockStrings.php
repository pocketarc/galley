<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use PocketArc\Galley\Css\MarginContent;
use PocketArc\Galley\Css\TextSource;

final class BlockStrings
{
    public readonly bool $needsText;
    public readonly bool $needsInitial;
    public private(set) string $text = '';
    public private(set) string $initial = '';
    private ?int $paragraph = null;
    private bool $space = false;

    public function __construct(
        public readonly int $id,
        public readonly array $assignments,
        public readonly ?LayoutTarget $target = null,
    ) {
        $this->needsText = array_any($assignments, static fn (array $set) => in_array(TextSource::Text, $set[1], true));
        $this->needsInitial = $target?->initial || array_any($assignments, static fn (array $set) => in_array(TextSource::FirstLetter, $set[1], true));
    }

    public function append(TextLine $line, string $language): void
    {
        if ($this->paragraph === null && $this->needsInitial) {
            $this->initial = MarginContent::collapse($line->firstLetter($language));
        }
        if ($this->needsText) {
            // A paragraph break separates words even if the previous line has no trailing space.
            if ($this->space || ($this->paragraph !== null && $this->paragraph !== $line->paragraph)) {
                $this->text .= ' ';
            }
            $this->text .= $line->sourceText();
            $this->space = $line->spaceAfter;
        }
        $this->paragraph = $line->paragraph;
    }
}
