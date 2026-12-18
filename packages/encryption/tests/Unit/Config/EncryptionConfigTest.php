<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Testing\Fake\FakeConfigRepository;

describe('EncryptionConfig', function (): void {
    it('hydrates EncryptionConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 3) . '/config/encryption.php';
        $values = [];

        foreach ($configFile as $key => $value) {
            $values["encryption.$key"] = $value;
        }

        $config = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(EncryptionConfig::class);

        expect($config->key)->toBe($configFile['key'])
            ->and($config->cipher)->toBe($configFile['cipher'])
            ->and($config->previousKeys)->toBe($configFile['previous_keys'])
            ->and($config->aadFallback)->toBe($configFile['aad_fallback']);
    });

    it(
        'names an entry of encryption.previous_keys that cannot be a string without showing a key',
        function (): void {
            $keyText = base64_encode(str_repeat('k', 32));
            $failures = [];

            foreach ([
                'an array entry' => [[$keyText]],
                'a keyed list' => ['current' => $keyText],
            ] as $label => $previousKeys) {
                $hydrator = new ConfigHydrator(new FakeConfigRepository([
                    'encryption.key' => $keyText,
                    'encryption.cipher' => 'aes-256-gcm',
                    'encryption.previous_keys' => $previousKeys,
                    'encryption.aad_fallback' => true,
                ]));

                try {
                    $hydrator->hydrate(EncryptionConfig::class);
                } catch (ConfigException $exception) {
                    $failures[$label] = $exception->getMessage() . $exception->getContext() . $exception->getSuggestion();
                }
            }

            expect($failures)->toHaveKeys(['an array entry', 'a keyed list'])
                ->and($failures['an array entry'])->toContain('encryption.previous_keys.0')
                ->and($failures['a keyed list'])->toContain('encryption.previous_keys')
                ->and(implode($failures))->not->toContain($keyText);
        },
    );

    it('config file contains all required keys with defaults', function (): void {
        $configFile = require dirname(__DIR__, 3) . '/config/encryption.php';

        expect($configFile)->toHaveKey('key')
            ->and($configFile)->toHaveKey('cipher')
            ->and($configFile['previous_keys'])->toBe([])
            ->and($configFile['aad_fallback'])->toBeTrue();
    });
});
