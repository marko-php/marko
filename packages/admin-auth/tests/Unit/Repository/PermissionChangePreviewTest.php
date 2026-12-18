<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Unit\Repository;

use Marko\AdminAuth\Entity\Permission;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Repository\PermissionRepository;
use Marko\AdminAuth\Repository\RoleRepository;
use Marko\AdminAuth\Tests\Fixtures\SqlitePermissionConnection;
use Marko\Core\Container\Container;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Repository\EntityQueriesInterface;

final readonly class PermissionChangePreview
{
    /**
     * @param EntityQueriesInterface<Role> $roles
     * @param EntityQueriesInterface<Permission> $permissions
     */
    public function __construct(
        private EntityQueriesInterface $roles,
        private EntityQueriesInterface $permissions,
    ) {}

    public function describeGrant(
        int $roleId,
        int $permissionId,
    ): string {
        $role = $this->roles->findOrFail($roleId);
        $permission = $this->permissions->findOrFail($permissionId);

        return "Grant '$permission->label' to '$role->name'?";
    }
}

it('resolves two query dependencies by argument name without a global query binding', function (): void {
    $connection = new SqlitePermissionConnection();
    $connection->execute("INSERT INTO roles (id, name) VALUES (7, 'Editor')");
    $permissionId = $connection->addPermission('posts.publish', 'Publish posts');

    $metadata = new EntityMetadataFactory();
    $hydrator = new EntityHydrator($metadata);
    $container = new Container();
    $container->instance(RoleRepository::class, new RoleRepository($connection, $metadata, $hydrator));
    $container->instance(PermissionRepository::class, new PermissionRepository($connection, $metadata, $hydrator));
    $container->setArguments(PermissionChangePreview::class, [
        'roles' => RoleRepository::class,
        'permissions' => PermissionRepository::class,
    ]);
    $container->validateArguments();

    $preview = $container->get(PermissionChangePreview::class);

    expect($preview->describeGrant(7, $permissionId))->toBe("Grant 'Publish posts' to 'Editor'?");
});
