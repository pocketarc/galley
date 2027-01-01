<?php

declare(strict_types=1);

namespace PocketArc\Galley\Layout;

use Closure;
use InvalidArgumentException;
use WeakMap;

final class OpeningLabels
{
    private readonly WeakMap $contentKeys;
    private array $measurements = [];
    private array $sharedTitles = [];

    public function __construct(private readonly MarginLayout $layout)
    {
        $this->contentKeys = new WeakMap();
    }

    private function measured(string $key, Closure $measure): DeferredLabel
    {
        if (!isset($this->measurements[$key])) {
            try {
                $this->measurements[$key] = $measure();
            } catch (InvalidArgumentException $error) {
                $this->measurements[$key] = $error->getMessage();
            }
        }
        $label = $this->measurements[$key];
        if (is_string($label)) {
            throw new InvalidArgumentException($label);
        }

        return $label;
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
            $titleKey = $geometry.'|'.$metrics.'|'.$reference;
            $titles[$reference] = $this->measured($titleKey, function () use (
                $paginate, $box, &$strings, $title, $position,
            ): DeferredLabel {
                if ($paginate === null) {
                    return $this->layout->openingLabel($box, [null]);
                }
                if ($strings === null) {
                    $pagination = $paginate();
                    $strings = $pagination->titles?->openingValues([$box], [], $pagination->completedPages);
                }
                $parts = $strings?->fragments($title, $position) ?? [];
                $measured = $this->layout->openingLabel($box, $parts);

                return $this->sharedTitles[hash('sha256', serialize($measured))] ??= $measured;
            });
        }

        return [$key.'|'.$geometry, $label->withTitles($titles)];
    }
}
