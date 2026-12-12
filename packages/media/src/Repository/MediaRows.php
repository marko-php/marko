<?php

declare(strict_types=1);

namespace Marko\Media\Repository;

use Marko\Database\Repository\Repository;
use Marko\Media\Entity\Media;

/**
 * @extends Repository<Media>
 */
class MediaRows extends Repository
{
    protected const string ENTITY_CLASS = Media::class;
}
