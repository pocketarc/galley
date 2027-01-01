<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use InvalidArgumentException;
use WeakMap;

final class OpeningLabels
{
    private const int MEASUREMENT_LIMIT = 8;

    private readonly WeakMap $contentKeys;
    private array $measurements = [];
    private array $captures = [];
    private array $sharedTitles = [];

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
        $parts = [];
        foreach ($fragments as $part) {
            hash_update($hash, serialize($part));
            $parts[] = $part;
        }
        $key = hash_final($hash);
        $this->sharedTitles[$key] ??= $parts;

        return $key;
    }

    public function forBox(array $box, ?string $geometry, ?Closure $paginate): array
    {
        // Changing one label leaves the text in other boxes unchanged.
        $content = $box['content'];
        $contentKey = $this->contentKeys[$content] ??= hash('sha256', serialize($content));
        $metrics = hash('sha256', serialize([$box['font'], $box['font-size'], $box['word-spacing'],
            $box['letter-spacing'], $box['text-transform']]));
        $key = $contentKey.$metrics;
        $label = $this->measured($key, fn () => $this->layout->openingLabel($box));
        if ($label->references === []) {
            return [$key, $label];
        }

        $titles = [];
        $strings = null;
        foreach ($label->references as $reference => [$title, $position]) {
            // Pagination determines the title text. Font and spacing determine its width.
            $capture = $geometry.'|'.$reference;
            if (!isset($this->captures[$capture])) {
                if ($paginate !== null && $strings === null) {
                    $pagination = $paginate();
                    $strings = $pagination->titles?->openingValues([$box], [], $pagination->completedPages);
                }
                $parts = $paginate === null ? [null] : ($strings?->fragments($title, $position) ?? []);
                $this->captures[$capture] = $this->capture($parts);
            }
            $titleKey = $this->captures[$capture];
            $titles[$reference] = $this->measured('title:'.$titleKey.$metrics,
                fn () => $this->layout->openingLabel($box, $this->sharedTitles[$titleKey]));
        }

        return [$key.'|'.$geometry, $label->withTitles($titles)];
    }
}
