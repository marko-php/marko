<?php

declare(strict_types=1);

use Marko\Tools\ApiCheck\ApiCheck;

// Reports the breaking changes to the API between two git refs of the repository of the current directory.

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/api-check/autoload.php';

exit(new ApiCheck()->run(array_slice($argv, 1), (string) getcwd(), STDOUT, STDERR));
