<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Forms\Config\FormsConfig;
use Marko\Forms\Exceptions\FormsException;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The values of the shipped config file, keyed the way the config repository holds them (flat dot keys).
 *
 * @return array<string, mixed>
 */
function shippedFormsValues(): array
{
    $configFile = require dirname(__DIR__, 2) . '/config/forms.php';

    return [
        'forms.never_flash' => $configFile['never_flash'],
        'forms.fallback_redirect' => $configFile['fallback_redirect'],
        'forms.csrf_expired.redirect' => $configFile['csrf_expired']['redirect'],
        'forms.csrf_expired.message' => $configFile['csrf_expired']['message'],
    ];
}

describe('FormsConfig', function (): void {
    it('hydrates FormsConfig from the shipped config file', function (): void {
        $configFile = require dirname(__DIR__, 2) . '/config/forms.php';

        $config = new ConfigHydrator(new FakeConfigRepository(shippedFormsValues()))->hydrate(FormsConfig::class);

        expect($config->neverFlash)->toBe($configFile['never_flash'])
            ->and($config->fallbackRedirect)->toBe($configFile['fallback_redirect'])
            ->and($config->redirectsExpiredCsrfToken)->toBe($configFile['csrf_expired']['redirect'])
            ->and($config->expiredCsrfTokenMessage)->toBe($configFile['csrf_expired']['message']);
    });

    it('names forms.never_flash when it is not a list of strings', function (array $neverFlash, string $key): void {
        $hydrator = new ConfigHydrator(new FakeConfigRepository([
            ...shippedFormsValues(),
            'forms.never_flash' => $neverFlash,
        ]));

        expect(fn (): FormsConfig => $hydrator->hydrate(FormsConfig::class))
            ->toThrow(ConfigException::class, $key);
    })->with([
        'keyed list' => [['secret' => 'password'], 'forms.never_flash'],
        'null entry' => [['password', null], 'forms.never_flash.1'],
    ]);

    it('rejects a blank never_flash entry when FormsConfig is built', function (string $field): void {
        $hydrator = new ConfigHydrator(new FakeConfigRepository([
            ...shippedFormsValues(),
            'forms.never_flash' => ['password', $field],
        ]));

        expect(fn (): FormsConfig => $hydrator->hydrate(FormsConfig::class))
            ->toThrow(FormsException::class, 'forms.never_flash must list field names');
    })->with(['empty' => '', 'blank' => '  ']);

    it(
        'rejects a fallback_redirect that is not a local path when FormsConfig is built',
        function (string $path): void {
            $hydrator = new ConfigHydrator(new FakeConfigRepository([
                ...shippedFormsValues(),
                'forms.fallback_redirect' => $path,
            ]));

            expect(fn (): FormsConfig => $hydrator->hydrate(FormsConfig::class))
                ->toThrow(FormsException::class, 'forms.fallback_redirect must be a path on this site');
        },
    )->with(['https://example.com', '//evil.example', '/\\evil.example', 'home', '']);
});
