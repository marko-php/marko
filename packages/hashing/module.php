<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Hashing\Config\HashConfig;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Hash\Argon2Hasher;
use Marko\Hashing\Hash\BcryptHasher;
use Marko\Hashing\HashManager;

return [
    'bindings' => [
        HasherInterface::class => function (ContainerInterface $container): HasherInterface {
            return $container->get(HashManager::class)->hasher();
        },
    ],
    'arguments' => [
        BcryptHasher::class => [
            'cost' => fn (ContainerInterface $container): int => $container->get(HashConfig::class)->getBcryptCost(),
        ],
        Argon2Hasher::class => [
            'memory' => fn (ContainerInterface $container): int => $container
                ->get(HashConfig::class)
                ->getArgon2Memory(),
            'time' => fn (ContainerInterface $container): int => $container->get(HashConfig::class)->getArgon2Time(),
            'threads' => fn (ContainerInterface $container): int => $container
                ->get(HashConfig::class)
                ->getArgon2Threads(),
        ],
    ],
];
