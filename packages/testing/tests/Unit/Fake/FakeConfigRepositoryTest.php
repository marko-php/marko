<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Testing\Fake\FakeConfigRepository;

it('applies the ConfigRepository boolean rules in getBool', function () {
    $config = new FakeConfigRepository(['flag.off' => 'off', 'flag.yes' => 'yes', 'flag.typo' => 'ture']);

    expect($config->getBool('flag.off'))->toBeFalse()
        ->and($config->getBool('flag.yes'))->toBeTrue()
        ->and(fn () => $config->getBool('flag.typo'))
        ->toThrow(ConfigException::class, 'Configuration key "flag.typo" is not a boolean');
});

it('applies the ConfigRepository integer rules in getInt', function () {
    $config = new FakeConfigRepository(['port' => '8080', 'ratio' => '1.5', 'size' => 2.0]);

    expect($config->getInt('port'))->toBe(8080)
        ->and(fn () => $config->getInt('ratio'))
        ->toThrow(ConfigException::class, 'Configuration key "ratio" is not an integer')
        ->and(fn () => $config->getInt('size'))
        ->toThrow(ConfigException::class, 'Configuration key "size" is not an integer');
});

it('applies the ConfigRepository string rules in getString', function () {
    $config = new FakeConfigRepository(['name' => null, 'tags' => ['php'], 'port' => 42]);

    expect($config->getString('port'))->toBe('42')
        ->and(fn () => $config->getString('name'))
        ->toThrow(ConfigException::class, 'Configuration key "name" is not a string')
        ->and(fn () => $config->getString('tags'))
        ->toThrow(ConfigException::class, 'Configuration key "tags" is not a string');
});

it('applies the ConfigRepository float rules in getFloat', function () {
    $config = new FakeConfigRepository(['rate' => '1.5', 'missing' => null, 'word' => 'abc']);

    expect($config->getFloat('rate'))->toBe(1.5)
        ->and(fn () => $config->getFloat('missing'))
        ->toThrow(ConfigException::class, 'Configuration key "missing" is not a float')
        ->and(fn () => $config->getFloat('word'))
        ->toThrow(ConfigException::class, 'Configuration key "word" is not a float');
});

it('applies the ConfigRepository array rules in getArray', function () {
    $config = new FakeConfigRepository(['tags' => ['php', 'marko'], 'missing' => null, 'word' => 'php']);

    expect($config->getArray('tags'))->toBe(['php', 'marko'])
        ->and(fn () => $config->getArray('missing'))
        ->toThrow(ConfigException::class, 'Configuration key "missing" is not an array')
        ->and(fn () => $config->getArray('word'))
        ->toThrow(ConfigException::class, 'Configuration key "word" is not an array');
});

it('implements ConfigRepositoryInterface', function () {
    $config = new FakeConfigRepository();

    expect($config)->toBeInstanceOf(ConfigRepositoryInterface::class);
});

it('stores and retrieves values using dot notation', function () {
    $config = new FakeConfigRepository([
        'auth.defaults.guard' => 'web',
        'auth.guards.web.driver' => 'session',
    ]);

    expect($config->get('auth.defaults.guard'))->toBe('web')
        ->and($config->get('auth.guards.web.driver'))->toBe('session');
});

it('checks if key exists with has()', function () {
    $config = new FakeConfigRepository([
        'app.name' => 'Marko',
    ]);

    expect($config->has('app.name'))->toBeTrue()
        ->and($config->has('app.missing'))->toBeFalse();
});

it('throws ConfigNotFoundException for missing keys', function () {
    $config = new FakeConfigRepository();

    $config->get('missing.key');
})->throws(ConfigNotFoundException::class);

it('returns typed values via getString, getInt, getBool, getFloat, getArray', function () {
    $config = new FakeConfigRepository([
        'app.name' => 'Marko',
        'app.port' => 8080,
        'app.debug' => true,
        'app.version' => 1.5,
        'app.tags' => ['php', 'framework'],
    ]);

    expect($config->getString('app.name'))->toBe('Marko')
        ->and($config->getInt('app.port'))->toBe(8080)
        ->and($config->getBool('app.debug'))->toBeTrue()
        ->and($config->getFloat('app.version'))->toBe(1.5)
        ->and($config->getArray('app.tags'))->toBe(['php', 'framework']);
});

it('supports scoped config access', function () {
    $config = new FakeConfigRepository([
        'scopes.eu.app.name' => 'Marko EU',
        'default.app.name' => 'Marko Default',
        'app.name' => 'Marko',
    ]);

    // Scope-specific key takes priority
    expect($config->get('app.name', 'eu'))->toBe('Marko EU')
        // Default scope key used when scope-specific not found
        ->and($config->get('app.name', 'us'))->toBe('Marko Default')
        // Global key used when neither scope nor default found
        ->and($config->get('app.name'))->toBe('Marko');
});

it('returns all config values', function () {
    $values = [
        'app.name' => 'Marko',
        'app.debug' => false,
    ];
    $config = new FakeConfigRepository($values);

    expect($config->all())->toBe($values);
});

it('creates scoped instance via withScope', function () {
    $config = new FakeConfigRepository([
        'scopes.eu.app.name' => 'Marko EU',
        'default.app.name' => 'Marko Default',
        'app.name' => 'Marko',
    ]);

    $scoped = $config->withScope('eu');

    // Scoped instance auto-applies the scope for all lookups
    expect($scoped->get('app.name'))->toBe('Marko EU')
        ->and($scoped)->toBeInstanceOf(ConfigRepositoryInterface::class)
        ->and($scoped)->not->toBe($config);
});

it('accepts initial config values via constructor', function () {
    $config = new FakeConfigRepository([
        'auth.defaults.guard' => 'web',
        'auth.guards.web.driver' => 'session',
        'auth.guards.web.provider' => 'users',
        'auth.session_key' => 'auth_user_id',
    ]);

    expect($config->get('auth.defaults.guard'))->toBe('web')
        ->and($config->get('auth.guards.web.driver'))->toBe('session')
        ->and($config->get('auth.guards.web.provider'))->toBe('users')
        ->and($config->get('auth.session_key'))->toBe('auth_user_id');
});

it('supports setting values after construction', function () {
    $config = new FakeConfigRepository();

    $config->set('app.name', 'Marko');
    $config->set('app.debug', true);

    expect($config->get('app.name'))->toBe('Marko')
        ->and($config->get('app.debug'))->toBeTrue()
        ->and($config->has('app.name'))->toBeTrue();
});
