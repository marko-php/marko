<?php

declare(strict_types=1);

namespace App\SaveSafety\Repository;

use App\SaveSafety\Entity\Post;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<Post>
 */
class PostRepository extends Repository
{
    protected const string ENTITY_CLASS = Post::class;
}
