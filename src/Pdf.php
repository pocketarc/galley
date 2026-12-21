<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use RuntimeException;

final readonly class Pdf
{
    private function __construct(private string $bytes, public Paper $paper) {}

    public static function html(string $html, Paper $paper = new Paper()): self
    {
        $flow = Flow::read($html);
        $paper = $flow->paper($paper);
        $pages = TextLayout::pages($flow, $paper);

        return new self(PdfWriter::write($pages, $paper, $flow->language, $flow->title, $flow->background), $paper);
    }

    public function output(): string
    {
        return $this->bytes;
    }

    public function save(string $path): void
    {
        if (file_put_contents($path, $this->bytes) !== strlen($this->bytes)) {
            throw new RuntimeException("Cannot save the PDF to {$path}.");
        }
    }
}
