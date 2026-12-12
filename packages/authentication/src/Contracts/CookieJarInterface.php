<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use Marko\Core\Exceptions\InvalidDurationException;
use Time\Duration;

interface CookieJarInterface
{
    /**
     * Get a cookie value by name.
     */
    public function get(
        string $name,
    ): ?string;

    /**
     * Set a cookie value. A null or zero lifetime makes it a session cookie.
     *
     * @throws InvalidDurationException
     */
    public function set(
        string $name,
        string $value,
        ?Duration $lifetime = null,
    ): void;

    /**
     * Delete a cookie by name.
     */
    public function delete(
        string $name,
    ): void;
}
