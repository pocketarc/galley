<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use InvalidArgumentException;
use PocketArc\Galley\Css\CounterReference;
use PocketArc\Galley\Css\MarginContent;
use WeakMap;

final class OpeningLabels
{
    private const int MEASUREMENT_LIMIT = 8;

    private readonly WeakMap $contentKeys;
    private array $measurements = [];
    private array $passages = [];
    private array $assignments = [];
    private array $sharedTitles = [];
    private array $titleCounters = [];

    public function __construct(private readonly MarginLayout $layout)
    {
        $this->contentKeys = new WeakMap();
    }

    private function measured(string $key, Closure $measure): DeferredLabel
    {
        if (isset($this->measurements[$key])) {
            $label = $this->measurements[$key];
            unset($this->measurements[$key]);
        } else {
            try {
                $label = $measure();
            } catch (InvalidArgumentException $error) {
                $label = $error->getMessage();
            }
            // Each set of font metrics can retain a copy of every measured fragment.
            if (count($this->measurements) >= self::MEASUREMENT_LIMIT) {
                unset($this->measurements[array_key_first($this->measurements)]);
            }
        }
        $this->measurements[$key] = $label;
        if (is_string($label)) {
            throw new InvalidArgumentException($label);
        }

        return $label;
    }

    private function capture(iterable $fragments): string
    {
        $hash = hash_init('sha256');
        $parts = $counters = [];
        foreach ($fragments as $part) {
            if ($part instanceof TitleRange) {
                [$id, $buffer] = $this->passages[$part->buffer] ??= [count($this->passages), $part->buffer];
                $part = new TitleRange($buffer, $part->start, $part->end, $part->inline);
                hash_update($hash, serialize([$id, $part->start, $part->end, $part->inline]));
            } elseif (is_string($part)) {
                // Titles with different prefixes or suffixes can share a long passage.
                [$id, $part] = $this->passages[$part] ??= [count($this->passages), $part];
                hash_update($hash, 'text'.$id.';');
            } else {
                if ($part instanceof CounterReference && $part->name !== 'pages') {
                    $counters[$part->name] = true;
                }
                hash_update($hash, serialize($part));
            }
            $parts[] = $part;
        }
        $key = hash_final($hash);
        $this->sharedTitles[$key] ??= $parts;
        $this->titleCounters[$key] ??= $counters;

        return $key;
    }

    public function snapshot(OpeningPagination $pagination): array
    {
        // A later candidate may need a different title from the same opening sheet.
        $titles = $pagination->titles?->openingAssignments($pagination->completedPages, $this->capture(...)) ?? [];
        $key = hash('sha256', serialize($titles));
        $this->assignments[$key] ??= $titles;

        return [$pagination->completedPages, $pagination->complete, $this->assignments[$key]];
    }

    private static function describe(MarginContent $content): array
    {
        $references = $counters = [];
        foreach ($content->fragments([], null, true) as $part) {
            if (is_array($part)) {
                $references[$part['string'].' '.$part['position']] = true;
            } elseif ($part instanceof CounterReference && $part->name !== 'pages') {
                $counters[$part->name] = true;
            }
        }

        return [hash('sha256', serialize($content)), $references, $counters];
    }

    public function forBox(array $box, ?array $assignments): array
    {
        // Changing one label leaves the text in other boxes unchanged.
        $content = $box['content'];
        [$key, $references, $counters] = $this->contentKeys[$content] ??= self::describe($content);
        $metrics = hash('sha256', serialize([$box['font'], $box['font-size'], $box['word-spacing'],
            $box['letter-spacing'], $box['text-transform']]));
        $key .= $metrics;
        $titles = [];
        foreach ($references as $reference => $_) {
            // Pagination determines the title text. Font and spacing determine its width.
            $titles[$reference] = $assignments[$reference] ?? $this->capture($assignments === null ? [null] : []);
            $counters += $this->titleCounters[$titles[$reference]];
        }

        return [[$key, $titles], $counters, fn () => $this->measureBox($box, $key, $metrics, $titles)];
    }

    private function measureBox(array $box, string $key, string $metrics, array $titles): DeferredLabel
    {
        $label = $this->measured($key, fn () => $this->layout->openingLabel($box));
        if ($titles === []) {
            return $label;
        }
        foreach ($titles as $reference => $titleKey) {
            $titles[$reference] = $this->measured('title:'.$titleKey.$metrics,
                fn () => $this->layout->openingLabel($box, $this->titleFragments($titleKey)));
        }

        return $label->withTitles($titles);
    }

    private function titleFragments(string $key): iterable
    {
        foreach ($this->sharedTitles[$key] as $part) {
            yield $part instanceof TitleRange ? $part->text() : $part;
        }
    }
}
