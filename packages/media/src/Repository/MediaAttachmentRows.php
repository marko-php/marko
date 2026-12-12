<?php

declare(strict_types=1);

namespace Marko\Media\Repository;

use Marko\Database\Repository\Repository;
use Marko\Media\Entity\MediaAttachment;

/**
 * @extends Repository<MediaAttachment>
 */
class MediaAttachmentRows extends Repository
{
    protected const string ENTITY_CLASS = MediaAttachment::class;
}
