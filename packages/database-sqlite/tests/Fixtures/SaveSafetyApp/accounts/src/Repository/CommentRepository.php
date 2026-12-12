<?php

declare(strict_types=1);

namespace App\SaveSafety\Repository;

use App\SaveSafety\Entity\Comment;
use Marko\Database\Repository\Repository;

/**
 * @extends Repository<Comment>
 */
class CommentRepository extends Repository
{
    protected const string ENTITY_CLASS = Comment::class;
}
