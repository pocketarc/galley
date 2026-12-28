<?php

declare(strict_types=1);

namespace PocketArc\Galley;

use InvalidArgumentException;
use PocketArc\Galley\Html\Flow;
use PocketArc\Galley\Layout\TextLayout;
use RuntimeException;

final readonly class Pdf
{
    private function __construct(private string $bytes, public Paper $paper, public array $papers) {}

    public static function html(
        string $html,
        Paper $paper = new Paper(),
        Font $font = Font::Courier,
        bool $internalLinks = false,
    ): self {
        $flow = Flow::read($html, $paper, $font, $internalLinks);
        try {
            return self::render($flow);
        } catch (PageLimitExceeded $limit) {
            // The number of extra sheets from automatic breaks is known only after layout.
            $relaxed = $flow->withoutAvoidance();
            if ($relaxed === null) {
                throw $limit;
            }
            try {
                return self::render($relaxed);
            } catch (InvalidArgumentException) {
                // A layout retry can move the start of a named section to the opposite side of the sheet.
                throw $limit;
            }
        }
    }

    private static function render(Flow $flow): self
    {
        [$bytes, $papers] = PdfWriter::write(TextLayout::sheets($flow), $flow);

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
