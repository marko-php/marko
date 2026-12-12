<?php

declare(strict_types=1);

use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Exceptions\NoDriverException;

it('reports a missing binding for any other search interface', function (): void {
    $exception = NoDriverException::noDriverInstalled(SearchableInterface::class);

    expect($exception->getMessage())->toBe('No implementation is bound for ' . SearchableInterface::class . '.')
        ->and($exception->getContext())->not->toContain(SearchDriverFactoryInterface::class)
        ->and($exception->getSuggestion())
        ->toContain('Bind ' . SearchableInterface::class . ' to an implementation')
        ->toContain('module.php')
        ->not->toContain(SearchDriverFactoryInterface::class);
});
