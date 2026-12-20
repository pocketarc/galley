<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;

final readonly class Flow implements IteratorAggregate
{
    private function __construct(
        private HTMLDocument $document,
        public ?string $language,
        public string $title,
    ) {}

    public static function read(string $html): self
    {
        Markup::validate($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        return new self($document, $document->documentElement?->getAttribute('lang'), $document->title);
    }

    public function getIterator(): Generator
    {
        yield from self::children($this->document);
    }

    private static function children(HTMLDocument|Element $parent): Generator
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                if (preg_match('/[^\t\n\f\r\x20-\x7e]/', $node->data)) {
                    throw new InvalidArgumentException('Galley supports only printable ASCII text.');
                }

                yield $node->data;
                continue;
            }

            if (!$node instanceof Element) {
                continue;
            }

            $tag = $node->localName;
            $block = $tag === 'p' || $tag === 'div';
            $style = trim($node->getAttribute('style') ?? '');
            if ($style !== '' && (!$block || !preg_match('/^break-before\s*:\s*page\s*;?$/i', $style))) {
                throw new InvalidArgumentException("Unsupported CSS style: {$style}.");
            }

            if ($block) {
                yield $style === '' ? BreakType::Block : BreakType::Page;
                yield from self::children($node);
                yield BreakType::Block;
            } elseif ($tag === 'br') {
                yield BreakType::Line;
            } elseif (in_array($tag, ['html', 'head', 'body', 'span'], true)) {
                yield from self::children($node);
            } elseif ($tag === 'link' && in_array($node->getAttribute('rel'), ['match', 'mismatch'], true)) {
                continue;
            } elseif ($tag !== 'title' && $tag !== 'meta') {
                throw new InvalidArgumentException("Unsupported HTML element: <{$tag}>.");
            }
        }
    }
}
