<?php

declare(strict_types=1);

use Marko\Core\Command\CommandDefinition;
use Marko\Core\Command\CommandRegistry;
use Marko\Core\Exceptions\CommandException;

it('registers a CommandDefinition', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
    );

    $registry->register($definition);

    expect($registry->get('test:command'))->toBe($definition);
});

it('retrieves command by name', function (): void {
    $registry = new CommandRegistry();
    $definition1 = new CommandDefinition(
        'App\Command\FirstCommand',
        'first:command',
        'First command',
    );
    $definition2 = new CommandDefinition(
        'App\Command\SecondCommand',
        'second:command',
        'Second command',
    );

    $registry->register($definition1);
    $registry->register($definition2);

    expect($registry->get('second:command'))->toBe($definition2)
        ->and($registry->get('first:command'))->toBe($definition1);
});

it('returns null for unknown command name', function (): void {
    $registry = new CommandRegistry();

    expect($registry->get('unknown:command'))->toBeNull();
});

it('returns all registered commands', function (): void {
    $registry = new CommandRegistry();
    $definition1 = new CommandDefinition(
        'App\Command\FirstCommand',
        'first:command',
        'First command',
    );
    $definition2 = new CommandDefinition(
        'App\Command\SecondCommand',
        'second:command',
        'Second command',
    );

    $registry->register($definition1);
    $registry->register($definition2);

    $all = $registry->all();

    expect($all)->toHaveCount(2)
        ->and($all)->toContain($definition1)
        ->and($all)->toContain($definition2);
});

it('checks if command exists by name', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
    );

    $registry->register($definition);

    expect($registry->has('test:command'))->toBeTrue()
        ->and($registry->has('unknown:command'))->toBeFalse();
});

it('throws CommandException on duplicate command name registration', function (): void {
    $registry = new CommandRegistry();
    $definition1 = new CommandDefinition(
        'App\Command\FirstCommand',
        'test:command',
        'First command',
    );
    $definition2 = new CommandDefinition(
        'App\Command\SecondCommand',
        'test:command',
        'Second command with same name',
    );

    $registry->register($definition1);

    expect(fn () => $registry->register($definition2))->toThrow(
        CommandException::class,
        "Command 'test:command' is already registered",
    );
});

it('resolves command by alias', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
        ['tc', 'test'],
    );

    $registry->register($definition);

    expect($registry->get('tc'))->toBe($definition)
        ->and($registry->get('test'))->toBe($definition);
});

it('reports alias exists via has method', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
        ['tc'],
    );

    $registry->register($definition);

    expect($registry->has('tc'))->toBeTrue()
        ->and($registry->has('unknown'))->toBeFalse();
});

it('throws CommandException when alias conflicts with existing command name', function (): void {
    $registry = new CommandRegistry();
    $existing = new CommandDefinition(
        'App\Command\ExistingCommand',
        'test:command',
        'Existing command',
    );
    $conflicting = new CommandDefinition(
        'App\Command\ConflictingCommand',
        'other:command',
        'Command with conflicting alias',
        ['test:command'],
    );

    $registry->register($existing);

    expect(fn () => $registry->register($conflicting))->toThrow(
        CommandException::class,
        "Command 'test:command' is already registered",
    );
});

it('throws CommandException when alias conflicts with another alias', function (): void {
    $registry = new CommandRegistry();
    $first = new CommandDefinition(
        'App\Command\FirstCommand',
        'first:command',
        'First command',
        ['shared-alias'],
    );
    $second = new CommandDefinition(
        'App\Command\SecondCommand',
        'second:command',
        'Second command with conflicting alias',
        ['shared-alias'],
    );

    $registry->register($first);

    expect(fn () => $registry->register($second))->toThrow(
        CommandException::class,
        "Command 'shared-alias' is already registered",
    );
});

it('does not duplicate aliased commands in all method', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
        ['tc', 'test'],
    );

    $registry->register($definition);

    $all = $registry->all();

    expect($all)->toHaveCount(1)
        ->and($all[0])->toBe($definition);
});

it('registers command with multiple aliases', function (): void {
    $registry = new CommandRegistry();
    $definition = new CommandDefinition(
        'App\Command\TestCommand',
        'test:command',
        'A test command',
        ['tc', 'test', 't:cmd'],
    );

    $registry->register($definition);

    expect($registry->get('tc'))->toBe($definition)
        ->and($registry->get('test'))->toBe($definition)
        ->and($registry->get('t:cmd'))->toBe($definition)
        ->and($registry->get('test:command'))->toBe($definition);
});

it('returns commands sorted alphabetically by name', function (): void {
    $registry = new CommandRegistry();
    $zebra = new CommandDefinition(
        'App\Command\ZebraCommand',
        'zebra:command',
        'Zebra command',
    );
    $apple = new CommandDefinition(
        'App\Command\AppleCommand',
        'apple:command',
        'Apple command',
    );
    $mango = new CommandDefinition(
        'App\Command\MangoCommand',
        'mango:command',
        'Mango command',
    );

    // Register in non-alphabetical order
    $registry->register($zebra);
    $registry->register($apple);
    $registry->register($mango);

    $all = $registry->all();

    expect($all[0])->toBe($apple)
        ->and($all[1])->toBe($mango)
        ->and($all[2])->toBe($zebra);
});
