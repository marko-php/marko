<?php

declare(strict_types=1);

namespace Marko\Media\Repository;

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Entity\Media;
use Psr\Clock\ClockInterface;

readonly class MediaRepository implements MediaRepositoryInterface
{
    public function __construct(
        private MediaRows $mediaRows,
        private ClockInterface $clock,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
    ) {}

    /**
     * @throws EntityException|RepositoryException
     */
    public function save(
        Media $media,
    ): Media {
        $now = $this->databaseTimezoneConfig->format($this->clock->now());

        if ($media->id === null) {
            $media->createdAt ??= $now;
            $media->updatedAt ??= $now;
        } else {
            $media->updatedAt = $now;
        }

        $this->mediaRows->save($media);

        return $media;
    }

    /**
     * @throws RepositoryException
     */
    public function delete(
        int $id,
    ): void {
        $media = $this->mediaRows->find($id);

        if ($media === null) {
            return;
        }

        $this->mediaRows->delete($media);
    }

    public function find(
        int $id,
    ): ?Media {
        return $this->mediaRows->find($id);
    }

    /**
     * @throws RepositoryException
     */
    public function findMany(
        array $ids,
    ): array {
        if ($ids === []) {
            return [];
        }

        return $this->mediaRows->query()
            ->whereIn('id', $ids)
            ->getEntities()
            ->toArray();
    }
}
