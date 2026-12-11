<?php

declare(strict_types=1);

use Marko\Search\Exceptions\SearchException;

it('creates invalidMaxPerPage exception naming search.max_per_page and the bad value', function (): void {
    $exception = SearchException::invalidMaxPerPage(-5);

    expect($exception->getMessage())->toBe('search.max_per_page must be a positive integer, got -5')
        ->and($exception->getContext())->toBe('While reading search.max_per_page from the search config')
        ->and($exception->getSuggestion())->toBe('Set max_per_page to 1 or more in config/search.php');
});
