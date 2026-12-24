<?php

declare(strict_types=1);

use Marko\AdminAuth\Repository\PermissionSyncResult;
use Marko\AdminAuth\Repository\UnregisteredPermission;

it('exposes the created, updated, unregistered and wildcard keys of a sync', function (): void {
    $unregistered = new UnregisteredPermission(
        7,
        'legacy.export',
        'Export',
        'legacy',
        2,
    );

    $result = new PermissionSyncResult(
        4,
        ['blog.posts.create'],
        ['blog.posts.edit'],
        [$unregistered],
        ['catalog.*'],
    );

    expect($result->registeredCount)->toBe(4)
        ->and($result->created)->toBe(['blog.posts.create'])
        ->and($result->updated)->toBe(['blog.posts.edit'])
        ->and($result->unregistered)->toBe([$unregistered])
        ->and($result->wildcardKeys)->toBe(['catalog.*']);
});

it('counts created, updated and unregistered permissions', function (): void {
    $result = new PermissionSyncResult(
        4,
        ['a.one', 'a.two'],
        ['a.three'],
        [
            new UnregisteredPermission(7, 'b.one', 'One', 'b', 0),
            new UnregisteredPermission(7, 'b.two', 'Two', 'b', 1),
            new UnregisteredPermission(7, 'b.three', 'Three', 'b', 0),
        ],
        [],
    );

    expect($result->createdCount())->toBe(2)
        ->and($result->updatedCount())->toBe(1)
        ->and($result->unregisteredCount())->toBe(3);
});

it('exposes the key, label, group and role count of an unregistered permission', function (): void {
    $permission = new UnregisteredPermission(
        7,
        'legacy.export',
        'Export',
        'legacy',
        2,
    );

    expect($permission->key)->toBe('legacy.export')
        ->and($permission->label)->toBe('Export')
        ->and($permission->group)->toBe('legacy')
        ->and($permission->roleCount)->toBe(2);
});
