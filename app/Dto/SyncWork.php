<?php

namespace App\Dto;

/**
 * What a game-system sync actually did, per item.
 *
 * Every synced item lands in exactly one of created, contentChanged,
 * statisticsChanged or unchanged; the two cover counters are orthogonal to
 * that split (a kept cover belongs to an unchanged item, a downloaded one to
 * any of the four).
 */
class SyncWork
{
    public function __construct(
        public readonly int $created = 0,
        public readonly int $contentChanged = 0,
        public readonly int $statisticsChanged = 0,
        public readonly int $unchanged = 0,
        public readonly int $coversDownloaded = 0,
        public readonly int $coversKept = 0,
    ) {}

    public static function empty(): self
    {
        return new self;
    }

    public function merge(self $other): self
    {
        return new self(
            $this->created + $other->created,
            $this->contentChanged + $other->contentChanged,
            $this->statisticsChanged + $other->statisticsChanged,
            $this->unchanged + $other->unchanged,
            $this->coversDownloaded + $other->coversDownloaded,
            $this->coversKept + $other->coversKept,
        );
    }

    /**
     * @return array{created: int, content_changed: int, statistics_changed: int, unchanged: int, covers_downloaded: int, covers_kept: int}
     */
    public function toArray(): array
    {
        return [
            'created' => $this->created,
            'content_changed' => $this->contentChanged,
            'statistics_changed' => $this->statisticsChanged,
            'unchanged' => $this->unchanged,
            'covers_downloaded' => $this->coversDownloaded,
            'covers_kept' => $this->coversKept,
        ];
    }
}
