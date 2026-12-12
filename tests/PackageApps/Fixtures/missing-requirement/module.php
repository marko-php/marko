<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;

return [
    // Needs a class from marko/config, which composer.json does not require
    'boot' => function (ConfigRepositoryInterface $config): void {},
];
