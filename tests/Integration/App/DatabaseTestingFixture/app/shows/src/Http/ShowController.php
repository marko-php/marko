<?php

declare(strict_types=1);

namespace Marko\Integration\DatabaseTesting\Http;

use Marko\Database\Attributes\BindEntity;
use Marko\Integration\DatabaseTesting\Entity\Show;
use Marko\Integration\DatabaseTesting\Repository\ShowRepository;
use Marko\Integration\DatabaseTesting\Service\PublishShow;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;
use Throwable;

readonly class ShowController
{
    public function __construct(
        private PublishShow $publishShow,
    ) {}

    #[Get('/shows/{slug}')]
    public function show(
        #[BindEntity(ShowRepository::class, by: 'slug', param: 'slug')] Show $show,
    ): Response {
        return new Response($show->title);
    }

    /**
     * @throws Throwable
     */
    #[Post('/shows/{slug}')]
    public function publish(
        string $slug,
    ): Response {
        return new Response((string) $this->publishShow->publish($slug)->id, 201);
    }
}
