<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Repository;

use Marko\AdminAuth\Entity\Permission;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Events\RoleCreated;
use Marko\AdminAuth\Events\RoleDeleted;
use Marko\AdminAuth\Events\RoleUpdated;
use Marko\AdminAuth\Exceptions\AdminAuthException;
use Marko\AdminAuth\IdentifierFormat;
use Marko\Database\Entity\Entity;
use Marko\Database\Exceptions\BatchInsertException;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use NoDiscard;
use Throwable;

/**
 * @extends Repository<Role>
 */
class RoleRepository extends Repository implements RoleRepositoryInterface
{
    protected const string ENTITY_CLASS = Role::class;

    /**
     * Save a role, dispatching appropriate events.
     *
     * @throws AdminAuthException|RepositoryException
     */
    public function save(
        Entity $entity,
    ): void {
        if (!$entity instanceof Role) {
            parent::save($entity);

            return;
        }

        $this->assertCanonicalSlug($entity);

        $isNew = $entity->id === null;

        parent::save($entity);

        $this->dispatchSaveEvent($entity, $isNew);
    }

    /**
     * Save a role only if its row still holds the expected values, dispatching RoleUpdated only when it matched.
     *
     * @param array<string, mixed> $expected The values the row must hold, keyed by property or column name
     * @throws AdminAuthException|EntityException|RepositoryException
     */
    #[NoDiscard]
    public function saveIf(
        Entity $entity,
        array $expected,
    ): bool {
        if (!$entity instanceof Role) {
            return parent::saveIf($entity, $expected);
        }

        $this->assertCanonicalSlug($entity);

        if (!parent::saveIf($entity, $expected)) {
            return false;
        }

        $this->dispatchSaveEvent($entity, isNew: false);

        return true;
    }

    /**
     * Insert roles whose slugs all match IdentifierFormat::ROLE_SLUG_PATTERN; nothing is inserted otherwise.
     *
     * @param array<Entity> $entities
     * @throws AdminAuthException|BatchInsertException|RepositoryException|Throwable
     */
    public function insertBatch(
        array $entities,
    ): void {
        foreach ($entities as $entity) {
            if ($entity instanceof Role) {
                $this->assertCanonicalSlug($entity);
            }
        }

        parent::insertBatch($entities);
    }

    /**
     * @throws AdminAuthException
     */
    private function assertCanonicalSlug(
        Role $role,
    ): void {
        if (!IdentifierFormat::isRoleSlug($role->slug)) {
            throw AdminAuthException::invalidRoleSlug($role->slug);
        }
    }

    /**
     * Delete a role, dispatching appropriate events.
     *
     * @throws RepositoryException
     */
    public function delete(
        Entity $entity,
    ): void {
        if (!$entity instanceof Role) {
            parent::delete($entity);

            return;
        }

        parent::delete($entity);

        $this->eventDispatcher?->dispatch(new RoleDeleted(
            role: $entity,
            timestamp: $this->now(),
        ));
    }

    private function dispatchSaveEvent(
        Role $role,
        bool $isNew,
    ): void {
        if ($this->eventDispatcher === null) {
            return;
        }

        if ($isNew) {
            $this->eventDispatcher->dispatch(new RoleCreated(
                role: $role,
                timestamp: $this->now(),
            ));
        } else {
            $this->eventDispatcher->dispatch(new RoleUpdated(
                role: $role,
                timestamp: $this->now(),
            ));
        }
    }

    /**
     * A table name quoted for the connection's SQL dialect, for the hand-written join and pivot SQL.
     */
    private function table(
        string $name,
    ): string {
        return $this->connection->quoteIdentifier($name);
    }

    /**
     * Find a role by its slug.
     *
     * A slug outside IdentifierFormat::ROLE_SLUG_PATTERN can't be stored, so it returns null without a query
     * (on MySQL/MariaDB the collation would otherwise match "Editor" to "editor").
     */
    public function findBySlug(
        string $slug,
    ): ?Role {
        if (!IdentifierFormat::isRoleSlug($slug)) {
            return null;
        }

        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Get all permissions for a role.
     *
     * @return array<Permission>
     * @throws EntityException
     */
    public function getPermissionsForRole(
        int $roleId,
    ): array {
        $sql = "SELECT p.* FROM {$this->table('permissions')} p
            INNER JOIN {$this->table('role_permissions')} rp ON p.id = rp.permission_id
            WHERE rp.role_id = ?";

        $rows = $this->connection->query($sql, [$roleId]);

        $permissionMetadata = $this->metadataFactory->parse(Permission::class);

        return array_map(
            $this->hydrator->hydrate(
                Permission::class,
                ?,
                $permissionMetadata,
            ),
            $rows,
        );
    }

    /**
     * Get the deduplicated permission set across all given role ids in a single query.
     *
     * @param array<int> $roleIds
     * @return array<Permission>
     * @throws EntityException
     */
    public function getPermissionsForRoles(
        array $roleIds,
    ): array {
        if ($roleIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($roleIds), '?'));
        $sql = "SELECT DISTINCT p.* FROM {$this->table('permissions')} p
            INNER JOIN {$this->table('role_permissions')} rp ON p.id = rp.permission_id
            WHERE rp.role_id IN ($placeholders)";

        $rows = $this->connection->query($sql, $roleIds);

        $permissionMetadata = $this->metadataFactory->parse(Permission::class);

        return array_map(
            $this->hydrator->hydrate(
                Permission::class,
                ?,
                $permissionMetadata,
            ),
            $rows,
        );
    }

    /**
     * Sync permissions for a role, replacing all existing.
     *
     * The DELETE and batched INSERTs run through transaction() (see PivotSync),
     * so a mid-sync failure cannot leave a role half-synced. Inside a caller's
     * transaction the sync runs in a savepoint: a failure undoes only the sync's
     * own changes, and the caller can catch it and still commit its own work.
     *
     * @param array<int> $permissionIds
     * @throws Throwable
     */
    public function syncPermissions(
        int $roleId,
        array $permissionIds,
    ): void {
        new PivotSync($this->connection)->replace(
            table: 'role_permissions',
            ownerColumn: 'role_id',
            ownerId: $roleId,
            relatedColumn: 'permission_id',
            relatedIds: $permissionIds,
        );
    }

    /**
     * Check if a slug is unique within the roles table.
     *
     * @throws AdminAuthException When the slug is outside IdentifierFormat::ROLE_SLUG_PATTERN, since save() would
     *     reject it
     */
    public function isSlugUnique(
        string $slug,
        ?int $excludeId = null,
    ): bool {
        if (!IdentifierFormat::isRoleSlug($slug)) {
            throw AdminAuthException::invalidRoleSlug($slug);
        }

        return $this->isColumnUnique('slug', $slug, $excludeId);
    }
}
