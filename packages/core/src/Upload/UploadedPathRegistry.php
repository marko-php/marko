<?php

declare(strict_types=1);

namespace Marko\Core\Upload;

use Marko\Core\Contracts\ResettableInterface;
use Override;

class UploadedPathRegistry implements ResettableInterface
{
    private bool $active = false;

    /** @var array<string, true> */
    private array $paths = [];

    public function activate(): void
    {
        $this->active = true;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function register(
        string $path,
    ): void {
        $this->paths[$path] = true;
    }

    public function isRegistered(
        string $path,
    ): bool {
        return isset($this->paths[$path]);
    }

    #[Override]
    public function reset(): void
    {
        $this->paths = [];
    }
}
