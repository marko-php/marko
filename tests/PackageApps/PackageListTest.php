<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;
use Marko\Tests\PackageApps\PackageList;

/*
 * Not in the package-apps group: this runs in composer test. It boots nothing
 * and loads no case file, it only compares names.
 */

require_once __DIR__ . '/Support/PackageException.php';
require_once __DIR__ . '/Support/PackageList.php';

it('has a case or a reason for every package', function (): void {
    expect(implode("\n", PackageList::missing(
        PackageList::packages(),
        PackageList::cases(),
        PackageList::exceptions(),
    )))->toBe('');
});

it('has no case or exception for a package that does not exist', function (): void {
    expect(implode("\n", PackageList::unknown(
        PackageList::packages(),
        PackageList::cases(),
        PackageList::exceptions(),
    )))->toBe('');
});

it('gives an issue for every exception that is a module', function (): void {
    expect(implode("\n", PackageList::moduleExceptionsWithoutIssue(
        PackageList::packages(),
        PackageList::exceptions(),
    )))->toBe('');
});

it('has no package with both a case and an exception', function (): void {
    expect(implode("\n", PackageList::withBoth(
        PackageList::cases(),
        PackageList::exceptions(),
    )))->toBe('');
});

it('names every package that has neither a case nor an exception', function (): void {
    $problems = PackageList::missing(
        ['alpha' => true, 'beta' => true, 'gamma' => true, 'delta' => true],
        ['alpha'],
        ['delta' => new PackageException(reason: 'broken', issue: 1)],
    );

    expect($problems)->toHaveCount(2)
        ->and($problems[0])->toContain('beta')
        ->toContain('tests/PackageApps/Cases/beta.php')
        ->toContain('composer test:packages')
        ->and($problems[1])->toContain('gamma')
        ->toContain('tests/PackageApps/Cases/gamma.php');
});

it('names a case and an exception of a package that does not exist', function (): void {
    $problems = PackageList::unknown(
        ['alpha' => true],
        ['alpha', 'ghost'],
        [
            'alpha' => new PackageException(reason: 'broken', issue: 1),
            'phantom' => new PackageException(reason: 'gone', issue: 1),
        ],
    );

    expect($problems)->toHaveCount(2)
        ->and($problems[0])->toContain('tests/PackageApps/Cases/ghost.php')
        ->and($problems[1])->toContain('tests/PackageApps/Exceptions/phantom.php');
});

it('names a package that has both a case and an exception', function (): void {
    $problems = PackageList::withBoth(
        ['alpha', 'beta'],
        [
            'alpha' => new PackageException(reason: 'broken', issue: 1),
            'gamma' => new PackageException(reason: 'broken', issue: 2),
        ],
    );

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('tests/PackageApps/Exceptions/alpha.php')
        ->toContain('delete');
});

it('names a module whose exception has no issue', function (): void {
    $problems = PackageList::moduleExceptionsWithoutIssue(
        ['zebra' => true, 'quartz' => false, 'onyx' => true],
        [
            'zebra' => new PackageException(reason: 'broken'),
            'quartz' => new PackageException(reason: 'not a module'),
            'onyx' => new PackageException(reason: 'broken', issue: 5),
        ],
    );

    expect($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('tests/PackageApps/Exceptions/zebra.php');
});
