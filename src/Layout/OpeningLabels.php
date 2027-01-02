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
    private const int GROUP_SIZE = 16;

    private readonly WeakMap $contentKeys;
    private readonly WeakMap $styleKeys;
    private int $nextStyleKey = 0;
    private array $measurements = [];
    private array $passages = [];
    private array $slots = [];
    private array $groups = [];
    private array $sharedTitles = [];
    private array $titleCounters = [];

    public function __construct(private readonly MarginLayout $layout)
    {
        $this->contentKeys = new WeakMap();
        $this->styleKeys = new WeakMap();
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

    private function capture(iterable $fragments, array $ranges = []): string
    {
        $hash = hash_init('sha256');
        $parts = $counters = [];
        foreach ($fragments as $part) {
            if ($part instanceof TitleRange) {
                [$start, $slice] = $ranges[$part->buffer][$part->start];
                [$id, $buffer] = $this->passages[$slice] ??= [count($this->passages), $slice];
                $part = new TitleRange($buffer, $part->start - $start, $part->end - $start, $part->inline);
                hash_update($hash, serialize([$id, $part->start, $part->end, $part->inline]));
            } elseif (is_string($part)) {
                // Titles with different prefixes or suffixes can share a long passage.
                [$id, $part] = $this->passages[$part] ??= [count($this->passages), $part];
                hash_update($hash, 'text'.$id.';');
            } elseif ($part instanceof CounterReference) {
                if ($part->name !== 'pages') {
                    $counters[$part->name] = true;
                }
                hash_update($hash, $this->counterKey($part));
            } else {
                hash_update($hash, serialize($part));
            }
            $parts[] = $part;
        }
        $key = hash_final($hash);
        $this->sharedTitles[$key] ??= $parts;
        $this->titleCounters[$key] ??= $counters;

        return $key;
    }

    private static function slices(array $labels): array
    {
        $ranges = [];
        foreach ($labels as $parts) {
            foreach ($parts as $part) {
                if ($part instanceof TitleRange) {
                    $previous = $ranges[$part->buffer][$part->start] ?? null;
                    if ($previous === null || $part->end > $previous->end) {
                        $ranges[$part->buffer][$part->start] = $part;
                    }
                }
            }
        }
        foreach ($ranges as $buffer => $ends) {
            ksort($ends);
            $slice = null;
            $limit = 0;
            foreach ($ends as $start => $part) {
                if ($slice === null || $part->end > $limit) {
                    $limit = $part->end;
                    $slice = [$start, substr($part->buffer, $start, $limit - $start)];
                }
                $ranges[$buffer][$start] = $slice;
            }
        }

        return $ranges;
    }

    public function snapshot(OpeningPagination $pagination): array
    {
        // A later candidate may need a different title from the same opening sheet.
        $labels = [];
        $capture = static function (iterable $parts) use (&$labels): int {
            $labels[] = iterator_to_array($parts, false);

            return array_key_last($labels);
        };
        $titles = $pagination->titles?->openingAssignments($pagination->completedPages, $capture) ?? [];
        $ranges = self::slices($labels);
        $keys = array_map(fn (array $parts) => $this->capture($parts, $ranges), $labels);
        // Unfinished titles with the same prefix can have different endings.
        $level = $assignments = [];
        foreach ($titles as $reference => $id) {
            $slot = $this->slots[$reference] ??= count($this->slots);
            $assignments[$id] ??= $reference;
            $level[$slot] = [$keys[$id], $assignments[$id]];
        }

        // A slightly larger page often fits just one more title on the first sheet.
        $depth = 0;
        while ($level !== [] && (count($level) > 1 || !isset($level[0]))) {
            $groups = [];
            foreach ($level as $slot => $key) {
                $groups[intdiv($slot, self::GROUP_SIZE)][$slot % self::GROUP_SIZE] = $key;
            }
            $level = [];
            foreach ($groups as $index => $group) {
                ksort($group);
                $key = hash('sha256', serialize($group));
                $this->groups[$key] ??= $group;
                $level[$index] = $key;
            }
            ++$depth;
        }

        return [$pagination->completedPages, $pagination->complete, [$level[0] ?? null, $depth]];
    }

    private function title(?array $snapshot, string $reference): ?array
    {
        if ($snapshot === null || !isset($this->slots[$reference])) {
            return null;
        }
        [$key, $depth] = $snapshot;
        $slot = $this->slots[$reference];
        if ($slot >= self::GROUP_SIZE ** $depth) {
            return null;
        }
        while ($depth > 0 && $key !== null) {
            --$depth;
            $index = intdiv($slot, self::GROUP_SIZE ** $depth) % self::GROUP_SIZE;
            $key = $this->groups[$key][$index] ?? null;
        }

        return $key;
    }

    private function counterKey(CounterReference $counter): string
    {
        // Serializing a named counter style with a custom fallback also serializes the entire style map.
        $style = $this->styleKeys[$counter->style] ??= ++$this->nextStyleKey;

        return serialize([$counter->name, $style, $counter->separator]);
    }

    private function describe(MarginContent $content): array
    {
        $references = $counters = [];
        $hash = hash_init('sha256');
        hash_update($hash, serialize($content->stringNames));
        foreach ($content->fragments([], null, true) as $part) {
            hash_update($hash, $part instanceof CounterReference ? $this->counterKey($part) : serialize($part));
            if (is_array($part)) {
                $references[$part['string'].' '.$part['position']] = true;
            } elseif ($part instanceof CounterReference && $part->name !== 'pages') {
                $counters[$part->name] = true;
            }
        }

        return [hash_final($hash), $references, $counters];
    }

    public function forBox(array $box, ?array $assignments): array
    {
        // Changing one label leaves the text in other boxes unchanged.
        $content = $box['content'];
        [$key, $references, $counters] = $this->contentKeys[$content] ??= $this->describe($content);
        $metrics = hash('sha256', serialize([$box['font'], $box['font-size'], $box['word-spacing'],
            $box['letter-spacing'], $box['text-transform']]));
        $key .= $metrics;
        $titles = [];
        foreach ($references as $reference => $_) {
            // Pagination determines the title text. Font and spacing determine its width.
            $titles[$reference] = $this->title($assignments, $reference)
                ?? [$this->capture($assignments === null ? [null] : []), $reference];
            $counters += $this->titleCounters[$titles[$reference][0]];
        }

        return [[$key, $titles], $counters, fn () => $this->measureBox($box, $key, $metrics, $titles)];
    }

    private function measureBox(array $box, string $key, string $metrics, array $titles): DeferredLabel
    {
        $label = $this->measured($key, fn () => $this->layout->openingLabel($box));
        if ($titles === []) {
            return $label;
        }
        $assignments = [];
        foreach ($titles as $reference => [$titleKey, $assignment]) {
            $assignments[$reference] = $assignment;
            $titles[$reference] = $this->measured('title:'.$titleKey.$metrics,
                fn () => $this->layout->openingLabel($box, $this->titleFragments($titleKey)));
        }

        return $label->withTitles($titles, $assignments);
    }

    private function titleFragments(string $key): iterable
    {
        foreach ($this->sharedTitles[$key] as $part) {
            yield $part instanceof TitleRange ? $part->text() : $part;
        }
    }
}
