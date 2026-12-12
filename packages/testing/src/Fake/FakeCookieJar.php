<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use Marko\Authentication\Contracts\CookieJarInterface;
use Time\Duration;

class FakeCookieJar implements CookieJarInterface
{
    /** @var array<string, string> */
    public private(set) array $cookies = [];

    public function get(
        string $name,
    ): ?string {
        return $this->cookies[$name] ?? null;
    }

    public function set(
        string $name,
        string $value,
        ?Duration $lifetime = null,
    ): void {
        $this->cookies[$name] = $value;
    }

    public function delete(
        string $name,
    ): void {
        unset($this->cookies[$name]);
    }
}
