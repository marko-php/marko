<?php

declare(strict_types=1);

use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\FallbackKeyGenerator;

return [
    'bindings' => [],
    'fallbacks' => [
        EncryptionKeyGeneratorInterface::class => FallbackKeyGenerator::class,
    ],
];
