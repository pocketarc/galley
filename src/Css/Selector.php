<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use LogicException;
use PocketArc\Galley\Html\Language;
use SplObjectStorage;

final readonly class Selector
{
    public function __construct(
        private CompoundSelector $subject,
        private array $prefixes,
        private bool $needsTotals,
        public array $specificity,
        private array $filters = [],
        private array $relations = [],
        private array $languages = [],
        public ?string $pseudoElement = null,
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
        $source = Tokenizer::restore($selector, $strings);

        return new InvalidArgumentException("Unsupported CSS selector: {$source}.");
    }

    public function elements(HTMLDocument $document): iterable
    {
        $remaining = [];
        $sets = [];
        $this->countFilterUses($remaining);

        return $this->matches($document, $remaining, $sets);
    }

    private function countFilterUses(array &$remaining): void
    {
        foreach ($this->filters as $axis => [$filter]) {
            if (isset($remaining[$axis])) {
                ++$remaining[$axis];
            } else {
                $remaining[$axis] = 1;
                $filter->countFilterUses($remaining);
            }
        }
    }

    private function matches(HTMLDocument $document, array &$remaining, array &$sets): iterable
    {
        if ($this->prefixes === [] && ($query = $this->subject->query()) !== null) {
            return $document->querySelectorAll($query);
        }

        return $this->indexedMatches($document, $remaining, $sets);
    }

    private function indexedMatches(HTMLDocument $document, array &$remaining, array &$sets): iterable
    {
        $members = [];
        foreach ($this->filters as $axis => [$filter, $reverse]) {
            if (!isset($sets[$axis])) {
                $set = new SplObjectStorage();
                foreach ($filter->matches($document, $remaining, $sets) as $element) {
                    $set[$element] = true;
                }
                $sets[$axis] = $set;
            }
            $members[$axis] = [$sets[$axis], $reverse];
            // Caching matches until the query ends can retain a full set of elements per nesting level.
            if (--$remaining[$axis] === 0) {
                unset($sets[$axis]);
            }
        }
        $anchors = [];
        foreach ($this->relations as $prefix => $options) {
            $set = new SplObjectStorage();
            foreach ($options as $relative) {
                $set->addAll($relative->anchors($document));
            }
            $anchors[$prefix] = $set;
        }
        $unknown = $this->languagePrefixes('');
        foreach ($this->descendants($document, [0 => true], [], $members, $anchors, $unknown) as $element) {
            yield $element;
        }
    }

    private function languagePrefixes(string $tag): array
    {
        $subtags = Language::subtags($tag);
        $matches = [];
        foreach ($this->languages as $prefix => $selector) {
            if ($subtags !== null && $selector->matches($subtags)) {
                $matches[$prefix] = true;
            }
        }

        return $matches;
    }

    private function descendants(
        HTMLDocument|Element $parent,
        array $inherited,
        array $direct,
        array $members,
        array $anchors,
        array $parentLanguage,
    ): iterable {
        $total = 0;
        $totals = [];
        if ($this->needsTotals) {
            for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
                ++$total;
                $tag = $child->localName;
                $totals[$tag] = ($totals[$tag] ?? 0) + 1;
                foreach ($members as $axis => [$set, $reverse]) {
                    if ($reverse && isset($set[$child])) {
                        $totals[$axis] = ($totals[$axis] ?? 0) + 1;
                    }
                }
            }
        }

        $index = 0;
        $indices = [];
        $following = $adjacent = [];
        for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
            ++$index;
            $tag = $child->localName;
            $indices[$tag] = ($indices[$tag] ?? 0) + 1;

            // The same ranges match until a descendant changes or clears the inherited language.
            $language = $parentLanguage;
            if ($this->languages !== [] && ($lang = $child->getAttribute('lang')) !== null) {
                $language = $this->languagePrefixes($lang);
            }

            // Only one ancestor or sibling needs to match the full selector prefix.
            $candidates = $inherited + $direct + $following + $adjacent + $language;
            foreach ($anchors as $prefix => $set) {
                if (isset($set[$child])) {
                    $candidates[$prefix] = true;
                }
            }
            $positions = [
                'child' => $index,
                'of-type' => $indices[$tag],
                'last-child' => $total - $index + 1,
                'last-of-type' => ($totals[$tag] ?? 0) - $indices[$tag] + 1,
            ];
            foreach ($members as $axis => [$set, $reverse]) {
                if (isset($set[$child])) {
                    $indices[$axis] = ($indices[$axis] ?? 0) + 1;
                    $positions[$axis] = $indices[$axis];
                    if ($reverse) {
                        $positions[-$axis] = $totals[$axis] - $indices[$axis] + 1;
                    }
                }
            }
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
                yield from $this->descendants($child, $below, $children, $members, $anchors, $language);
            }
        }
    }
}
