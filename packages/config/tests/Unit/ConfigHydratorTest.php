<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigRepository;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Config\Tests\Fixtures\DefaultedSection;
use Marko\Config\Tests\Fixtures\KeyedSection;
use Marko\Config\Tests\Fixtures\NullableSection;
use Marko\Config\Tests\Fixtures\ScalarSection;
use Marko\Config\Tests\Fixtures\SmtpSection;
use Marko\Config\Tests\Fixtures\StoreSection;
use Marko\Core\Container\Container;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates scalar and array parameters from snake_case keys of the section', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'cors.name' => 'api',
        'cors.port' => 8080,
        'cors.ratio' => 1.5,
        'cors.enabled' => true,
        'cors.allowed_origins' => ['https://a.test', 'https://b.test'],
        'cors.ipv6_prefix' => 'fe80::',
    ]));

    $section = $hydrator->hydrate(ScalarSection::class);

    expect($section)->toBeInstanceOf(ScalarSection::class)
        ->and($section->name)->toBe('api')
        ->and($section->port)->toBe(8080)
        ->and($section->ratio)->toBe(1.5)
        ->and($section->enabled)->toBeTrue()
        ->and($section->allowedOrigins)->toBe(['https://a.test', 'https://b.test'])
        ->and($section->ipv6Prefix)->toBe('fe80::');
});

it('reads the key that ConfigKey names, dots included', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'session.cookie.same_site' => 'lax',
        'session.driver' => 'file',
    ]));

    $section = $hydrator->hydrate(KeyedSection::class);

    expect($section->sameSite)->toBe('lax')
        ->and($section->driver)->toBe('file');
});

it(
    'converts string values as the typed getters do and names the dotted key and both types for a wrong one',
    function (): void {
        $values = [
            'cors.name' => 42,
            'cors.port' => '8080',
            'cors.ratio' => '1.5',
            'cors.enabled' => 'yes',
            'cors.allowed_origins' => ['https://a.test'],
            'cors.ipv6_prefix' => 'fe80::',
        ];

        $section = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(ScalarSection::class);

        expect($section->name)->toBe('42')
            ->and($section->port)->toBe(8080)
            ->and($section->ratio)->toBe(1.5)
            ->and($section->enabled)->toBeTrue();

        $wrong = new ConfigHydrator(new FakeConfigRepository([...$values, 'cors.port' => 'abc']));

        expect(fn () => $wrong->hydrate(ScalarSection::class))->toThrow(
            function (ConfigException $exception): void {
                expect($exception->getMessage())->toContain('cors.port')
                    ->and($exception->getContext())->toContain('integer')
                    ->toContain('string');
            },
        );
    },
);

it('uses the constructor default only when the key is missing', function (): void {
    $missing = new ConfigHydrator(new FakeConfigRepository(['cache.driver' => 'file']))
        ->hydrate(DefaultedSection::class);
    $present = new ConfigHydrator(new FakeConfigRepository([
        'cache.driver' => 'redis',
        'cache.retries' => 0,
        'cache.prefix' => '',
    ]))->hydrate(DefaultedSection::class);

    expect($missing->retries)->toBe(3)
        ->and($missing->prefix)->toBe('app')
        ->and($present->driver)->toBe('redis')
        ->and($present->retries)->toBe(0)
        ->and($present->prefix)->toBe('');
});

it('passes null to a nullable parameter and rejects it for any other type', function (): void {
    $section = new ConfigHydrator(new FakeConfigRepository([
        'mailer.secret' => null,
        'mailer.limit' => null,
        'mailer.label' => 'main',
    ]))->hydrate(NullableSection::class);

    expect($section->secret)->toBeNull()
        ->and($section->limit)->toBeNull()
        ->and($section->label)->toBe('main');

    $rejecting = new ConfigHydrator(new FakeConfigRepository([
        'mailer.secret' => null,
        'mailer.limit' => null,
        'mailer.label' => null,
    ]));

    expect(fn () => $rejecting->hydrate(NullableSection::class))->toThrow(
        function (ConfigException $exception): void {
            expect($exception->getMessage())->toContain('mailer.label')
                ->and($exception->getContext())->toContain('null');
        },
    );
});

it('throws for a missing required key and names the dotted key, the parameter and the class', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'mailer.limit' => 10,
        'mailer.label' => 'main',
    ]));

    expect(fn () => $hydrator->hydrate(NullableSection::class))->toThrow(
        function (ConfigNotFoundException $exception): void {
            expect($exception->getKey())->toBe('mailer.secret')
                ->and($exception->getMessage())->toContain('mailer.secret')
                ->and($exception->getContext())->toContain('$secret')
                ->toContain(NullableSection::class);
        },
    );
});

it('says section objects are not scoped when the key exists only under default', function (): void {
    $hydrator = new ConfigHydrator(new ConfigRepository([
        'store' => ['default' => ['currency' => 'EUR']],
        'mail' => ['default' => ['smtp' => ['host' => 'mail.test']]],
    ]));

    expect(fn () => $hydrator->hydrate(StoreSection::class))->toThrow(
        function (ConfigException $exception): void {
            expect($exception)->not->toBeInstanceOf(ConfigNotFoundException::class)
                ->and($exception->getMessage())->toContain('store.currency')
                ->toContain('store.default.currency')
                ->and($exception->getSuggestion())->toContain('not scoped')
                ->toContain('ConfigRepositoryInterface');
        },
    )
        ->and(fn () => $hydrator->hydrate(SmtpSection::class))->toThrow(
            function (ConfigException $exception): void {
                expect($exception->getMessage())->toContain('mail.smtp.host')
                    ->toContain('mail.default.smtp.host');
            },
        );
});

it('is built by the container from the bound config repository and shared', function (): void {
    $container = new Container();
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'session.cookie.same_site' => 'strict',
        'session.driver' => 'database',
    ]));

    $section = $container->get(KeyedSection::class);

    expect($section)->toBeInstanceOf(KeyedSection::class)
        ->and($section->sameSite)->toBe('strict')
        ->and($section->driver)->toBe('database')
        ->and($container->get(KeyedSection::class))->toBe($section);
});
