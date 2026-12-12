<?php

declare(strict_types=1);

namespace Marko\Hashing\Factory;

use Marko\Core\Container\ContainerInterface;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Exceptions\HasherNotFoundException;
use Marko\Hashing\Hash\Argon2Hasher;
use Marko\Hashing\Hash\BcryptHasher;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

readonly class HasherFactory
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * @throws HasherNotFoundException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function make(
        string $name,
    ): HasherInterface {
        return match ($name) {
            'bcrypt' => $this->container->get(BcryptHasher::class),
            'argon2id' => $this->container->get(Argon2Hasher::class),
            default => throw HasherNotFoundException::forName($name),
        };
    }
}
