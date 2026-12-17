<?php

declare(strict_types=1);

use Marko\Routing\PathPattern;

it(
    'matches a path against a pattern where a star matches any characters and a leading slash is ignored',
    function (): void {
        expect(PathPattern::matches('/api/*', '/api/posts/1'))->toBeTrue()
            ->and(PathPattern::matches('api/*', '/api/posts'))->toBeTrue()
            ->and(PathPattern::matches('/api/*', 'api/posts'))->toBeTrue()
            ->and(PathPattern::matches('/api/*', '/web/posts'))->toBeFalse()
            ->and(PathPattern::matches('/posts', '/posts'))->toBeTrue()
            ->and(PathPattern::matches('/posts', '/posts/1'))->toBeFalse()
            ->and(PathPattern::matches('/', '/'))->toBeTrue()
            ->and(PathPattern::matches('/a.b', '/axb'))->toBeFalse();
    },
);
