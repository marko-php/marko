<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Encryption\Exceptions\DecryptionException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Encryption\SecureStorage;

return new PackageCase(
    with: ['encryption-openssl'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        ...packageAppModule('PackageApps\\Encryption\\'),
        'app/package-app/src/SecureStorage.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Encryption;

            use Marko\Encryption\Contracts\EncryptorInterface;

            readonly class SecureStorage
            {
                public function __construct(
                    private EncryptorInterface $encryptor,
                ) {}

                public function store(
                    string $sensitiveData,
                    string $aad,
                ): string {
                    return $this->encryptor->encrypt($sensitiveData, $aad);
                }

                public function retrieve(
                    string $encrypted,
                    string $aad,
                ): string {
                    return $this->encryptor->decrypt($encrypted, $aad);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $storage = $app->container->get(SecureStorage::class);
        $stored = $storage->store('card 4242', 'users.card');

        expect($stored)->not->toContain('card 4242')
            ->and($storage->retrieve($stored, 'users.card'))->toBe('card 4242')
            ->and(fn () => $storage->retrieve($stored, 'users.other'))->toThrow(DecryptionException::class);
    },
);
