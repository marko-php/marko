<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Media\Config\MediaConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The values of the shipped config file, keyed the way the config repository holds them.
 *
 * @return array<string, mixed>
 */
function shippedMediaValues(): array
{
    $configFile = require dirname(__DIR__, 2) . '/config/media.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        $values["media.$key"] = $value;
    }

    return $values;
}

describe('MediaConfig', function (): void {
    it('hydrates MediaConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/media.php';

        $config = new ConfigHydrator(new FakeConfigRepository(shippedMediaValues()))->hydrate(MediaConfig::class);

        expect($config->disk)->toBe($configFile['disk'])
            ->and($config->maxFileSize)->toBe($configFile['max_file_size'])
            ->and($config->allowedMimeTypes)->toBe($configFile['allowed_mime_types'])
            ->and($config->allowedExtensions)->toBe($configFile['allowed_extensions'])
            ->and($config->mimeExtensionMap)->toBe($configFile['mime_extension_map']);
    });

    it('names the media list that is not a list', function (string $key): void {
        $hydrate = fn (): MediaConfig => new ConfigHydrator(new FakeConfigRepository([
            ...shippedMediaValues(),
            $key => ['first' => 'image/png'],
        ]))->hydrate(MediaConfig::class);

        expect($hydrate)->toThrow(ConfigSectionException::class, $key);
    })->with([
        'media.allowed_mime_types',
        'media.allowed_extensions',
    ]);
});
