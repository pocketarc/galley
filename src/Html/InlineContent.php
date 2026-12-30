<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use PocketArc\Galley\Css\FirstLetter;
use PocketArc\Galley\Css\MarginContent;

final class InlineContent
{
    private array $ranges = [];
    private string $buffer = '';
    private array $languages = [];
    private int $textDepth = 0;
    private int $initialDepth = 0;
    private int $line = 0;

    public function open(ElementStrings $source): void
    {
        if ($source->needsText) {
            ++$this->textDepth;
        }
        if ($source->needsInitial) {
            ++$this->initialDepth;
        }

        $this->ranges[] = [$source, strlen($this->buffer), count($this->languages), $this->line];
    }

    public function close(): bool
    {
        [$source, $start, $firstRun, $line] = array_pop($this->ranges);
        if ($source->needsText) {
            --$this->textDepth;
        }
        if ($source->needsInitial && $line === $this->line) {
            --$this->initialDepth;
        }
        $source->finish($this, $start, strlen($this->buffer), $firstRun);

        return $this->ranges === [];
    }

    public function append(string $text, ?Language $language): void
    {
        if ($this->initialDepth > 0) {
            $this->languages[] = [strlen($this->buffer), $language];
        } elseif ($this->textDepth === 0) {
            return;
        }
        $this->buffer .= MarginContent::collapseWhitespace($text);
    }

    public function blockBoundary(): void
    {
        if ($this->textDepth > 0 || $this->initialDepth > 0) {
            $this->buffer .= "\r";
        }
    }

    public function lineBreak(): void
    {
        if ($this->textDepth > 0 || $this->initialDepth > 0) {
            $this->buffer .= "\n";
        }
        $this->initialDepth = 0;
        ++$this->line;
    }

    public function text(int $start, int $end): string
    {
        return trim(MarginContent::collapseWhitespace(substr($this->buffer, $start, $end - $start)), ' ');
    }

    public function initial(int $start, int $end, int $firstRun, ?string $language): string
    {
        $leading = strspn($this->buffer, " \r", $start, $end - $start);
        $length = $leading + strcspn($this->buffer, "\n\r", $start + $leading, $end - $start - $leading);
        $line = str_repeat(' ', $leading).substr($this->buffer, $start + $leading, $length - $leading);
        $languages = [];
        for ($i = $firstRun; isset($this->languages[$i]) && $this->languages[$i][0] < $start + $length; ++$i) {
            [$offset, $change] = $this->languages[$i];
            $languages[$offset - $start] = $change;
        }
        [$offset, $size] = FirstLetter::range($line, $language, $languages);

        return MarginContent::collapseWhitespace(substr($line, $offset, $size));
    }
}
