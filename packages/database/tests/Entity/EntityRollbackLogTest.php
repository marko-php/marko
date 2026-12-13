<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadata;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\EntityRollbackLog;

#[Table('rollback_log_entities')]
class RollbackLogEntity extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name = '';
}

/**
 * Save the entity the way a repository does: take its state, give it a key, snapshot it, take its
 * state again, and log both in the log.
 */
function rollbackLogSave(
    EntityRollbackLog $log,
    EntityHydrator $hydrator,
    EntityMetadata $metadata,
    RollbackLogEntity $entity,
    int $key,
): void {
    $before = $hydrator->captureState($entity, ['id']);
    $entity->id = $key;
    $hydrator->registerOriginalValues($entity, $metadata);
    $log->record($hydrator, $entity, $before, $hydrator->captureState($entity, ['id']));
}

describe('EntityRollbackLog', function (): void {
    it('keeps the first state before and the last state after', function (): void {
        $hydrator = new EntityHydrator();
        $metadata = new EntityMetadataFactory()->parse(RollbackLogEntity::class);
        $log = new EntityRollbackLog();
        $entity = new RollbackLogEntity();

        rollbackLogSave($log, $hydrator, $metadata, $entity, 1);
        rollbackLogSave($log, $hydrator, $metadata, $entity, 2);
        $log->restore();

        expect($entity->id)->toBeNull()
            ->and($hydrator->hasOriginalValues($entity))->toBeFalse();
    });

    it('does not overwrite a snapshot that is newer than the rolled-back save', function (): void {
        $hydrator = new EntityHydrator();
        $metadata = new EntityMetadataFactory()->parse(RollbackLogEntity::class);
        $first = new EntityRollbackLog();
        $second = new EntityRollbackLog();
        $entity = new RollbackLogEntity();

        rollbackLogSave($first, $hydrator, $metadata, $entity, 1);
        rollbackLogSave($second, $hydrator, $metadata, $entity, 1);

        $first->restore();
        $second->restore();

        expect($entity->id)->toBeNull()
            ->and($hydrator->hasOriginalValues($entity))->toBeFalse();
    });

    it('restores the snapshot of each hydrator an entity was saved with', function (): void {
        $firstHydrator = new EntityHydrator();
        $secondHydrator = new EntityHydrator();
        $metadata = new EntityMetadataFactory()->parse(RollbackLogEntity::class);
        $log = new EntityRollbackLog();
        $entity = new RollbackLogEntity();

        rollbackLogSave($log, $firstHydrator, $metadata, $entity, 1);
        rollbackLogSave($log, $secondHydrator, $metadata, $entity, 1);
        $log->restore();

        expect($firstHydrator->hasOriginalValues($entity))->toBeFalse()
            ->and($secondHydrator->hasOriginalValues($entity))->toBeFalse();
    });
});
