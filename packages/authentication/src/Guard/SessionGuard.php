<?php

declare(strict_types=1);

namespace Marko\Authentication\Guard;

use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\ChallengeableGuardInterface;
use Marko\Authentication\Contracts\CookieJarInterface;
use Marko\Authentication\Contracts\ImpersonationGuardInterface;
use Marko\Authentication\Contracts\LoginChallengeInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\OtherDeviceLogoutInterface;
use Marko\Authentication\Contracts\PasswordConfirmationInterface;
use Marko\Authentication\Contracts\PrimaryReadScopeInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Event\FailedLoginEvent;
use Marko\Authentication\Event\ImpersonationStartedEvent;
use Marko\Authentication\Event\ImpersonationStoppedEvent;
use Marko\Authentication\Event\LoginEvent;
use Marko\Authentication\Event\LogoutEvent;
use Marko\Authentication\Event\OtherDevicesLoggedOutEvent;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\InvalidPasswordException;
use Marko\Authentication\Exceptions\TooManyLoginAttemptsException;
use Marko\Authentication\Exceptions\UserPersisterException;
use Marko\Authentication\HasSessionVersionInterface;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Authentication\UserPersisterResolver;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Routing\Http\ActiveRequest;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Middleware\SessionMiddleware;
use Override;
use Random\RandomException;
use SensitiveParameter;

class SessionGuard implements ChallengeableGuardInterface, ImpersonationGuardInterface, OtherDeviceLogoutInterface, ResettableInterface
{
    private ?AuthenticatableInterface $cachedUser = null;

    private ?AuthenticatableInterface $cachedChallengeUser = null;

    private ?AuthenticatableInterface $cachedImpersonator = null;

    /**
     * @param list<LoginChallengeInterface> $challenges Checked in order after a successful password check
     * @param PrimaryReadScopeInterface|null $primaryReadScope Runs the reads that validate an existing session on the primary database
     */
    public function __construct(
        private readonly SessionInterface $session,
        public UserProviderInterface $provider {
            set {
                $this->provider = $value;
            }
        },
        private readonly string $name = 'session',
        private readonly ?CookieJarInterface $cookieJar = null,
        private readonly ?RememberTokenManager $tokenManager = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly string $rememberCookiePrefix = 'remember_',
        private readonly ?LoginThrottleInterface $loginThrottle = null,
        private readonly ?RememberTokenStorageInterface $rememberTokenStorage = null,
        private readonly ?CurrentRequest $currentRequest = null,
        private readonly ?UserPersisterResolver $userPersisterResolver = null,
        private readonly ?string $providerName = null,
        private readonly array $challenges = [],
        private readonly ?PrimaryReadScopeInterface $primaryReadScope = null,
        private readonly ?ActiveRequest $activeRequest = null,
    ) {}

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function check(): bool
    {
        return $this->canAnswer()
            && $this->user() !== null;
    }

    /**
     * Whether the session can be asked at all. Outside a request there is no session, so
     * nobody is signed in; inside one a session that is not available is an error.
     *
     * @throws AuthException
     */
    private function canAnswer(): bool
    {
        if (
            $this->cachedUser === null
            && !$this->session->isAvailable()
        ) {
            if ($this->inRequest()) {
                throw $this->sessionUnavailable();
            }

            return false;
        }

        return true;
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function guest(): bool
    {
        return !$this->check();
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function user(): ?AuthenticatableInterface
    {
        if ($this->cachedUser !== null) {
            return $this->cachedUser;
        }

        $this->assertSessionAvailable();
        $this->cachedImpersonator = null;
        $id = $this->session->get($this->getSessionKey());

        if ($id !== null) {
            $user = $this->readFromPrimary(fn (): ?AuthenticatableInterface => $this->provider->retrieveById($id));
            $administrator = $this->loadImpersonator();

            if (!$this->isStaleSession($user, $administrator)) {
                $this->cachedUser = $user;
                $this->cachedImpersonator = $administrator;

                return $this->cachedUser;
            }

            // Somebody logged out other devices since this session started, or, while
            // impersonating, the administrator no longer exists
            $this->endStaleSession();
        }

        // Try to authenticate via remember token
        $this->cachedUser = $this->authenticateViaRememberCookie();

        return $this->cachedUser;
    }

    /**
     * Act as $target until stopImpersonating() is called.
     *
     * Every check runs before the first write, and the session ID is regenerated before the
     * keys change, so a failure leaves the session as it was. The target is taken from the
     * provider by id: the stored target, not the object passed in, goes into the session,
     * the caches and the event.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function impersonate(
        AuthenticatableInterface $target,
    ): void {
        $this->assertSessionAvailable();

        if ($this->session->has($this->getImpersonatorKey())) {
            throw AuthException::alreadyImpersonating($this->name);
        }

        $administrator = $this->user();

        if ($administrator === null) {
            throw AuthException::impersonationNeedsUser($this->name);
        }

        $storedTarget = $this->retrieveImpersonationTarget($target, $administrator);

        $this->storeImpersonation($storedTarget);
        $this->cachedUser = $storedTarget;
        $this->cachedImpersonator = $administrator;
        $this->session->remove(PasswordConfirmationInterface::SESSION_KEY);

        $this->eventDispatcher?->dispatch(new ImpersonationStartedEvent(
            impersonator: $administrator,
            target: $storedTarget,
            guard: $this->name,
        ));
    }

    /**
     * Return to the administrator's own account.
     *
     * user() validates both identities first, so an administrator whose session is no
     * longer valid is never restored: that session has ended and this throws.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function stopImpersonating(): void
    {
        $target = $this->user();
        $administrator = $this->cachedImpersonator;

        if ($administrator === null) {
            throw AuthException::notImpersonating($this->name);
        }

        $this->restoreAdministratorSession();
        $this->cachedUser = $administrator;

        $this->eventDispatcher?->dispatch(new ImpersonationStoppedEvent(
            impersonator: $administrator,
            target: $target,
            guard: $this->name,
        ));
    }

    /**
     * Put the administrator's id and the session version captured when the impersonation
     * started (never their current one) back into the user keys, under a fresh session ID.
     * A missing version stays missing. A pending login challenge is cancelled.
     */
    private function restoreAdministratorSession(): void
    {
        $administratorId = $this->session->get($this->getImpersonatorKey());
        $administratorVersion = $this->session->get($this->getImpersonatorVersionKey());

        $this->session->regenerate(true);
        $this->forgetImpersonation();
        $this->session->set($this->getSessionKey(), $administratorId);

        if ($administratorVersion === null) {
            $this->session->remove($this->getSessionVersionKey());
        } else {
            $this->session->set($this->getSessionVersionKey(), $administratorVersion);
        }

        $this->cancelChallenge();
    }

    /**
     * Remove everything that belongs to an impersonation: the impersonator keys, and the
     * password confirmation, which was given by one of the two identities.
     */
    private function forgetImpersonation(): void
    {
        $this->session->remove($this->getImpersonatorKey());
        $this->session->remove($this->getImpersonatorVersionKey());
        $this->session->remove(PasswordConfirmationInterface::SESSION_KEY);
        $this->cachedImpersonator = null;
    }

    /**
     * The target as the guard's provider returns it, which must be the user the caller meant
     * (same class) and somebody else than the administrator.
     *
     * @throws AuthException
     */
    private function retrieveImpersonationTarget(
        AuthenticatableInterface $target,
        AuthenticatableInterface $administrator,
    ): AuthenticatableInterface {
        $storedTarget = $this->readFromPrimary(
            fn (): ?AuthenticatableInterface => $this->provider->retrieveById($target->getAuthIdentifier()),
        );

        if ($storedTarget === null) {
            throw AuthException::impersonationTargetNotFound(
                $this->name,
                $target->getAuthIdentifier(),
                $this->provider::class,
            );
        }

        if ($storedTarget::class !== $target::class) {
            throw AuthException::impersonationTargetFromAnotherProvider(
                $this->name,
                $target->getAuthIdentifier(),
                $target::class,
                $storedTarget::class,
            );
        }

        if ((string) $storedTarget->getAuthIdentifier() === (string) $administrator->getAuthIdentifier()) {
            throw AuthException::impersonatingSelf($this->name, $storedTarget->getAuthIdentifier());
        }

        return $storedTarget;
    }

    /**
     * Move the administrator's id and session version to the impersonator keys and put the
     * target in the user keys, under a fresh session ID. A pending login challenge is cancelled.
     */
    private function storeImpersonation(
        AuthenticatableInterface $target,
    ): void {
        $administratorId = $this->session->get($this->getSessionKey());
        $administratorVersion = $this->session->get($this->getSessionVersionKey());

        $this->session->regenerate(true);
        $this->session->set($this->getImpersonatorKey(), $administratorId);

        if ($administratorVersion === null) {
            $this->session->remove($this->getImpersonatorVersionKey());
        } else {
            $this->session->set($this->getImpersonatorVersionKey(), $administratorVersion);
        }

        $this->session->set($this->getSessionKey(), $target->getAuthIdentifier());
        $this->storeSessionVersion($target);
        $this->cancelChallenge();
    }

    /**
     * The administrator behind the impersonated user, or null when nobody is impersonated.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function impersonator(): ?AuthenticatableInterface
    {
        $this->user();

        return $this->cachedImpersonator;
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function isImpersonating(): bool
    {
        return $this->canAnswer()
            && $this->impersonator() !== null;
    }

    /**
     * Whether the session must end: the user's version changed, and while impersonating
     * also when the administrator is gone or their version changed.
     */
    private function isStaleSession(
        ?AuthenticatableInterface $user,
        ?AuthenticatableInterface $administrator,
    ): bool {
        if (
            $user !== null
            && $this->hasStaleSessionVersion($user)
        ) {
            return true;
        }

        return $this->session->has($this->getImpersonatorKey())
            && (
                $administrator === null
                || $this->hasStaleSessionVersion($administrator, $this->getImpersonatorVersionKey())
            );
    }

    private function loadImpersonator(): ?AuthenticatableInterface
    {
        $id = $this->session->get($this->getImpersonatorKey());

        if ($id === null) {
            return null;
        }

        return $this->readFromPrimary(fn (): ?AuthenticatableInterface => $this->provider->retrieveById($id));
    }

    /**
     * Run a read that validates an existing session on the primary database when a scope is set.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    private function readFromPrimary(
        callable $read,
    ): mixed {
        if ($this->primaryReadScope === null) {
            return $read();
        }

        return $this->primaryReadScope->onPrimary($read);
    }

    /**
     * Whether the session was started before the user's session version last changed.
     * A session without a stored version predates versioning and matches an unchanged
     * (empty) version.
     */
    private function hasStaleSessionVersion(
        AuthenticatableInterface $user,
        ?string $versionKey = null,
    ): bool {
        if (!$user instanceof HasSessionVersionInterface) {
            return false;
        }

        $sessionVersion = $this->session->get($versionKey ?? $this->getSessionVersionKey());

        return (is_string($sessionVersion) ? $sessionVersion : '') !== $user->getSessionVersion();
    }

    /**
     * Log out a session whose version is stale, deleting its data under a new ID.
     */
    private function endStaleSession(): void
    {
        $this->session->remove($this->getSessionKey());
        $this->session->remove($this->getSessionVersionKey());
        $this->forgetImpersonation();
        $this->session->regenerate(true);
    }

    /**
     * Log the user in from the remember cookie, once per session.
     *
     * A valid, unexpired cookie goes through the same session login as a
     * password login (session key, regenerated ID, LoginEvent), so later
     * requests authenticate from the session and the cookie is not consumed
     * again until that session ends.
     *
     * With a RememberTokenStorageInterface bound, the cookie is a per-device
     * "selector:validator" token. Without one (or for a cookie issued before
     * the storage was installed) it is "id|token", checked against the user's
     * single remember_token column.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    private function authenticateViaRememberCookie(): ?AuthenticatableInterface
    {
        if (
            $this->cookieJar === null
            || $this->tokenManager === null
        ) {
            return null;
        }

        $cookieValue = $this->cookieJar->get($this->getRememberCookieName());

        if ($cookieValue === null) {
            return null;
        }

        if (str_contains($cookieValue, '|')) {
            return $this->authenticateViaUserToken($cookieValue, $this->cookieJar, $this->tokenManager);
        }

        if ($this->rememberTokenStorage !== null) {
            return $this->authenticateViaDeviceToken(
                $cookieValue,
                $this->cookieJar,
                $this->tokenManager,
                $this->rememberTokenStorage,
            );
        }

        return null;
    }

    /**
     * The single-column path: an "id|token" cookie checked against the user's remember_token.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    private function authenticateViaUserToken(
        string $cookieValue,
        CookieJarInterface $cookieJar,
        RememberTokenManager $tokenManager,
    ): ?AuthenticatableInterface {
        [$id, $token] = explode('|', $cookieValue, 2);

        // Providers store (and compare against) the hash, never the plain token
        $user = $this->readFromPrimary(
            fn (): ?AuthenticatableInterface => $this->provider->retrieveByRememberToken(
                $id,
                $tokenManager->hash($token),
            ),
        );

        if ($user === null) {
            return null;
        }

        // Validate the token
        $storedHash = $user->getRememberToken();

        if (
            $storedHash === null
            || !$tokenManager->validate($token, $storedHash)
        ) {
            return null;
        }

        // The expiry lives server-side: the cookie's own Expires is client-controlled
        $expiresAt = $user->getRememberTokenExpiresAt();

        if (
            $expiresAt === null
            || $tokenManager->hasExpired($expiresAt)
        ) {
            $this->provider->updateRememberToken($user, null, null);
            $cookieJar->delete($this->getRememberCookieName());

            return null;
        }

        $this->startSession($user);

        if ($this->rememberTokenStorage !== null) {
            // Per-device storage is now installed: retire the column token, and the
            // rotation below moves this device onto its own token
            $this->provider->updateRememberToken($user, null, null);
        }

        // Rotate the token (prevents replay) but keep the original expiry, so a
        // remember-me login has a fixed lifetime however often it is used
        $this->createRememberToken($user, $expiresAt);

        $this->dispatchLoginEvent($user, true);

        return $user;
    }

    /**
     * The per-device path: a "selector:validator" cookie checked against this device's stored token.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    private function authenticateViaDeviceToken(
        string $cookieValue,
        CookieJarInterface $cookieJar,
        RememberTokenManager $tokenManager,
        RememberTokenStorageInterface $rememberTokenStorage,
    ): ?AuthenticatableInterface {
        $parts = explode(':', $cookieValue, 2);

        if (
            count($parts) !== 2
            || $parts[0] === ''
            || $parts[1] === ''
        ) {
            return null;
        }

        [$selector, $validator] = $parts;
        $record = $this->readFromPrimary(
            fn (): ?RememberTokenRecord => $rememberTokenStorage->findBySelector($this->name, $selector),
        );

        if ($record === null) {
            // Revoked, purged or never issued: this cookie can never log in again
            $cookieJar->delete($this->getRememberCookieName());

            return null;
        }

        // A wrong validator is a tampered cookie, or a request that lost a rotation
        // race to another request from the same device: reject it, keep the token
        if (!$tokenManager->validate($validator, $record->validatorHash)) {
            return null;
        }

        // The expiry lives server-side: the cookie's own Expires is client-controlled
        if ($tokenManager->hasExpired($record->expiresAt)) {
            $rememberTokenStorage->deleteBySelector($this->name, $selector);
            $cookieJar->delete($this->getRememberCookieName());

            return null;
        }

        $user = $this->readFromPrimary(
            fn (): ?AuthenticatableInterface => $this->provider->retrieveById($record->userId),
        );

        if ($user === null) {
            $rememberTokenStorage->deleteBySelector($this->name, $selector);
            $cookieJar->delete($this->getRememberCookieName());

            return null;
        }

        // Rotate only the validator (prevents replay). The selector and expiry are
        // kept, so a remember-me login has a fixed lifetime however often it is used
        $newValidator = $tokenManager->generate();
        $rotated = $rememberTokenStorage->rotateValidator(
            $this->name,
            $selector,
            $record->validatorHash,
            $tokenManager->hash($newValidator),
        );

        if (!$rotated) {
            // Another request from this device rotated it first and logs it in
            return null;
        }

        $this->startSession($user);

        $cookieJar->set(
            $this->getRememberCookieName(),
            $selector . ':' . $newValidator,
            $tokenManager->timeUntil($record->expiresAt),
        );

        $this->dispatchLoginEvent($user, true);

        return $user;
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function id(): int|string|null
    {
        return $this->user()?->getAuthIdentifier();
    }

    /**
     * Throttled by the login throttle when one is set: a locked-out attempt
     * throws before the user is looked up, and again before the password is
     * checked when the credentials resolve to a locked-out user. Every failure
     * is counted, and a success clears the count.
     *
     * When a login challenge is required, $remember is stored with the pending
     * challenge and applied by completeChallenge().
     *
     * @param array<string, mixed> $credentials
     *
     * @throws AuthException|InvalidDurationException|RandomException|TooManyLoginAttemptsException
     */
    public function attempt(
        #[SensitiveParameter] array $credentials,
        bool $remember = false,
    ): bool {
        $this->loginThrottle?->ensureNotLockedOut($this->name, $credentials);

        $user = $this->readFromPrimary(
            fn (): ?AuthenticatableInterface => $this->provider->retrieveByCredentials($credentials),
        );

        if ($user === null) {
            $this->dispatchFailedLoginEvent($credentials);

            return false;
        }

        // Every spelling that resolves to this user shares one counter
        $this->loginThrottle?->ensureNotLockedOut($this->name, $credentials, $user);

        if (!$this->provider->validateCredentials($user, $credentials)) {
            $this->dispatchFailedLoginEvent($credentials, $user);

            return false;
        }

        // Upgrade the stored hash while the plain password is at hand (cost or algorithm changed)
        try {
            $this->provider->rehashPasswordIfNeeded($user, $credentials);
        } catch (InvalidPasswordException) {
            // The password was correct, but the configured hasher cannot hash it (bcrypt, over 72 bytes):
            // the old hash is kept and goes on verifying
        }

        $this->loginThrottle?->clear($this->name, $credentials, $user);

        $challenge = $this->nextRequiredChallenge($user);

        if ($challenge !== null) {
            $this->startChallenge($user, $challenge, $remember);

            return false;
        }

        $this->login($user, $remember);

        return true;
    }

    public function hasPendingChallenge(): bool
    {
        return $this->session->has($this->getChallengeUserKey());
    }

    /**
     * @throws AuthException
     */
    public function pendingChallengeUser(): ?AuthenticatableInterface
    {
        if ($this->cachedChallengeUser !== null) {
            return $this->cachedChallengeUser;
        }

        $id = $this->session->get($this->getChallengeUserKey());

        if ($id === null) {
            return null;
        }

        $this->cachedChallengeUser = $this->readFromPrimary(
            fn (): ?AuthenticatableInterface => $this->provider->retrieveById($id),
        );

        return $this->cachedChallengeUser;
    }

    public function pendingChallengeName(): ?string
    {
        $name = $this->session->get($this->getChallengeNameKey());

        return is_string($name) ? $name : null;
    }

    /**
     * @param bool|null $remember null keeps the flag the pending login was attempted with
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function completeChallenge(
        ?bool $remember = null,
    ): void {
        $currentName = $this->pendingChallengeName();
        $user = $this->pendingChallengeUser();

        if (
            $currentName === null
            || $user === null
        ) {
            $this->cancelChallenge();

            throw AuthException::noPendingChallenge($this->name);
        }

        $next = $this->nextRequiredChallenge($user, $currentName);

        if ($next !== null) {
            $this->session->set($this->getChallengeNameKey(), $next->getName());

            return;
        }

        $remember ??= $this->session->get($this->getChallengeRememberKey()) === true;

        $this->cancelChallenge();
        $this->login($user, $remember);
    }

    public function cancelChallenge(): void
    {
        $this->session->remove($this->getChallengeUserKey());
        $this->session->remove($this->getChallengeNameKey());
        $this->session->remove($this->getChallengeRememberKey());
        $this->cachedChallengeUser = null;
    }

    /**
     * The first configured challenge after $afterName (or the first of all) that
     * requires itself for $user.
     */
    private function nextRequiredChallenge(
        AuthenticatableInterface $user,
        ?string $afterName = null,
    ): ?LoginChallengeInterface {
        $challenges = $this->challenges;

        if ($afterName !== null) {
            $names = array_map(fn (LoginChallengeInterface $challenge): string => $challenge->getName(), $challenges);
            $position = array_search($afterName, $names, true);
            $challenges = $position === false ? [] : array_slice($challenges, $position + 1);
        }

        return array_find(
            $challenges,
            fn (LoginChallengeInterface $challenge): bool => $challenge->requiresChallenge($user),
        );
    }

    /**
     * Hold the user at $challenge: they are logged out of this guard and only
     * the pending user, challenge and remember flag are stored, under a fresh session ID.
     *
     * @throws AuthException
     */
    private function startChallenge(
        AuthenticatableInterface $user,
        LoginChallengeInterface $challenge,
        bool $remember,
    ): void {
        $this->ensureSessionAvailable();
        $endedImpersonation = $this->endImpersonation();
        $this->session->remove($this->getSessionKey());
        $this->cachedUser = null;
        $this->session->set($this->getChallengeUserKey(), $user->getAuthIdentifier());
        $this->session->set($this->getChallengeNameKey(), $challenge->getName());
        $this->session->set($this->getChallengeRememberKey(), $remember);
        $this->session->regenerate();
        $this->cachedChallengeUser = $user;
        $this->dispatchImpersonationStoppedEvent($endedImpersonation);
    }

    /**
     * @param array<string, mixed> $credentials
     * @param AuthenticatableInterface|null $user The user the credentials resolved to, when one did
     */
    private function dispatchFailedLoginEvent(
        #[SensitiveParameter] array $credentials,
        ?AuthenticatableInterface $user = null,
    ): void {
        // Every failed attempt counts toward the throttle, whether or not the user exists
        $this->loginThrottle?->recordFailure($this->name, $credentials, $user);

        $this->eventDispatcher?->dispatch(new FailedLoginEvent(
            credentials: $credentials,
            guard: $this->name,
        ));
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function login(
        AuthenticatableInterface $user,
        bool $remember = false,
    ): void {
        $endedImpersonation = $this->startSession($user);
        $this->cachedUser = $user;
        $this->dispatchImpersonationStoppedEvent($endedImpersonation);

        if ($remember) {
            $this->createRememberToken($user);
        }

        $this->dispatchLoginEvent($user, $remember);
    }

    /**
     * Store the user in the session under a fresh session ID (prevents fixation). An
     * impersonation in the session ends with it.
     *
     * @return ImpersonationStoppedEvent|null The event for the impersonation this ended, to be dispatched once the new user is cached
     *
     * @throws AuthException
     */
    private function startSession(
        AuthenticatableInterface $user,
    ): ?ImpersonationStoppedEvent {
        $this->ensureSessionAvailable();
        $endedImpersonation = $this->endImpersonation();
        $this->session->set($this->getSessionKey(), $user->getAuthIdentifier());
        $this->storeSessionVersion($user);
        $this->session->regenerate();

        return $endedImpersonation;
    }

    /**
     * Forget the impersonation in the session, when there is one, and describe it in the
     * event that reports its end. The two users come from the caches or the provider, never
     * from user(): that could end a stale session and log the administrator in by remember
     * cookie in the middle of somebody else's login. There is no event when the administrator
     * no longer exists.
     */
    private function endImpersonation(): ?ImpersonationStoppedEvent
    {
        if (!$this->session->has($this->getImpersonatorKey())) {
            return null;
        }

        $administrator = $this->cachedImpersonator ?? $this->loadImpersonator();
        $target = $this->cachedImpersonator !== null ? $this->cachedUser : $this->loadSessionUser();

        $this->forgetImpersonation();

        if ($administrator === null) {
            return null;
        }

        return new ImpersonationStoppedEvent(
            impersonator: $administrator,
            target: $target,
            guard: $this->name,
        );
    }

    private function loadSessionUser(): ?AuthenticatableInterface
    {
        $id = $this->session->get($this->getSessionKey());

        if ($id === null) {
            return null;
        }

        return $this->readFromPrimary(fn (): ?AuthenticatableInterface => $this->provider->retrieveById($id));
    }

    private function dispatchImpersonationStoppedEvent(
        ?ImpersonationStoppedEvent $event,
    ): void {
        if ($event !== null) {
            $this->eventDispatcher?->dispatch($event);
        }
    }

    /**
     * Copy the user's current session version into the session, or remove the stored
     * version for a user without one.
     */
    private function storeSessionVersion(
        AuthenticatableInterface $user,
    ): void {
        if ($user instanceof HasSessionVersionInterface) {
            $this->session->set($this->getSessionVersionKey(), $user->getSessionVersion());
        } else {
            $this->session->remove($this->getSessionVersionKey());
        }
    }

    private function dispatchLoginEvent(
        AuthenticatableInterface $user,
        bool $remember,
    ): void {
        $this->eventDispatcher?->dispatch(new LoginEvent(
            user: $user,
            guard: $this->name,
            remember: $remember,
        ));
    }

    /**
     * Issue a new remember token, expiring at $expiresAt (default: a full lifetime from now).
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    private function createRememberToken(
        AuthenticatableInterface $user,
        ?DateTimeImmutable $expiresAt = null,
    ): void {
        if (
            $this->cookieJar === null
            || $this->tokenManager === null
        ) {
            throw AuthException::rememberMeUnavailable($this->name);
        }

        $expiresAt ??= $this->tokenManager->expiresAt();

        $cookieValue = $this->rememberTokenStorage !== null
            ? $this->storeDeviceToken($user, $expiresAt, $this->tokenManager, $this->rememberTokenStorage)
            : $this->storeUserToken($user, $expiresAt, $this->tokenManager);

        $this->cookieJar->set(
            $this->getRememberCookieName(),
            $cookieValue,
            $this->tokenManager->timeUntil($expiresAt),
        );
    }

    /**
     * Store a token for this device only, returning the "selector:validator" cookie value.
     *
     * @throws RandomException
     */
    private function storeDeviceToken(
        AuthenticatableInterface $user,
        DateTimeImmutable $expiresAt,
        RememberTokenManager $tokenManager,
        RememberTokenStorageInterface $rememberTokenStorage,
    ): string {
        $selector = $tokenManager->generateSelector();
        $validator = $tokenManager->generate();

        $rememberTokenStorage->store(new RememberTokenRecord(
            guard: $this->name,
            userId: $user->getAuthIdentifier(),
            selector: $selector,
            validatorHash: $tokenManager->hash($validator),
            expiresAt: $expiresAt,
            userAgent: $this->currentUserAgent(),
        ));

        return $selector . ':' . $validator;
    }

    /**
     * Store the token in the user's single remember_token column, returning the "id|token" cookie value.
     *
     * @throws AuthException|RandomException
     */
    private function storeUserToken(
        AuthenticatableInterface $user,
        DateTimeImmutable $expiresAt,
        RememberTokenManager $tokenManager,
    ): string {
        $token = $tokenManager->generate();
        $hashedToken = $tokenManager->hash($token);

        $this->provider->updateRememberToken($user, $hashedToken, $expiresAt);

        if (
            $user->getRememberToken() !== $hashedToken
            || $user->getRememberTokenExpiresAt()?->getTimestamp() !== $expiresAt->getTimestamp()
        ) {
            throw AuthException::rememberTokenNotStored($this->name, $this->provider::class);
        }

        return $user->getAuthIdentifier() . '|' . $token;
    }

    /**
     * The requesting browser's User-Agent, stored with a device token to tell a user's devices apart.
     */
    private function currentUserAgent(): ?string
    {
        $userAgent = $this->currentRequest?->get()?->header('User-Agent');

        return ($userAgent === null || $userAgent === '')
            ? null
            : mb_substr($userAgent, 0, 255);
    }

    private function getSessionKey(): string
    {
        return 'auth_' . $this->name . '_user_id';
    }

    private function getSessionVersionKey(): string
    {
        return 'auth_' . $this->name . '_session_version';
    }

    private function getImpersonatorKey(): string
    {
        return 'auth_' . $this->name . '_impersonator_id';
    }

    private function getImpersonatorVersionKey(): string
    {
        return 'auth_' . $this->name . '_impersonator_version';
    }

    private function getChallengeUserKey(): string
    {
        return 'auth_' . $this->name . '_challenge_user_id';
    }

    private function getChallengeNameKey(): string
    {
        return 'auth_' . $this->name . '_challenge_name';
    }

    private function getChallengeRememberKey(): string
    {
        return 'auth_' . $this->name . '_challenge_remember';
    }

    private function getRememberCookieName(): string
    {
        return $this->rememberCookiePrefix . $this->name;
    }

    /**
     * Whether an HTTP request is being handled: the router says so before any
     * middleware runs, QueuedCookiesMiddleware records it for the guards built without one.
     */
    private function inRequest(): bool
    {
        return $this->activeRequest?->isActive() === true
            || $this->currentRequest?->get() !== null;
    }

    /**
     * @throws AuthException
     */
    private function assertSessionAvailable(): void
    {
        if (!$this->session->isAvailable()) {
            throw $this->sessionUnavailable();
        }
    }

    private function sessionUnavailable(): AuthException
    {
        return $this->inRequest()
            ? AuthException::middlewareNotRun($this->name, SessionMiddleware::class)
            : AuthException::noCurrentRequest($this->name);
    }

    /**
     * @throws AuthException
     */
    private function ensureSessionAvailable(): void
    {
        if (!$this->session->isAvailable()) {
            throw new AuthException(
                message: 'Session not started',
                context: 'SessionGuard requires an active session',
                suggestion: 'Ensure the session middleware is applied before authentication',
            );
        }
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function loginById(
        int|string $id,
    ): ?AuthenticatableInterface {
        $user = $this->readFromPrimary(fn (): ?AuthenticatableInterface => $this->provider->retrieveById($id));

        if ($user === null) {
            return null;
        }

        $this->login($user);

        return $user;
    }

    /**
     * @throws AuthException|InvalidDurationException|RandomException
     */
    public function logout(): void
    {
        $user = $this->user();
        $administrator = $this->cachedImpersonator;
        // The remember cookie belongs to the administrator while somebody is impersonated
        $account = $administrator ?? $user;

        if (
            $account !== null
            && $this->cookieJar !== null
            && $this->tokenManager !== null
        ) {
            $this->forgetRememberToken($account, $this->cookieJar);
        }

        $this->session->remove($this->getSessionKey());
        $this->session->remove($this->getSessionVersionKey());
        $this->forgetImpersonation();
        $this->cachedUser = null;
        $this->cancelChallenge();

        if ($account !== null) {
            // A new session ID, with the old session deleted, so the logged-out ID
            // cannot be reused (shared machines, planted session cookies)
            $this->session->regenerate(true);

            if ($administrator !== null) {
                $this->eventDispatcher?->dispatch(new ImpersonationStoppedEvent(
                    impersonator: $administrator,
                    target: $user,
                    guard: $this->name,
                ));
            }

            $this->dispatchLogoutEvent($account);
        }
    }

    /**
     * Revoke this device's remember token and delete its cookie. With per-device
     * storage the user's other devices stay remembered. A token still in the user
     * column from before the storage was installed is cleared too when this device's
     * cookie holds it; when another device holds it, the column is left alone.
     */
    private function forgetRememberToken(
        AuthenticatableInterface $user,
        CookieJarInterface $cookieJar,
    ): void {
        if (
            $this->rememberTokenStorage === null
            || $this->holdsUserToken($user)
        ) {
            $this->provider->updateRememberToken($user, null, null);
        }

        if ($this->rememberTokenStorage !== null) {
            $this->deleteDeviceToken($user, $cookieJar, $this->rememberTokenStorage);
        }

        $cookieJar->delete($this->getRememberCookieName());
    }

    private function deleteDeviceToken(
        AuthenticatableInterface $user,
        CookieJarInterface $cookieJar,
        RememberTokenStorageInterface $rememberTokenStorage,
    ): void {
        $selector = $this->ownDeviceSelector($user, $cookieJar, $rememberTokenStorage);

        if ($selector !== null) {
            $rememberTokenStorage->deleteBySelector($this->name, $selector);
        }
    }

    /**
     * The selector of this device's stored token, when the remember cookie holds one
     * issued to $user. A planted cookie naming another user's device yields null, so
     * it can neither revoke nor protect that device.
     */
    private function ownDeviceSelector(
        AuthenticatableInterface $user,
        CookieJarInterface $cookieJar,
        RememberTokenStorageInterface $rememberTokenStorage,
    ): ?string {
        $cookieValue = $cookieJar->get($this->getRememberCookieName());

        if (
            $cookieValue === null
            || str_contains($cookieValue, '|')
            || !str_contains($cookieValue, ':')
        ) {
            return null;
        }

        $selector = explode(':', $cookieValue, 2)[0];
        $record = $this->readFromPrimary(
            fn (): ?RememberTokenRecord => $rememberTokenStorage->findBySelector($this->name, $selector),
        );

        if (
            $record === null
            || (string) $record->userId !== (string) $user->getAuthIdentifier()
        ) {
            return null;
        }

        return $selector;
    }

    /**
     * End the user's other sessions and remember-me devices on this guard.
     *
     * Sessions: a user implementing HasSessionVersionInterface gets a new session
     * version, saved through the user persister of the guard's provider. Every session
     * holding the old version is logged out on its next request; the current session
     * is moved to the new version when it belongs to this user.
     *
     * Remember-me: with per-device storage, every device token of the user except this
     * device's is deleted. A token still in the user column from before the storage was
     * installed is ended too: when this device holds it, the device gets a device token
     * with the same expiry first; the column is then cleared (nothing is written when the
     * user has no column token). Without per-device storage, the user's single column
     * token is rotated when this device holds it (keeping its expiry), or cleared
     * otherwise, so no other device's cookie matches it again.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException|RandomException|UserPersisterException
     */
    #[Override]
    public function logoutOtherDevices(
        AuthenticatableInterface $user,
    ): void {
        $currentUser = $this->check() ? $this->user() : null;
        $sessionVersionKey = match (true) {
            $this->isSameUser($currentUser, $user) => $this->getSessionVersionKey(),
            $this->isSameUser($this->cachedImpersonator, $user) => $this->getImpersonatorVersionKey(),
            default => null,
        };

        if ($user instanceof HasSessionVersionInterface) {
            $this->changeSessionVersion($user, $sessionVersionKey);
        }

        if ($this->rememberTokenStorage !== null) {
            $this->rememberTokenStorage->deleteAllForUser(
                $this->name,
                $user->getAuthIdentifier(),
                $this->cookieJar === null
                    ? null
                    : $this->ownDeviceSelector($user, $this->cookieJar, $this->rememberTokenStorage),
            );
        }

        if (
            $this->rememberTokenStorage === null
            || $user->getRememberToken() !== null
        ) {
            $this->replaceUserToken($user);
        }

        $this->eventDispatcher?->dispatch(new OtherDevicesLoggedOutEvent(
            user: $user,
            guard: $this->name,
        ));
    }

    /**
     * @throws AuthException|ConfigNotFoundException|RandomException|UserPersisterException
     */
    private function changeSessionVersion(
        HasSessionVersionInterface $user,
        ?string $sessionVersionKey,
    ): void {
        if ($this->userPersisterResolver === null) {
            throw AuthException::sessionVersionUnpersistable($this->name);
        }

        $userPersister = $this->userPersisterResolver->forGuardProvider($this->name, $this->providerName);
        $version = bin2hex(random_bytes(16));

        $user->setSessionVersion($version);
        $userPersister->persist($user);

        if ($sessionVersionKey !== null) {
            $this->session->set($sessionVersionKey, $version);
        }
    }

    private function isSameUser(
        ?AuthenticatableInterface $session,
        AuthenticatableInterface $user,
    ): bool {
        return $session !== null
            && (string) $session->getAuthIdentifier() === (string) $user->getAuthIdentifier();
    }

    /**
     * Invalidate the single-column remember token on every other device: rotate it when
     * this device's "id|token" cookie holds it, otherwise clear it. With per-device
     * storage, the device that holds it gets a device token with the same expiry instead
     * of a rotated column token, and the column is cleared in both cases.
     *
     * @throws AuthException|InvalidDurationException|RandomException
     */
    private function replaceUserToken(
        AuthenticatableInterface $user,
    ): void {
        $expiresAt = $user->getRememberTokenExpiresAt();

        if (
            $expiresAt !== null
            && $this->holdsUserToken($user)
        ) {
            $this->createRememberToken($user, $expiresAt);

            if ($this->rememberTokenStorage === null) {
                return;
            }
        }

        $this->provider->updateRememberToken($user, null, null);
    }

    /**
     * Whether this device's remember cookie carries $user's current, unexpired column token.
     */
    private function holdsUserToken(
        AuthenticatableInterface $user,
    ): bool {
        if (
            $this->cookieJar === null
            || $this->tokenManager === null
        ) {
            return false;
        }

        $cookieValue = $this->cookieJar->get($this->getRememberCookieName());

        if (
            $cookieValue === null
            || !str_contains($cookieValue, '|')
        ) {
            return false;
        }

        [$id, $token] = explode('|', $cookieValue, 2);
        $storedHash = $user->getRememberToken();
        $expiresAt = $user->getRememberTokenExpiresAt();

        return $id === (string) $user->getAuthIdentifier()
            && $storedHash !== null
            && $expiresAt !== null
            && $this->tokenManager->validate($token, $storedHash)
            && !$this->tokenManager->hasExpired($expiresAt);
    }

    private function dispatchLogoutEvent(
        AuthenticatableInterface $user,
    ): void {
        $this->eventDispatcher?->dispatch(new LogoutEvent(
            user: $user,
            guard: $this->name,
        ));
    }

    public function getName(): string
    {
        return $this->name;
    }

    #[Override]
    public function reset(): void
    {
        $this->cachedUser = null;
        $this->cachedChallengeUser = null;
        $this->cachedImpersonator = null;
    }
}
