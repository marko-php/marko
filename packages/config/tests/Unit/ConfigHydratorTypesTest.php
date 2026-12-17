<?php

declare(strict_types=1);

use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigRepository;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Config\Tests\Fixtures\ChainRootSection;
use Marko\Config\Tests\Fixtures\DefaultedLimitsSection;
use Marko\Config\Tests\Fixtures\DurationSection;
use Marko\Config\Tests\Fixtures\EnumSection;
use Marko\Config\Tests\Fixtures\Level;
use Marko\Config\Tests\Fixtures\ListSection;
use Marko\Config\Tests\Fixtures\LoopNode;
use Marko\Config\Tests\Fixtures\LoopRootSection;
use Marko\Config\Tests\Fixtures\MediaSection;
use Marko\Config\Tests\Fixtures\MinutesSection;
use Marko\Config\Tests\Fixtures\Mode;
use Marko\Config\Tests\Fixtures\OptionalLimitsSection;
use Marko\Config\Tests\Fixtures\OptionalLoopNode;
use Marko\Config\Tests\Fixtures\OuterSection;
use Marko\Config\Tests\Fixtures\PingNode;
use Marko\Config\Tests\Fixtures\PongNode;
use Marko\Config\Tests\Fixtures\RingRootSection;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Testing\Fake\FakeConfigRepository;

it('hydrates string-backed and int-backed enums from their backing values', function (): void {
    $section = new ConfigHydrator(new FakeConfigRepository([
        'engine.mode' => 'safe',
        'engine.level' => '5',
    ]))->hydrate(EnumSection::class);

    expect($section->mode)->toBe(Mode::Safe)
        ->and($section->level)->toBe(Level::High);
});

it('throws for an unknown enum value and lists the allowed ones', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([
        'engine.mode' => 'turbo',
        'engine.level' => 5,
    ]));

    expect(fn () => $hydrator->hydrate(EnumSection::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain('engine.mode')
                ->toContain(Mode::class)
                ->not->toContain('turbo')
                ->and($exception->getContext())->toContain('fast')
                ->toContain('safe');
        },
    );

    $instance = new ConfigHydrator(new FakeConfigRepository([
        'engine.mode' => Mode::Safe,
        'engine.level' => 5,
    ]));

    expect(fn () => $instance->hydrate(EnumSection::class))->toThrow(ConfigException::class);
});

it('hydrates a Duration from whole seconds and names the dotted key of a negative one', function (): void {
    $section = new ConfigHydrator(new FakeConfigRepository(['cache.ttl' => '90']))
        ->hydrate(DurationSection::class);

    expect($section->ttl->seconds)->toBe(90);

    $negative = new ConfigHydrator(new FakeConfigRepository(['cache.ttl' => -1]));

    expect(fn () => $negative->hydrate(DurationSection::class))->toThrow(
        function (InvalidDurationException $exception): void {
            expect($exception->getMessage())->toContain('cache.ttl');
        },
    );
});

it('hydrates a Duration from minutes when ConfigKey says so', function (): void {
    $section = new ConfigHydrator(new FakeConfigRepository([
        'cache.ttl' => 5,
        'cache.lock.timeout' => '2',
    ]))->hydrate(MinutesSection::class);

    expect($section->ttl->seconds)->toBe(300)
        ->and($section->lockTimeout->seconds)->toBe(120);
});

it('converts every entry of a ListOf list and names the entry that has the wrong type', function (): void {
    $values = [
        'cors.paths' => ['/api', 42],
        'cors.ports' => ['80', 8080],
        'cors.modes' => ['safe', 'fast'],
    ];

    $section = new ConfigHydrator(new FakeConfigRepository($values))->hydrate(ListSection::class);

    expect($section->paths)->toBe(['/api', '42'])
        ->and($section->ports)->toBe([80, 8080])
        ->and($section->modes)->toBe([Mode::Safe, Mode::Fast]);

    $wrong = new ConfigHydrator(new FakeConfigRepository([...$values, 'cors.ports' => [80, 'abc']]));

    expect(fn () => $wrong->hydrate(ListSection::class))->toThrow(
        function (ConfigException $exception): void {
            expect($exception->getMessage())->toContain('cors.ports.1');
        },
    );

    $unknown = new ConfigHydrator(new FakeConfigRepository([...$values, 'cors.modes' => ['safe', 'turbo']]));

    expect(fn () => $unknown->hydrate(ListSection::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain('cors.modes.1');
        },
    );
});

it('rejects a keyed array for a ListOf parameter', function (): void {
    $values = [
        'cors.paths' => ['/api'],
        'cors.ports' => [80],
        'cors.modes' => ['safe'],
    ];

    foreach ([['a' => '/api'], [0 => '/api', 2 => '/web']] as $paths) {
        $hydrator = new ConfigHydrator(new FakeConfigRepository([...$values, 'cors.paths' => $paths]));

        expect(fn () => $hydrator->hydrate(ListSection::class))->toThrow(
            function (ConfigSectionException $exception): void {
                expect($exception->getMessage())->toContain('cors.paths')
                    ->and($exception->getSuggestion())->toContain('array_values()');
            },
        );
    }
});

it('hydrates a nested section and names the full key when one is missing below it', function (): void {
    $flat = new ConfigHydrator(new FakeConfigRepository([
        'media.driver' => 'gd',
        'media.limits.max_width' => 1920,
        'media.limits.max_height' => '1080',
    ]))->hydrate(MediaSection::class);

    $nested = new ConfigHydrator(new ConfigRepository([
        'media' => ['driver' => 'gd', 'limits' => ['max_width' => 800, 'max_height' => 600]],
    ]))->hydrate(MediaSection::class);

    expect($flat->limits->maxWidth)->toBe(1920)
        ->and($flat->limits->maxHeight)->toBe(1080)
        ->and($nested->limits->maxWidth)->toBe(800)
        ->and($nested->limits->maxHeight)->toBe(600);

    $missing = new ConfigHydrator(new ConfigRepository([
        'media' => ['driver' => 'gd', 'limits' => ['max_width' => 800]],
    ]));

    expect(fn () => $missing->hydrate(MediaSection::class))->toThrow(
        function (ConfigNotFoundException $exception): void {
            expect($exception->getKey())->toBe('media.limits.max_height');
        },
    );

    $scalar = new ConfigHydrator(new ConfigRepository(['media' => ['driver' => 'gd', 'limits' => 5]]));

    expect(fn () => $scalar->hydrate(MediaSection::class))->toThrow(
        function (ConfigException $exception): void {
            expect($exception->getMessage())->toContain('media.limits');
        },
    );

    $null = new ConfigHydrator(new ConfigRepository(['media' => ['limits' => null]]))
        ->hydrate(OptionalLimitsSection::class);

    expect($null->limits)->toBeNull();
});

it('uses the default of a nested parameter when nothing is configured for it', function (): void {
    $section = new ConfigHydrator(new ConfigRepository(['media' => ['driver' => 'gd']]))
        ->hydrate(DefaultedLimitsSection::class);

    expect($section->limits->maxWidth)->toBe(640)
        ->and($section->limits->maxHeight)->toBe(480);
});

it('reads a nested section from flat dot keys instead of using the default', function (): void {
    $flat = new ConfigHydrator(new FakeConfigRepository([
        'media.driver' => 'gd',
        'media.limits.max_width' => 5,
        'media.limits.max_height' => 7,
    ]))->hydrate(DefaultedLimitsSection::class);

    expect($flat->limits->maxWidth)->toBe(5)
        ->and($flat->limits->maxHeight)->toBe(7);

    $deep = new ConfigHydrator(new FakeConfigRepository(['outer.inner.leaf.depth' => 9]))
        ->hydrate(OuterSection::class);

    expect($deep->inner->leaf->depth)->toBe(9);

    $untouched = new ConfigHydrator(new FakeConfigRepository([]))->hydrate(OuterSection::class);

    expect($untouched->inner->leaf->depth)->toBe(0);
});

it('refuses a nested section that contains itself', function (): void {
    $direct = new ConfigHydrator(new FakeConfigRepository([
        'tree.name' => 'oak',
        'tree.node.label' => 'trunk',
    ]));

    expect(fn () => $direct->hydrate(LoopRootSection::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(
                LoopRootSection::class . ' -> ' . LoopNode::class . ' -> ' . LoopNode::class,
            );
        },
    );

    $indirect = new ConfigHydrator(new FakeConfigRepository([
        'ring.ping.label' => 'a',
        'ring.ping.pong.label' => 'b',
    ]));

    expect(fn () => $indirect->hydrate(RingRootSection::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(
                implode(' -> ', [RingRootSection::class, PingNode::class, PongNode::class, PingNode::class]),
            );
        },
    );

    $defaulted = new ConfigHydrator(new FakeConfigRepository([]));

    expect(fn () => $defaulted->hydrate(ChainRootSection::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(
                implode(' -> ', [ChainRootSection::class, OptionalLoopNode::class, OptionalLoopNode::class]),
            );
        },
    );
});
