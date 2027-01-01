<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\MarginContent;

final class InlineContent
{
    private string $buffer = '';
    private string $initials = '';
    private array $languages = [];
    private int $textDepth = 0;
    private int $initialDepth = 0;
    private int $line = 0;

    public function open(ElementStrings $source): array
    {
        if ($source->needsText) {
            ++$this->textDepth;
        }
        if ($source->needsInitial) {
            ++$this->initialDepth;
        }

        $start = strlen($this->buffer);
        $initial = strlen($this->initials);
        $firstRun = count($this->languages);
        if (!$source->isComplete()) {
            $source->bind($this, $start, $initial, $firstRun);
        }

        return [$source, $start, $initial, $firstRun, $this->line];
    }

    public function close(array $range): void
    {
        [$source, $start, $initial, $firstRun, $line] = $range;
        if ($source->needsText) {
            --$this->textDepth;
        }
        if ($source->needsInitial && $line === $this->line) {
            --$this->initialDepth;
        }
        $source->bind($this, $start, $initial, $firstRun, strlen($this->buffer), strlen($this->initials));
    }

    public function append(string $text, ?Language $language, bool $generated): void
    {
        if ($this->initialDepth === 0 && ($this->textDepth === 0 || $generated)) {
            return;
        }
        $text = MarginContent::collapseWhitespace($text);
        if ($this->initialDepth > 0) {
            $this->languages[] = [strlen($this->initials), $language];
            $this->initials .= $text;
        }
        if (!$generated && $this->textDepth > 0) {
            $this->buffer .= $text;
        }
    }

    public function blockBoundary(): void
    {
        if ($this->initialDepth > 0) {
            $this->initials .= "\r";
        }
        if ($this->textDepth > 0) {
            $this->buffer .= "\r";
        }
    }

    public function lineBreak(bool $generated): void
    {
        if ($this->initialDepth > 0) {
            $this->initials .= "\n";
            $this->initialDepth = 0;
        }
        if (!$generated && $this->textDepth > 0) {
            $this->buffer .= "\n";
        }
        ++$this->line;
    }

    public function text(int $start, ?int $end): string
    {
        $end ??= strlen($this->buffer);
        return trim(MarginContent::collapseWhitespace(substr($this->buffer, $start, $end - $start)), ' ');
    }

    public function initial(int $start, ?int $end, int $firstRun, ?string $language): string
    {
        $end ??= strlen($this->initials);
        $leading = strspn($this->initials, " \r", $start, $end - $start);
        $length = $leading + strcspn($this->initials, "\n\r", $start + $leading, $end - $start - $leading);
        $line = str_repeat(' ', $leading).substr($this->initials, $start + $leading, $length - $leading);
        $languages = [];
        for ($i = $firstRun; isset($this->languages[$i]) && $this->languages[$i][0] < $start + $length; ++$i) {
            [$offset, $change] = $this->languages[$i];
            $languages[$offset - $start] = $change;
        }
        [$offset, $size] = FirstLetter::range($line, $language, $languages);

        return MarginContent::collapseWhitespace(substr($line, $offset, $size));
    }
}
