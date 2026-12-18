<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Session\Config\SessionConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The values of the shipped config file, keyed the way the config repository holds them (flat dot keys).
 *
 * @return array<string, mixed>
 */
function shippedSessionValues(): array
{
    $configFile = require dirname(__DIR__, 3) . '/config/session.php';
    $values = [];

    foreach ($configFile as $key => $value) {
        if ($key === 'cookie') {
            foreach ($value as $cookieKey => $cookieValue) {
                $values["session.cookie.$cookieKey"] = $cookieValue;
            }

            continue;
        }

        $values["session.$key"] = $value;
    }

    return $values;
}

describe('SessionConfig', function (): void {
    it('hydrates SessionConfig from a section without a driver', function (): void {
        $configFile = require dirname(__DIR__, 3) . '/config/session.php';
        $cookie = $configFile['cookie'];

        $config = new ConfigHydrator(new FakeConfigRepository(shippedSessionValues()))->hydrate(SessionConfig::class);

        expect($config->expireOnClose)->toBe($configFile['expire_on_close'])
            ->and($config->path)->toBe($configFile['path'])
            ->and($config->cookieName)->toBe($cookie['name'])
            ->and($config->cookiePath)->toBe($cookie['path'])
            ->and($config->cookieSecure)->toBe($cookie['secure'])
            ->and($config->cookieHttpOnly)->toBe($cookie['httponly'])
            ->and($config->cookieSameSite)->toBe($cookie['samesite'])
            ->and($config->gcProbability)->toBe($configFile['gc_probability'])
            ->and($config->gcDivisor)->toBe($configFile['gc_divisor']);
    });

    it('ignores a leftover driver key', function (): void {
        $config = new ConfigHydrator(new FakeConfigRepository([
            ...shippedSessionValues(),
            'session.driver' => 'file',
        ]))->hydrate(SessionConfig::class);

        expect($config)->toBeInstanceOf(SessionConfig::class)
            ->and(property_exists($config, 'driver'))->toBeFalse()
            ->and($config->cookieName)->toBe('marko_session');
    });

    it('hydrates the session lifetime in minutes and names session.lifetime when it is negative', function (): void {
        $hydrate = fn (int $minutes): SessionConfig => new ConfigHydrator(new FakeConfigRepository([
            ...shippedSessionValues(),
            'session.lifetime' => $minutes,
        ]))->hydrate(SessionConfig::class);

        expect(Durations::toSeconds($hydrate(120)->lifetime))->toBe(7200)
            ->and(Durations::toSeconds($hydrate(0)->lifetime))->toBe(0)
            ->and(fn () => $hydrate(-1))->toThrow(InvalidDurationException::class, 'session.lifetime');
    });

    it('holds null for an empty session cookie domain', function (): void {
        $hydrate = fn (string $domain): SessionConfig => new ConfigHydrator(new FakeConfigRepository([
            ...shippedSessionValues(),
            'session.cookie.domain' => $domain,
        ]))->hydrate(SessionConfig::class);

        expect($hydrate('')->cookieDomain)->toBeNull()
            ->and($hydrate('example.com')->cookieDomain)->toBe('example.com');
    });
});
