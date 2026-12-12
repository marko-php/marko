<?php

declare(strict_types=1);

namespace Marko\Tests\Fixtures\EntityCollectionTypes;

use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;

use function PHPStan\Testing\assertType;

class TypedPost extends Entity
{
    public string $title = '';
}

/**
 * @param EntityCollection<TypedPost> $posts
 */
function collectionTypes(
    EntityCollection $posts,
): void {
    assertType('list<Marko\Tests\Fixtures\EntityCollectionTypes\TypedPost>', $posts->toArray());
    assertType('list<string>', $posts->map(fn (TypedPost $post): string => $post->title));
    assertType('list<mixed>', $posts->pluck('title'));
    assertType(
        'list<Marko\Database\Entity\EntityCollection<Marko\Tests\Fixtures\EntityCollectionTypes\TypedPost>>',
        $posts->chunk(2),
    );
    assertType(
        'array<Marko\Database\Entity\EntityCollection<Marko\Tests\Fixtures\EntityCollectionTypes\TypedPost>>',
        $posts->groupBy('title'),
    );
    assertType(
        'list<Marko\Tests\Fixtures\EntityCollectionTypes\TypedPost>',
        $posts->filter(fn (TypedPost $post): bool => $post->title !== '')->toArray(),
    );
    assertType('list<Marko\Tests\Fixtures\EntityCollectionTypes\TypedPost>', $posts->sortBy('title')->toArray());
}
