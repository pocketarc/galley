<?php

declare(strict_types=1);

namespace PocketArc\Galley\Css;

use Dom\Element;
use Dom\HTMLDocument;
use InvalidArgumentException;
use LogicException;
use PocketArc\Galley\Html\Direction;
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
        private array $directions = [],
    ) {}

    public static function parse(string $selector): self
    {
        $strings = [];
        $source = Tokenizer::prepare($selector, $strings);

        return self::fromTokens($source, $strings);
    }

    public static function fromTokens(string $selector, array $strings, bool $strict = false): self
    {
        $source = self::decodePseudoNames($selector, $strings);
        try {
            return (new SelectorParser($source, $strings, strict: $strict))->parse();
        } catch (InvalidArgumentException $error) {
            throw $source === $selector ? $error : self::unsupported($selector, $strings);
        }
    }

    public static function decodePseudoNames(string $selector, array $strings): string
    {
        if (!str_contains($selector, "\x1e") || !str_contains($selector, ':')) {
            return $selector;
        }

        return preg_replace_callback('/(*UTF)(?<=:)'.Tokenizer::ESCAPABLE_IDENTIFIER.'/',
            static fn (array $token) => Tokenizer::keyword($token[0], $strings), $selector)
            ?? throw self::unsupported($selector, $strings);
    }

    public static function listFromTokens(string $source, array $strings): iterable
    {
        $parser = new SelectorParser($source, $strings);
        foreach ($parser->entries() as $selector) {
            yield self::fromTokens($selector, $strings);
        }
    }

    public static function unsupported(string $selector, array $strings): InvalidArgumentException
    {
        $source = preg_replace_callback('/\x1f(\d+)\x1f|\x1e(\d+)\x1e/',
            static fn (array $match) => isset($match[2]) ? $strings[$match[2]]
                : json_encode($strings[$match[1]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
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
        $members = [];
        foreach ($this->filters as $axis => [$filter, $reverse]) {
            $set = new SplObjectStorage();
            foreach ($filter->elements($document) as $element) {
                $set[$element] = true;
            }
            $members[$axis] = [$set, $reverse];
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

    private static function typeKey(Element $element): string
    {
        return $element->namespaceURI."\0".$element->localName;
    }

    private function descendants(
        HTMLDocument|Element $parent,
        array $inherited,
        array $direct,
        array $members,
        array $anchors,
        array $parentLanguage,
        string $parentDirection = 'ltr',
    ): iterable {
        $total = 0;
        $totals = [];
        if ($this->needsTotals) {
            for ($child = $parent->firstElementChild; $child !== null; $child = $child->nextElementSibling) {
                ++$total;
                $tag = self::typeKey($child);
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
            $tag = self::typeKey($child);
            $indices[$tag] = ($indices[$tag] ?? 0) + 1;

            // The same ranges match until a descendant changes or clears the inherited language.
            $language = $parentLanguage;
            if ($this->languages !== [] && ($lang = $child->getAttribute('lang')) !== null) {
                $language = $this->languagePrefixes($lang);
            }

            // The CSS `direction` property does not affect `:dir()` matching.
            $direction = $parentDirection;
            if ($this->directions !== []) {
                $direction = Direction::of($child, $parentDirection);
            }

            // Only one ancestor or sibling needs to match the full selector prefix.
            $candidates = $inherited + $direct + $following + $adjacent + $language + ($this->directions[$direction] ?? []);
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
                    $positions[$axis] = $reverse ? $totals[$axis] - $indices[$axis] + 1 : $indices[$axis];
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
                yield from $this->descendants($child, $below, $children, $members, $anchors, $language, $direction);
            }
        }
    }
}
