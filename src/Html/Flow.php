<?php

declare(strict_types=1);

namespace PocketArc\Galley\Html;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use PocketArc\Galley\Css\Stylesheet;
use PocketArc\Galley\Paper;

final readonly class Flow implements IteratorAggregate
{
    private function __construct(
        private HTMLDocument $document,
        private Stylesheet $styles,
        public Paper $paper,
        public bool $hasFirstPageRules,
        public int $fontSizePx,
        public ?string $language,
        public string $title,
        public ?string $background,
    ) {}

    public static function read(string $html, Paper $paper): self
    {
        Markup::validate($html);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

        $styles = new Stylesheet($document, $paper);
        $body = $document->body === null ? [] : $styles->properties($document->body);

        return new self($document, $styles, $styles->paper, $styles->hasFirstPageRules(), $styles->fontSizePx,
            $document->documentElement?->getAttribute('lang'), $document->title, $body['background-color'] ?? null);
    }

    public function paperFor(int $index): Paper
    {
        return $index === 0 ? $this->paper : $this->styles->followingPaper();
    }

    public function getIterator(): Generator
    {
        yield from $this->children($this->document);
    }

    private function children(HTMLDocument|Element $parent): Generator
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
            if (in_array($tag, ['body', 'p', 'div'], true)) {
                $style = $this->styles->properties($node);
                if ($tag === 'body') {
                    unset($style['background-color']);
                }
                yield new Block($style, $this->children($node));
            } elseif ($tag === 'br') {
                yield BreakType::Line;
            } elseif (in_array($tag, ['html', 'head', 'span'], true)) {
                yield from $this->children($node);
            } elseif ($tag === 'link' && in_array($node->getAttribute('rel'), ['match', 'mismatch', 'author', 'help'], true)) {
                continue;
            } elseif (!in_array($tag, ['title', 'meta', 'style'], true)) {
                throw new InvalidArgumentException("Unsupported HTML element: <{$tag}>.");
            }
        }
    }
}
