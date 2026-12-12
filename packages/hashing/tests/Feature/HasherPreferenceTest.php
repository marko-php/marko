<?php

declare(strict_types=1);

namespace Marko\Hashing\Tests\Feature\HasherPreference;

use Marko\Core\Application;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\HashManager;

/**
 * Build a project whose app module replaces BcryptHasher and Argon2Hasher with empty
 * subclasses, with config values that differ from every default.
 *
 * @return array{base: string, namespace: string}
 */
function hasherPreferenceProject(
    string $defaultHasher,
): array {
    $base = createIntegrationProject([
        'core',
        'config',
        'hashing',
    ]);
    $namespace = 'HasherPref' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/app/shop/src");

    file_put_contents(
        "$base/config/hashing.php",
        <<<PHP
            <?php

            return [
                'default' => '$defaultHasher',
                'hashers' => [
                    'bcrypt' => ['cost' => 5],
                    'argon2id' => ['memory' => 1024, 'time' => 1, 'threads' => 1],
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/hashing' => '*'],
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<'PHP'
            <?php

            declare(strict_types=1);

            return [];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/ReplacementBcryptHasher.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Core\\Attributes\\Preference;
            use Marko\\Hashing\\Hash\\BcryptHasher;

            #[Preference(replaces: BcryptHasher::class)]
            readonly class ReplacementBcryptHasher extends BcryptHasher {}
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/ReplacementArgon2Hasher.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Core\\Attributes\\Preference;
            use Marko\\Hashing\\Hash\\Argon2Hasher;

            #[Preference(replaces: Argon2Hasher::class)]
            readonly class ReplacementArgon2Hasher extends Argon2Hasher {}
            PHP,
    );

    return ['base' => $base, 'namespace' => $namespace];
}

describe('hasher preferences', function (): void {
    beforeEach(function (): void {
        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            removeIntegrationProject($this->base);
        }
    });

    it('uses the Preference of BcryptHasher through the hash manager', function (): void {
        ['base' => $this->base, 'namespace' => $namespace] = hasherPreferenceProject('bcrypt');
        $this->app = Application::boot($this->base);

        $hasher = $this->app->container->get(HashManager::class)->hasher('bcrypt');

        expect($hasher::class)->toBe("$namespace\\ReplacementBcryptHasher");
    });

    it('uses the Preference of Argon2Hasher through the hash manager', function (): void {
        ['base' => $this->base, 'namespace' => $namespace] = hasherPreferenceProject('argon2id');
        $this->app = Application::boot($this->base);

        $hasher = $this->app->container->get(HashManager::class)->hasher('argon2id');

        expect($hasher::class)->toBe("$namespace\\ReplacementArgon2Hasher")
            ->and($hasher->hash('secret'))->toContain('m=1024,t=1,p=1');
    });

    it('uses the replacement for HasherInterface', function (string $defaultHasher, string $replacement): void {
        ['base' => $this->base, 'namespace' => $namespace] = hasherPreferenceProject($defaultHasher);
        $this->app = Application::boot($this->base);

        $hasher = $this->app->container->get(HasherInterface::class);

        expect($hasher::class)->toBe("$namespace\\$replacement");
    })->with([
        'bcrypt default' => ['bcrypt', 'ReplacementBcryptHasher'],
        'argon2id default' => ['argon2id', 'ReplacementArgon2Hasher'],
    ]);

    it('passes the configured cost to a replaced BcryptHasher', function (): void {
        ['base' => $this->base, 'namespace' => $namespace] = hasherPreferenceProject('bcrypt');
        $this->app = Application::boot($this->base);
        $hashManager = $this->app->container->get(HashManager::class);

        $hasher = $hashManager->hasher('bcrypt');
        $hash = $hasher->hash('secret');

        expect($hasher::class)->toBe("$namespace\\ReplacementBcryptHasher")
            ->and($hash)->toStartWith('$2y$05$')
            ->and($hashManager->verify('secret', $hash))->toBeTrue();
    });
});
