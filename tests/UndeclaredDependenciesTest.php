<?php

declare(strict_types=1);

use Marko\Tests\Support\UndeclaredDependencies\UndeclaredDependencyScanner;

require_once __DIR__ . '/Support/UndeclaredDependencies/SourceSymbols.php';
require_once __DIR__ . '/Support/UndeclaredDependencies/UndeclaredDependencyScanner.php';

$problemsOf = fn (string $case, array $optional = []): array => new UndeclaredDependencyScanner(
    packagesRoot: __DIR__ . '/Fixtures/UndeclaredDependencies/' . $case,
    vendorDir: dirname(__DIR__) . '/vendor',
    optional: $optional,
)->problems();

it('reports a package that is used but not declared', function () use ($problemsOf): void {
    $problems = implode("\n", $problemsOf('reports'));

    expect($problems)
        ->toContain('marko/alpha uses marko/beta')
        ->toContain('Add "marko/beta" to require in packages/alpha/composer.json')
        ->toContain('Marko\Beta\Thing')
        ->toContain('src/Uses.php')
        ->toContain('marko/alpha uses psr/clock')
        ->toContain('Psr\Clock\ClockInterface')
        ->toContain('marko/alpha uses amphp/amp (Amp\delay in src/Waits.php)')
        ->toContain('marko/alpha uses psr/log (Psr\Log\InvalidArgumentException in src/Throws.php)')
        ->not->toContain('strlen')
        ->not->toContain('helperThatNobodyDefines');
});

it(
    "ignores the package itself, php classes, composer's runtime, comments and strings",
    function () use ($problemsOf): void {
        expect(implode("\n", $problemsOf('ignores')))->toBe('');
    },
);

it(
    'accepts a package that is required directly or bundled by a required metapackage',
    function () use ($problemsOf): void {
        expect(implode("\n", $problemsOf('declared')))->toBe('');
    },
);

it('does not accept a package that is only in require-dev or suggest', function () use ($problemsOf): void {
    $problems = implode("\n", $problemsOf('devonly'));

    expect($problems)
        ->toContain('marko/eta uses marko/theta')
        ->toContain('marko/eta uses psr/clock');
});

it('accepts a listed optional use only when the package suggests it', function () use ($problemsOf): void {
    $problems = implode("\n", $problemsOf('optional', [
        'marko/iota' => [
            'marko/kappa' => 'Used only when the app installs it.',
            'marko/lambda' => 'Used only when the app installs it.',
        ],
    ]));

    expect($problems)
        ->not->toContain('marko/kappa')
        ->toContain('marko/iota lists marko/lambda as optional but does not suggest it');
});

it('reports a listed optional use that is no longer optional or no longer used', function () use ($problemsOf): void {
    $problems = implode("\n", $problemsOf('stale', [
        'marko/mu' => ['marko/nu' => 'Used only when the app installs it.'],
        'marko/xi' => ['marko/nu' => 'Used only when the app installs it.'],
    ]));

    expect($problems)
        ->toContain('marko/mu lists marko/nu as optional but requires it')
        ->toContain('marko/xi lists marko/nu as optional but no longer uses it');
});

it('reports a name that no installed package owns', function () use ($problemsOf): void {
    $problems = $problemsOf('unowned');

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('marko/omicron uses Nowhere\Missing\Thing')
        ->toContain('src/Uses.php')
        ->toContain('no installed package provides it')
        ->toContain('Fix the name, or add the package that provides it to require in packages/omicron/composer.json');
});

it('declares every package the shipped code of each package uses', function (): void {
    $problems = new UndeclaredDependencyScanner(
        packagesRoot: dirname(__DIR__) . '/packages',
        vendorDir: dirname(__DIR__) . '/vendor',
        optional: require __DIR__ . '/optional-dependencies.php',
    )->problems();

    expect(implode("\n", $problems))->toBe('');
});
