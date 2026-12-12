<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

/**
 * Owns the notification_claims schema so db:migrate creates the table. DatabaseNotificationClaimStore uses its
 * own SQL and never hydrates this entity.
 *
 * The id is the unique key of a claim: hash('sha256', serialize([$onceKey, $notifiableType, $notifiableId,
 * $channel])), all four as strings. A unique index over the four columns would be wider than MySQL allows, and
 * MySQL's collation would treat `A-1` and `a-1` as the same key. serialize() keeps ['a', 'bc'] and ['ab', 'c']
 * apart. The other columns are there so a person can find and delete a claim.
 */
#[Table(name: 'notification_claims')]
#[Index(['claimed_at'])]
class NotificationClaim extends Entity
{
    #[Column(type: 'varchar', length: 64, primaryKey: true)]
    public string $id;

    #[Column(type: 'text')]
    public string $onceKey;

    #[Column(type: 'varchar', length: 255)]
    public string $notifiableType;

    #[Column(type: 'varchar', length: 255)]
    public string $notifiableId;

    #[Column(type: 'varchar', length: 255)]
    public string $channel;

    #[Column(type: 'timestamp')]
    public string $claimedAt;
}
