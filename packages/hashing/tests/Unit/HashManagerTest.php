<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Hashing\Config\HashConfig;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Exceptions\HasherNotFoundException;
use Marko\Hashing\Factory\HasherFactory;
use Marko\Hashing\Hash\Argon2Hasher;
use Marko\Hashing\Hash\BcryptHasher;
use Marko\Hashing\HashManager;

function createHashManager(
    string $defaultHasher = 'bcrypt',
    int $bcryptCost = 4,
    int $argon2Memory = 1024,
    int $argon2Time = 1,
    int $argon2Threads = 1,
): HashManager {
    $configData = [
        'hashing.default' => $defaultHasher,
        'hashing.hashers.bcrypt.cost' => $bcryptCost,
        'hashing.hashers.argon2id.memory' => $argon2Memory,
        'hashing.hashers.argon2id.time' => $argon2Time,
        'hashing.hashers.argon2id.threads' => $argon2Threads,
    ];

    $configRepo = new readonly class ($configData) implements ConfigRepositoryInterface
    {
        public function __construct(
            private array $data,
        ) {}

        public function get(
            string $key,
            ?string $scope = null,
        ): mixed {
            if (!$this->has($key, $scope)) {
                throw new ConfigNotFoundException($key);
            }

            return $this->data[$key];
        }

        public function has(
            string $key,
            ?string $scope = null,
        ): bool {
            return isset($this->data[$key]);
        }

        public function getString(
            string $key,
            ?string $scope = null,
        ): string {
            return (string) $this->get($key, $scope);
        }

        public function getInt(
            string $key,
            ?string $scope = null,
        ): int {
            return (int) $this->get($key, $scope);
        }

        public function getBool(
            string $key,
            ?string $scope = null,
        ): bool {
            return (bool) $this->get($key, $scope);
        }

        public function getFloat(
            string $key,
            ?string $scope = null,
        ): float {
            return (float) $this->get($key, $scope);
        }

        public function getArray(
            string $key,
            ?string $scope = null,
        ): array {
            return (array) $this->get($key, $scope);
        }

        public function all(
            ?string $scope = null,
        ): array {
            return $this->data;
        }

        public function withScope(
            string $scope,
        ): ConfigRepositoryInterface {
            return $this;
        }
    };

    $hashConfig = new HashConfig($configRepo);
    $container = new Container();
    $container->instance(ConfigRepositoryInterface::class, $configRepo);

    foreach ((require dirname(__DIR__, 2) . '/module.php')['arguments'] as $class => $arguments) {
        $container->setArguments($class, $arguments);
    }

    $factory = new HasherFactory($container);

    return new HashManager($hashConfig, $factory);
}

it('hashes a password using default hasher', function () {
    $manager = createHashManager();

    $hash = $manager->hash('password');

    expect($hash)->toStartWith('$2y$');
});

it('verifies a password using default hasher', function () {
    $manager = createHashManager();

    $hash = $manager->hash('password');

    expect($manager->verify('password', $hash))->toBeTrue()
        ->and($manager->verify('wrong', $hash))->toBeFalse();
});

it('checks if rehash is needed using default hasher', function () {
    $manager = createHashManager();
    $hash = $manager->hash('password');

    $newManager = createHashManager(bcryptCost: 6);

    expect($newManager->needsRehash($hash))->toBeTrue();
});

it('returns default hasher when no name provided', function () {
    $manager = createHashManager();

    $hasher = $manager->hasher();

    expect($hasher)->toBeInstanceOf(BcryptHasher::class);
});

it('returns specific hasher by name', function () {
    $manager = createHashManager();

    $bcrypt = $manager->hasher('bcrypt');
    $argon2 = $manager->hasher('argon2id');

    expect($bcrypt)->toBeInstanceOf(BcryptHasher::class)
        ->and($argon2)->toBeInstanceOf(Argon2Hasher::class);
});

it('caches hasher instances', function () {
    $manager = createHashManager();

    $hasher1 = $manager->hasher('bcrypt');
    $hasher2 = $manager->hasher('bcrypt');

    expect($hasher1)->toBe($hasher2);
});

it('returns true when hasher exists', function () {
    $manager = createHashManager();

    expect($manager->has('bcrypt'))->toBeTrue()
        ->and($manager->has('argon2id'))->toBeTrue();
});

it('returns false when hasher does not exist', function () {
    $manager = createHashManager();

    expect($manager->has('md5'))->toBeFalse()
        ->and($manager->has('sha256'))->toBeFalse();
});

it('throws HasherNotFoundException for unknown hasher', function () {
    $manager = createHashManager();

    expect(fn () => $manager->hasher('unknown'))
        ->toThrow(HasherNotFoundException::class, "Hasher 'unknown' not found");
});

it('uses argon2id as default when configured', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');

    $hasher = $manager->hasher();

    expect($hasher)->toBeInstanceOf(Argon2Hasher::class)
        ->and($hasher)->toBeInstanceOf(HasherInterface::class);
});

it('hashes with argon2id when configured as default', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');

    $hash = $manager->hash('password');

    expect($hash)->toContain('argon2id');
});

it('can switch between hashers', function () {
    $manager = createHashManager();

    $bcryptHash = $manager->hasher('bcrypt')->hash('password');
    $argon2Hash = $manager->hasher('argon2id')->hash('password');

    expect($bcryptHash)->toStartWith('$2y$')
        ->and($argon2Hash)->toContain('argon2id');
});

it('can verify hashes created by specific hashers', function () {
    $manager = createHashManager();

    $bcryptHash = $manager->hasher('bcrypt')->hash('password');
    $argon2Hash = $manager->hasher('argon2id')->hash('password');

    expect($manager->hasher('bcrypt')->verify('password', $bcryptHash))->toBeTrue()
        ->and($manager->hasher('argon2id')->verify('password', $argon2Hash))->toBeTrue();
});

it('runs the bcrypt dummy verification when verifying a value bcrypt refuses', function () {
    $dummyChecks = new ArrayObject();
    $hashConfig = $this->createStub(HashConfig::class);
    $hashConfig->method('defaultHasher')->willReturn('bcrypt');
    $factory = new readonly class (new Container(), $dummyChecks) extends HasherFactory
    {
        public function __construct(
            ContainerInterface $container,
            private ArrayObject $dummyChecks,
        ) {
            parent::__construct($container);
        }

        public function make(
            string $name,
        ): HasherInterface {
            return new readonly class ($this->dummyChecks) extends BcryptHasher
            {
                public function __construct(
                    private ArrayObject $dummyChecks,
                ) {
                    parent::__construct(cost: 4);
                }

                protected function verifyDummy(
                    string $value,
                ): void {
                    $this->dummyChecks->append($value);

                    parent::verifyDummy($value);
                }
            };
        }
    };
    $manager = new HashManager($hashConfig, $factory);
    $hash = $manager->hash('secret');

    expect($manager->verify(str_repeat('a', 73), $hash))->toBeFalse()
        ->and($manager->verify("secret\0", $hash))->toBeFalse()
        ->and($dummyChecks->getArrayCopy())->toBe([str_repeat('a', 73), "secret\0"]);
});

it('rejects a value over 72 bytes against a bcrypt hash when the default is argon2id', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');
    $value = str_repeat('a', 72);
    $hash = password_hash($value, PASSWORD_BCRYPT, ['cost' => 4]);

    expect($manager->verify($value . 'EXTRA', $hash))->toBeFalse();
});

it('rejects a value with a NUL byte against a bcrypt hash when the default is argon2id', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');
    $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

    expect($manager->verify("secret\0tail", $hash))->toBeFalse();
});

it('applies the same rule to a hash with the $2a$ prefix', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');
    $value = str_repeat('a', 72);
    $hash = '$2a$' . substr(password_hash($value, PASSWORD_BCRYPT, ['cost' => 4]), 4);

    expect($manager->verify($value, $hash))->toBeTrue()
        ->and($manager->verify($value . 'EXTRA', $hash))->toBeFalse();
});

it('still verifies a normal value against an old bcrypt hash when the default is argon2id', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');
    $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

    expect($manager->verify('secret', $hash))->toBeTrue()
        ->and($manager->verify('wrong', $hash))->toBeFalse();
});

it('still verifies an argon2id hash when the default is bcrypt', function () {
    $manager = createHashManager();
    $hash = $manager->hasher('argon2id')->hash('secret');

    expect($manager->verify('secret', $hash))->toBeTrue()
        ->and($manager->verify('wrong', $hash))->toBeFalse();
});

it('still reports an old bcrypt hash as needing a rehash when the default is argon2id', function () {
    $manager = createHashManager(defaultHasher: 'argon2id');
    $hash = password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);

    expect($manager->needsRehash($hash))->toBeTrue();
});

it('verifies a value over 72 bytes against an argon2 hash when bcrypt is the default', function () {
    $manager = createHashManager();
    $value = str_repeat('a', 100);
    $hash = $manager->hasher('argon2id')->hash($value);

    expect($manager->verify($value, $hash))->toBeTrue()
        ->and($manager->verify($value . 'x', $hash))->toBeFalse();
})->skip(!defined('PASSWORD_ARGON2ID'), 'PHP has no Argon2');

it('still refuses a value over 72 bytes against a bcrypt hash', function (string $prefix) {
    $manager = createHashManager();
    $value = str_repeat('a', 72);
    $hash = $prefix . substr(password_hash($value, PASSWORD_BCRYPT, ['cost' => 4]), 4);

    expect($manager->verify($value, $hash))->toBeTrue()
        ->and($manager->verify($value . 'EXTRA', $hash))->toBeFalse()
        ->and($manager->verify("secret\0tail", $hash))->toBeFalse();
})->with(['$2a$', '$2b$', '$2x$', '$2y$']);
