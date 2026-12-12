<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Unit\Registry;

use Marko\AdminAuth\Contracts\PermissionRegistryInterface;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Exceptions\AdminAuthException;
use Marko\AdminAuth\PermissionRegistry;

it('registers permissions with key, label, and group', function (): void {
    $registry = new PermissionRegistry();

    $registry->register(
        key: 'blog.posts.create',
        label: 'Create Posts',
        group: 'blog',
    );

    expect($registry)->toBeInstanceOf(PermissionRegistryInterface::class);

    $permissions = $registry->all();
    expect($permissions)->toHaveCount(1)
        ->and($permissions[0]->key)->toBe('blog.posts.create')
        ->and($permissions[0]->label)->toBe('Create Posts')
        ->and($permissions[0]->group)->toBe('blog');
});

it('retrieves all registered permissions', function (): void {
    $registry = new PermissionRegistry();

    $registry->register(
        key: 'blog.posts.create',
        label: 'Create Posts',
        group: 'blog',
    );

    $registry->register(
        key: 'blog.posts.edit',
        label: 'Edit Posts',
        group: 'blog',
    );

    $registry->register(
        key: 'analytics.reports.view',
        label: 'View Reports',
        group: 'analytics',
    );

    $permissions = $registry->all();
    expect($permissions)->toHaveCount(3)
        ->and($permissions[0]->key)->toBe('blog.posts.create')
        ->and($permissions[1]->key)->toBe('blog.posts.edit')
        ->and($permissions[2]->key)->toBe('analytics.reports.view');
});

it('retrieves permissions filtered by group', function (): void {
    $registry = new PermissionRegistry();

    $registry->register(
        key: 'blog.posts.create',
        label: 'Create Posts',
        group: 'blog',
    );

    $registry->register(
        key: 'blog.posts.edit',
        label: 'Edit Posts',
        group: 'blog',
    );

    $registry->register(
        key: 'analytics.reports.view',
        label: 'View Reports',
        group: 'analytics',
    );

    $blogPermissions = $registry->getByGroup('blog');
    expect($blogPermissions)->toHaveCount(2)
        ->and($blogPermissions[0]->key)->toBe('blog.posts.create')
        ->and($blogPermissions[1]->key)->toBe('blog.posts.edit');

    $analyticsPermissions = $registry->getByGroup('analytics');
    expect($analyticsPermissions)->toHaveCount(1)
        ->and($analyticsPermissions[0]->key)->toBe('analytics.reports.view');
});

it('throws AdminAuthException when registering duplicate permission key', function (): void {
    $registry = new PermissionRegistry();

    $registry->register(
        key: 'blog.posts.create',
        label: 'Create Posts',
        group: 'blog',
    );

    $registry->register(
        key: 'blog.posts.create',
        label: 'Create Posts Duplicate',
        group: 'blog',
    );
})->throws(AdminAuthException::class, "Permission with key 'blog.posts.create' is already registered");

it('throws invalidPermissionKey when registering a key with uppercase letters', function (): void {
    $registry = new PermissionRegistry();

    $registry->register(
        key: 'Blog.Posts.Edit',
        label: 'Edit Posts',
        group: 'blog',
    );
})->throws(AdminAuthException::class, "Permission key 'Blog.Posts.Edit' is not a valid permission key");

it('registers nothing when the key is invalid', function (): void {
    $registry = new PermissionRegistry();

    try {
        $registry->register(key: 'blog.posts edit', label: 'Edit Posts', group: 'blog');
    } catch (AdminAuthException) {
        // Expected
    }

    expect($registry->all())->toBe([]);
});

it('rejects a case variant of a registered key instead of registering a second permission', function (): void {
    $registry = new PermissionRegistry();
    $registry->register(key: 'posts.edit', label: 'Edit Posts', group: 'posts');

    expect(fn () => $registry->register(key: 'Posts.edit', label: 'Edit Posts', group: 'posts'))
        ->toThrow(AdminAuthException::class, "Permission key 'Posts.edit' is not a valid permission key")
        ->and($registry->all())->toHaveCount(1);
});

it('supports wildcard permission matching with asterisk', function (): void {
    $registry = new PermissionRegistry();

    expect($registry->matches('blog.*', 'blog.posts.create'))->toBeTrue()
        ->and($registry->matches('blog.*', 'blog.posts.edit'))->toBeTrue()
        ->and($registry->matches('*', 'anything.at.all'))->toBeTrue();
});

it('matches blog.* against blog.posts.create', function (): void {
    $registry = new PermissionRegistry();

    expect($registry->matches('blog.*', 'blog.posts.create'))->toBeTrue();
});

it('does not match blog.* against analytics.reports.view', function (): void {
    $registry = new PermissionRegistry();

    expect($registry->matches('blog.*', 'analytics.reports.view'))->toBeFalse();
});

it('matches single asterisk against any permission', function (): void {
    $registry = new PermissionRegistry();

    expect($registry->matches('*', 'blog.posts.create'))->toBeTrue()
        ->and($registry->matches('*', 'analytics.reports.view'))->toBeTrue()
        ->and($registry->matches('*', 'system.config.edit'))->toBeTrue();
});

it('makes the registry and the user agree for the same pattern and key', function (
    string $pattern,
    string $key,
    bool $expected,
): void {
    $user = new AdminUser();
    $user->setRoles([], [$pattern]);

    expect(new PermissionRegistry()->matches($pattern, $key))->toBe($expected)
        ->and($user->hasPermission($key))->toBe($expected);
})->with([
    'exact match' => ['blog.posts.edit', 'blog.posts.edit', true],
    'exact mismatch' => ['blog.posts.edit', 'blog.posts.view', false],
    'prefix wildcard covers key' => ['catalog.*', 'catalog.products.view', true],
    'prefix wildcard needs the dot' => ['catalog.*', 'catalogue.view', false],
    'deeper prefix wildcard misses sibling' => ['catalog.products.*', 'catalog.orders', false],
    'star matches any key' => ['*', 'orders.view', true],
    'partial segment wildcard matches' => ['blog.posts.ed*', 'blog.posts.edit', true],
    'partial segment wildcard misses' => ['blog.posts.ed*', 'blog.posts.view', false],
    'middle wildcard matches' => ['blog.*.edit', 'blog.posts.edit', true],
    'middle wildcard misses' => ['blog.*.edit', 'blog.posts.view', false],
]);
