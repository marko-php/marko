<?php

declare(strict_types=1);

namespace Marko\Encryption\Contracts;

use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\Exceptions\NoDriverException;
use Random\RandomException;
use SensitiveParameter;

interface EncryptionKeyGeneratorInterface
{
    /**
     * Generate a new key in the form `encryption.key` takes.
     *
     * @throws EncryptionException|NoDriverException|RandomException
     */
    public function generate(): string;

    /**
     * Whether the configured cipher can use the key.
     *
     * @throws EncryptionException|NoDriverException
     */
    public function accepts(#[SensitiveParameter] string $key): bool;
}
