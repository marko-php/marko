<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Testing\Fake\FakeSession;

/**
 * A session that records the $deleteOldSession argument of every regenerate() call,
 * because FakeSession ignores it.
 */
class ImpersonationRecordingSession extends FakeSession
{
    /** @var list<bool> */
    public array $deleteOldSessionArguments = [];

    public function regenerate(
        bool $deleteOldSession = true,
    ): void {
        $this->deleteOldSessionArguments[] = $deleteOldSession;
        parent::regenerate($deleteOldSession);
    }
}
