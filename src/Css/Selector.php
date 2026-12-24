<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use LogicException;

final readonly class Selector
{
    public function __construct(
        private CompoundSelector $subject,
        private array $prefixes,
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
        return (new SelectorParser($selector, $strings))->parse();
    }

    public static function listFromTokens(string $source, array $strings): iterable
    {
        $start = $depth = 0;
        for ($i = 0; $i < strlen($source); ++$i) {
            if ($source[$i] === '(') {
                ++$depth;
            } elseif ($source[$i] === ')') {
                --$depth;
            } elseif ($source[$i] === ',' && $depth === 0) {
                yield self::fromTokens(trim(substr($source, $start, $i - $start)), $strings);
                $start = $i + 1;
            }
        }
        yield self::fromTokens(trim(substr($source, $start)), $strings);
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
        if ($this->prefixes === [] && ($query = $this->subject->query()) !== null) {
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
            $positions = [
                'child' => $index,
                'of-type' => $indices[$tag],
                'last-child' => $total - $index + 1,
                'last-of-type' => ($totals[$tag] ?? 0) - $indices[$tag] + 1,
            ];
            if ($this->subject->matches($child, $positions, $candidates)) {
                yield $child;
            }
            $below = $inherited;
            $children = $adjacent = [];
            foreach ($candidates as $prefix => $_) {
                foreach ($this->prefixes[$prefix] ?? [] as $next => [$compound, $combinator]) {
                    if (!$compound->matches($child, $positions, $candidates)) {
                        continue;
                    }
                    match ($combinator) {
                        ' ' => $below[$next] = true,
                        '>' => $children[$next] = true,
                        '+' => $adjacent[$next] = true,
                        '~' => $following[$next] = true,
                        default => throw new LogicException('Unknown CSS combinator.'),
                    };
                }
            }
            if ($child->firstElementChild !== null) {
                yield from $this->descendants($child, $below, $children);
            }
        }
    }
}
