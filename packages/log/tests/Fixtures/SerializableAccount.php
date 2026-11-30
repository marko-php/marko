<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;

class SerializableAccount implements JsonSerializable
{
    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['id' => 5, 'password' => 'hash-of-hunter2', 'owner' => new UserWithCredentials()];
    }
}
