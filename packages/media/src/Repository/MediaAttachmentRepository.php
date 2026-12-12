<?php

declare(strict_types=1);

namespace Marko\Media\Repository;

use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Media\Contracts\MediaAttachmentRepositoryInterface;
use Marko\Media\Entity\MediaAttachment;

readonly class MediaAttachmentRepository implements MediaAttachmentRepositoryInterface
{
    public function __construct(
        private MediaAttachmentRows $mediaAttachmentRows,
    ) {}

    /**
     * @throws EntityException|RepositoryException
     */
    public function attach(
        int $mediaId,
        string $attachableType,
        int|string $attachableId,
    ): void {
        $attachment = new MediaAttachment();
        $attachment->mediaId = $mediaId;
        $attachment->attachableType = $attachableType;
        $attachment->attachableId = (string) $attachableId;

        $this->mediaAttachmentRows->save($attachment);
    }

    /**
     * @throws EntityException|RepositoryException
     */
    public function detach(
        int $mediaId,
        string $attachableType,
        int|string $attachableId,
    ): void {
        $attachments = $this->mediaAttachmentRows->findBy([
            'mediaId' => $mediaId,
            'attachableType' => $attachableType,
            'attachableId' => (string) $attachableId,
        ]);

        foreach ($attachments as $attachment) {
            $this->mediaAttachmentRows->delete($attachment);
        }
    }

    /**
     * @throws RepositoryException
     */
    public function findByAttachable(
        string $attachableType,
        int|string $attachableId,
    ): array {
        return $this->mediaAttachmentRows->query()
            ->where('attachable_type', '=', $attachableType)
            ->where('attachable_id', '=', (string) $attachableId)
            ->orderBy('id')
            ->getEntities()
            ->map(fn (MediaAttachment $attachment): int => $attachment->mediaId);
    }
}
