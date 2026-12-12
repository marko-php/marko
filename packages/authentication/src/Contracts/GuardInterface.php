<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Exceptions\AuthException;
use SensitiveParameter;

interface GuardInterface
{
    /**
     * Check if a user is authenticated.
     *
     * Outside an HTTP request (a command, a queue job, boot code) it returns false.
     * Inside a request whose guard cannot know the user, for example because the
     * middleware it needs is not running, it throws and never looks like a logged-out user.
     *
     * @throws AuthException
     */
    public function check(): bool;

    /**
     * Check if the current user is a guest (not authenticated).
     *
     * Outside an HTTP request it returns true. Inside a request whose guard cannot
     * know the user it throws, like check().
     *
     * @throws AuthException
     */
    public function guest(): bool;

    /**
     * Get the currently authenticated user, or null for a guest.
     *
     * Outside an HTTP request there is no signed-in user to return, so it throws
     * AuthException instead of answering null. A guard that cannot know the user
     * inside a request throws too.
     *
     * @throws AuthException
     */
    public function user(): ?AuthenticatableInterface;

    /**
     * Get the ID of the currently authenticated user.
     *
     * It follows user(): it throws AuthException where user() does.
     *
     * @throws AuthException
     */
    public function id(): int|string|null;

    /**
     * Attempt to authenticate a user using the given credentials.
     *
     * @param array<string, mixed> $credentials
     * @param bool $remember Keep the user signed in with a remember-me cookie once logged in
     */
    public function attempt(
        #[SensitiveParameter] array $credentials,
        bool $remember = false,
    ): bool;

    /**
     * Log a user into the application.
     */
    public function login(
        AuthenticatableInterface $user,
    ): void;

    /**
     * Log a user into the application by their ID.
     */
    public function loginById(
        int|string $id,
    ): ?AuthenticatableInterface;

    /**
     * Log the user out of the application.
     */
    public function logout(): void;

    public UserProviderInterface $provider {
        set;
    }

    /**
     * Get the unique name of the guard.
     */
    public function getName(): string;
}
