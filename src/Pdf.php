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
        array $namedDestinations = [],
        bool $externalLinks = false,
        bool $compress = false,
        ?InitialView $initialView = null,
    ): self {
        if (!array_is_list($namedDestinations)) {
            throw new InvalidArgumentException('Pass namedDestinations as a list of names.');
        }
        foreach ($namedDestinations as $name) {
            if (!is_string($name) || $name === '' || str_contains($name, "\0") || preg_match('//u', $name) !== 1) {
                throw new InvalidArgumentException('Use nonempty UTF-8 strings without null bytes for named destinations.');
            }
        }
        $flow = Flow::read($html, $paper, $font, $internalLinks, $namedDestinations, $externalLinks);
        try {
            return self::render($flow, $compress, $initialView);
        } catch (PageLimitExceeded $limit) {
            // The number of extra sheets from automatic breaks is known only after layout.
            $relaxed = $flow->withoutAvoidance();
            if ($relaxed === null) {
                throw $limit;
            }
            try {
                return self::render($relaxed, $compress, $initialView);
            } catch (InvalidArgumentException) {
                // A layout retry can move the start of a named section to the opposite side of the sheet.
                throw $limit;
            }
        }
    }

    private static function render(Flow $flow, bool $compress, ?InitialView $initialView): self
    {
        [$bytes, $papers] = PdfWriter::write(TextLayout::sheets($flow), $flow, $compress, $initialView);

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
