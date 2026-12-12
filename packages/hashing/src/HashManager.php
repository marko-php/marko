<?php

declare(strict_types=1);

namespace Marko\Hashing;

use Marko\Hashing\Config\HashConfig;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Exceptions\HasherNotFoundException;
use Marko\Hashing\Factory\HasherFactory;
use SensitiveParameter;

class HashManager
{
    /** @var array<string, HasherInterface> */
    private array $hashers = [];

    public function __construct(
        private readonly HashConfig $config,
        private readonly HasherFactory $factory,
    ) {}

    /**
     * @throws HasherNotFoundException
     */
    public function hash(
        #[SensitiveParameter] string $value,
    ): string {
        return $this->hasher()->hash($value);
    }

    /**
     * A bcrypt hash always goes to the bcrypt hasher, even when the default is another algorithm,
     * because only that hasher rejects values bcrypt cannot check in full (over 72 bytes or a NUL byte).
     *
     * @throws HasherNotFoundException
     */
    public function verify(
        #[SensitiveParameter] string $value,
        string $hash,
    ): bool {
        $hasher = str_starts_with($hash, '$2') ? $this->hasher('bcrypt') : $this->hasher();

        return $hasher->verify($value, $hash);
    }

    /**
     * @throws HasherNotFoundException
     */
    public function needsRehash(
        string $hash,
    ): bool {
        return $this->hasher()->needsRehash($hash);
    }

    /**
     * @throws HasherNotFoundException
     */
    public function hasher(
        ?string $name = null,
    ): HasherInterface {
        $name ??= $this->config->defaultHasher();

        if (!isset($this->hashers[$name])) {
            $this->hashers[$name] = $this->factory->make($name);
        }

        return $this->hashers[$name];
    }

    public function has(
        string $name,
    ): bool {
        try {
            $this->hasher($name);

            return true;
        } catch (HasherNotFoundException) {
            return false;
        }
    }
}
