<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Testing\Fake\FakeUserProvider;

/**
 * A provider that resolves every numeric id, whatever its spelling ('01', 1), to the same user.
 */
class ImpersonationNumericProvider extends FakeUserProvider
{
    public function retrieveById(
        int|string $identifier,
    ): ?AuthenticatableInterface {
        return parent::retrieveById(is_numeric($identifier) ? (int) $identifier : $identifier);
    }
}
