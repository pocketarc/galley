<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use LogicException;

final readonly class Selector
{
    private function __construct(
        private array $compounds,
        private array $combinators,
        private bool $needsTotals,
        public array $specificity,
    ) {}

    public static function parse(string $selector): self
    {
        $strings = [];
        $source = Tokenizer::prepare($selector, $strings);

        return self::fromTokens($source, $strings);
    }

    public static function fromTokens(string $selector, array $strings): self
    {
        $compounds = [];
        $combinators = [];
        $offset = $types = 0;
        $needsTotals = false;
        while (true) {
            $compound = CompoundSelector::read($selector, $offset, $strings);
            $compounds[] = $compound;
            $needsTotals = $needsTotals || $compound->needsTotals();
            if ($compound->tag !== '') {
                ++$types;
            }
            if ($offset === strlen($selector)) {
                break;
            }
            if (!preg_match('/\s*+([>+~])\s*+|\s++/A', $selector, $token, 0, $offset)
                || trim($token[0], "\v") === '') {
                throw self::unsupported($selector, $strings);
            }
            $combinators[] = $token[1] ?? ' ';
            $offset += strlen($token[0]);
        }
        $classes = substr_count($selector, '.') + substr_count($selector, ':') + substr_count($selector, '[');
        $specificity = [0, substr_count($selector, '#'), $classes, $types];

        return new self($compounds, $combinators, $needsTotals, $specificity);
    }

    public static function unsupported(string $selector, array $strings): InvalidArgumentException
    {
        $source = preg_replace_callback('/\x1f(\d+)\x1f/',
            static fn (array $match) => json_encode($strings[$match[1]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            str_replace("\v", '/**/', $selector));

        return new InvalidArgumentException("Unsupported CSS selector: {$source}.");
    }

    public function elements(HTMLDocument $document): iterable
    {
        if ($this->combinators === [] && ($query = $this->compounds[0]->query()) !== null) {
            return $document->querySelectorAll($query);
        }

        return $this->indexedMatches($document);
    }

    private function indexedMatches(HTMLDocument $document): iterable
    {
        foreach ($this->descendants($document, [0 => true], []) as $element) {
            yield $element;
        }
    }

    private function descendants(HTMLDocument|Element $parent, array $inherited, array $direct): iterable
    {
        $total = 0;
        $totals = [];
        if ($this->needsTotals) {
            for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
                ++$total;
                $tag = $child->localName;
                $totals[$tag] = ($totals[$tag] ?? 0) + 1;
            }
        }

        $index = 0;
        $indices = [];
        $following = $adjacent = [];
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            ++$index;
            $tag = $child->localName;
            $indices[$tag] = ($indices[$tag] ?? 0) + 1;

            // Only one ancestor or sibling needs to match the full selector prefix.
            $candidates = $inherited + $direct + $following + $adjacent;
            $below = $inherited;
            $children = $adjacent = [];
            foreach ($candidates as $step => $_) {
                if (!$this->compounds[$step]->matches($child, $index, $indices[$tag], $total, $totals[$tag] ?? 0)) {
                    continue;
                }
                if (!isset($this->combinators[$step])) {
                    yield $child;
                    continue;
                }
                match ($this->combinators[$step]) {
                    ' ' => $below[$step + 1] = true,
                    '>' => $children[$step + 1] = true,
                    '+' => $adjacent[$step + 1] = true,
                    '~' => $following[$step + 1] = true,
                    default => throw new LogicException('Unknown CSS combinator.'),
                };
            }
            if ($child->firstElementChild !== null) {
                yield from $this->descendants($child, $below, $children);
            }
        }
    }
}
