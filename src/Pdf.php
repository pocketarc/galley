<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use RuntimeException;

final readonly class Pdf
{
    private function __construct(private string $bytes, public Paper $paper, public array $papers) {}

    public static function html(string $html, Paper $paper = new Paper(), Font $font = Font::Courier): self
    {
        $flow = Flow::read($html, $paper);
        $pages = TextLayout::sheets($flow, $font);
        [$bytes, $papers] = PdfWriter::write($pages, $flow, $font);

        return new self($bytes, $flow->paper, $papers);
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
