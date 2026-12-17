<?php

declare(strict_types=1);

use Marko\Search\Contracts\SearchDriverFactoryInterface;
use Marko\Search\Driver\DatabaseSearchDriverFactory;

return [
    'fallbacks' => [
        SearchDriverFactoryInterface::class => DatabaseSearchDriverFactory::class,
    ],
];
