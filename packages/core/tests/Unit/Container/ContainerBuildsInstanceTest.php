<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuilder;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuilt;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuiltChild;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuiltContract;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuiltOriginal;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuiltPlugin;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeBuiltWide;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeLoopA;
use Marko\Core\Tests\Unit\Container\Fixtures\AttributeLoopB;

it('builds a class through its own building attribute after Preferences and bindings', function (): void {
    $byName = new Container();
    $byInterface = new Container();
    $byInterface->bind(AttributeBuiltContract::class, AttributeBuilt::class);
    $registry = new PreferenceRegistry();
    $registry->register(AttributeBuiltOriginal::class, AttributeBuilt::class);
    $byPreference = new Container($registry);
    $closureBound = new Container();
    $closureBound->bind(AttributeBuilt::class, fn (): AttributeBuilt => new AttributeBuilt('closure'));

    expect($byName->get(AttributeBuilt::class)->label)->toBe('built')
        ->and($byInterface->get(AttributeBuiltContract::class))->toBeInstanceOf(AttributeBuilt::class)
        ->and($byInterface->get(AttributeBuiltContract::class)->label)->toBe('built')
        ->and($byPreference->get(AttributeBuiltOriginal::class))->toBeInstanceOf(AttributeBuilt::class)
        ->and($byPreference->get(AttributeBuiltOriginal::class)->label)->toBe('built')
        ->and($closureBound->get(AttributeBuilt::class)->label)->toBe('closure')
        ->and($byName->get(AttributeBuiltChild::class)->label)->toBe('autowired');
});

it('shares the instance of a building attribute by requested id and builds a new one for make', function (): void {
    $container = new Container();
    $container->bind(AttributeBuiltContract::class, AttributeBuilt::class);

    $shared = $container->get(AttributeBuilt::class);
    $viaInterface = $container->get(AttributeBuiltContract::class);
    $made = $container->make(AttributeBuilt::class);

    expect($container->get(AttributeBuilt::class))->toBe($shared)
        ->and($container->get(AttributeBuiltContract::class))->toBe($viaInterface)
        ->and($viaInterface)->not->toBe($shared)
        ->and($viaInterface->label)->toBe($shared->label)
        ->and($made)->not->toBe($shared)
        ->and($container->make(AttributeBuilt::class))->not->toBe($made);
});

it('runs plugins on an object a building attribute returned', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();
    $container->setPluginInterceptor(new PluginInterceptor($container, $registry, new InterceptorClassGenerator()));
    $registry->register(new PluginDefinition(
        pluginClass: AttributeBuiltPlugin::class,
        targetClass: AttributeBuilt::class,
        afterMethods: ['getLabel' => ['pluginMethod' => 'afterGetLabel', 'sortOrder' => 10]],
    ));

    $instance = $container->get(AttributeBuilt::class);

    expect($instance)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->and($instance->getLabel())->toBe('built+plugin');
});

it('names the chain when a building attribute needs the class it is building', function (): void {
    $container = new Container();

    expect(fn () => $container->get(AttributeLoopA::class))->toThrow(
        CircularDependencyException::class,
        AttributeLoopA::class . ' -> ' . AttributeLoopB::class . ' -> ' . AttributeLoopA::class,
    );
});

it('rejects arguments and make values for a class built by its attribute', function (): void {
    $withArguments = new Container();
    $withArguments->setArguments(AttributeBuilt::class, ['label' => 'ignored']);
    $atBoot = new Container();
    $atBoot->setArguments(AttributeBuilt::class, ['label' => 'ignored']);
    $made = new Container();

    expect(fn () => $withArguments->get(AttributeBuilt::class))->toThrow(
        ArgumentException::class,
        "Class '" . AttributeBuilt::class . "' is built by its attribute '" . AttributeBuilder::class . "'",
    )
        ->and(fn () => $atBoot->validateArguments())->toThrow(ArgumentException::class, AttributeBuilder::class)
        ->and(fn () => $made->make(AttributeBuilt::class, ['label' => 'ignored']))->toThrow(
            ArgumentException::class,
            AttributeBuilder::class,
        )
        ->and($made->make(AttributeBuilt::class)->label)->toBe('built');
});

it('checks configured arguments against the Preference that is built, not the class it replaces', function (): void {
    $inherited = new PreferenceRegistry();
    $inherited->register(AttributeBuilt::class, AttributeBuiltWide::class);
    $replacedByWide = new Container($inherited);
    $replacedByWide->setArguments(AttributeBuilt::class, ['extra' => 5]);
    $toBuilt = new PreferenceRegistry();
    $toBuilt->register(AttributeBuiltOriginal::class, AttributeBuilt::class);
    $replacedByBuilt = new Container($toBuilt);
    $replacedByBuilt->setArguments(AttributeBuiltOriginal::class, ['label' => 'ignored']);

    $replacedByWide->validateArguments();

    expect($replacedByWide->get(AttributeBuilt::class))->toBeInstanceOf(AttributeBuiltWide::class)
        ->and($replacedByWide->get(AttributeBuilt::class)->extra)->toBe(5)
        ->and(fn () => $replacedByBuilt->validateArguments())->toThrow(
            ArgumentException::class,
            "Class '" . AttributeBuilt::class . "' is built by its attribute",
        );
});
