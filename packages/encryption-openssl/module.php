<?php

declare(strict_types=1);

use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Encryption\OpenSsl\OpenSslEncryptor;
use Marko\Encryption\OpenSsl\OpenSslKeyGenerator;

return [
    'bindings' => [
        EncryptorInterface::class => OpenSslEncryptor::class,
        EncryptionKeyGeneratorInterface::class => OpenSslKeyGenerator::class,
    ],
];
