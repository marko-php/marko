<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table(name: 'notifications')]
class DatabaseNotification extends Entity
{
    #[Column(primaryKey: true, length: 36, type: 'varchar')]
    public string $id;

    #[Column(length: 255, type: 'varchar')]
    public string $type;

    #[Column(length: 255, type: 'varchar')]
    public string $notifiableType;

    #[Column(length: 255, type: 'varchar')]
    public string $notifiableId;

    #[Column(type: 'text')]
    public string $data;

    #[Column(type: 'timestamp')]
    public ?string $readAt = null;

    #[Column(type: 'timestamp')]
    public string $createdAt;
}
