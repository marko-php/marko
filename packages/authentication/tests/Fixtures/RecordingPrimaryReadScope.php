<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\Contracts\PrimaryReadScopeInterface;

/**
 * Tracks whether a callback is running, so doubles can record whether a read happened on the primary.
 */
class RecordingPrimaryReadScope implements PrimaryReadScopeInterface
{
    public bool $onPrimary = false;

    public int $calls = 0;

    /** @var list<string> "label@primary" or "label@outside", in call order */
    public array $observed = [];

    public function onPrimary(
        callable $callback,
    ): mixed {
        $this->calls++;
        $this->onPrimary = true;

        try {
            return $callback();
        } finally {
            $this->onPrimary = false;
        }
    }

    public function observe(
        string $label,
    ): void {
        $this->observed[] = $label . '@' . ($this->onPrimary ? 'primary' : 'outside');
    }
}
