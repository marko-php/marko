<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Guard;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\AbilityScopedGuardInterface;
use Marko\Authentication\Contracts\StatelessGuardInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
use Marko\AuthenticationToken\Entity\PersonalAccessToken;
use Marko\AuthenticationToken\Event\TokenAuthenticationFailedEvent;
use Marko\AuthenticationToken\Event\TokenFailureReason;
use Marko\AuthenticationToken\Exceptions\StatelessGuardException;
use Marko\AuthenticationToken\Http\CurrentRequest;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Routing\Http\ActiveRequest;
use Marko\Routing\Http\Request;
use Override;
use Psr\Clock\ClockInterface;
use SensitiveParameter;

/**
 * Authenticates each request from its `Authorization: Bearer <token>` header
 * against the personal_access_tokens table: the token is hashed with SHA-256,
 * looked up, and rejected once its expiry has passed. The stored expires_at is
 * read in the database timezone (`database.timezone`, UTC by default).
 *
 * Stateless: attempt(), login(), loginById() and logout() throw a
 * StatelessGuardException. Issue and revoke tokens with TokenManager instead.
 *
 * An unknown, revoked or expired token dispatches one
 * TokenAuthenticationFailedEvent per request. A missing token and a
 * successful authentication dispatch nothing.
 *
 * The guard reads the request that TokenRequestMiddleware passed on, else the
 * one the router received (ActiveRequest), so it finds the user in any
 * middleware, on a 404 page and while a response is streamed. With neither
 * request (a command, a queue job, boot code) user() and id() throw an
 * AuthException, check() returns false and guest() returns true. Inside a
 * request it never throws: no token or a bad token is a guest.
 *
 * The user is loaded through the provider by the token's tokenable_id, and
 * accepted only when it is an instance of the token's tokenable_type (the
 * class it was issued for, or a subclass), so a token issued for one model
 * never authenticates a different model that shares its id.
 *
 * Abilities: a token issued with no abilities (`[]`, or a NULL column) or
 * with the `*` wildcard has the full authority of its user; otherwise it
 * grants exactly the abilities listed. The Gate, and so #[Can], denies any
 * ability the token does not grant (see AbilityScopedGuardInterface).
 *
 * Resettable: AuthManager caches this guard for the life of a worker, and its
 * reset() (run between requests) forgets the request, token and user resolved
 * last. The user is loaded once per request: user() and hasAbility() share it.
 */
class TokenGuard implements StatelessGuardInterface, AbilityScopedGuardInterface, ResettableInterface
{
    private const string BEARER_PREFIX = 'Bearer ';

    private const string WILDCARD_ABILITY = '*';

    /** The request the cached token was resolved for; a new request re-resolves. */
    private ?Request $resolvedFor = null;

    private bool $tokenResolved = false;

    private ?PersonalAccessToken $resolvedToken = null;

    /** Whether the user was loaded for the resolved token; null is a valid result. */
    private bool $userResolved = false;

    private ?AuthenticatableInterface $resolvedUser = null;

    /** The HTTP request a failure event was dispatched for, so each request reports at most one. */
    private ?Request $failureReportedFor = null;

    public function __construct(
        private readonly TokenRepositoryInterface $repository,
        private readonly CurrentRequest $currentRequest,
        private readonly ClockInterface $clock,
        private readonly DatabaseTimezoneConfig $databaseTimezoneConfig,
        public UserProviderInterface $provider {
            set {
                $this->provider = $value;
                $this->forgetUser();
            }
        },
        private readonly string $name = 'token',
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?ActiveRequest $activeRequest = null,
    ) {}

    /**
     * @throws AuthException
     */
    public function check(): bool
    {
        return $this->request() !== null
            && $this->user() !== null;
    }

    /**
     * @throws AuthException
     */
    public function guest(): bool
    {
        return !$this->check();
    }

    public function extractToken(): ?string
    {
        $header = $this->request()?->header('Authorization');

        if (
            $header === null
            || !str_starts_with($header, self::BEARER_PREFIX)
        ) {
            return null;
        }

        return substr($header, strlen(self::BEARER_PREFIX));
    }

    /**
     * @throws AuthException
     */
    public function user(): ?AuthenticatableInterface
    {
        if ($this->request() === null) {
            throw AuthException::noCurrentRequest($this->name);
        }

        $tokenEntity = $this->resolveTokenEntity();

        if ($tokenEntity === null) {
            return null;
        }

        if ($this->userResolved) {
            return $this->resolvedUser;
        }

        $user = $this->provider->retrieveById($tokenEntity->tokenableId);

        $this->userResolved = true;
        $this->resolvedUser = ($user !== null && is_a($user, $tokenEntity->tokenableType))
            ? $user
            : null;

        return $this->resolvedUser;
    }

    /**
     * @throws AuthException
     */
    public function id(): int|string|null
    {
        return $this->user()?->getAuthIdentifier();
    }

    /**
     * @throws StatelessGuardException
     */
    public function attempt(
        #[SensitiveParameter] array $credentials,
        bool $remember = false,
    ): bool {
        throw StatelessGuardException::forMethod(guard: $this->name, method: 'attempt');
    }

    /**
     * @throws StatelessGuardException
     */
    public function login(
        AuthenticatableInterface $user,
    ): void {
        throw StatelessGuardException::forMethod(guard: $this->name, method: 'login');
    }

    /**
     * @throws StatelessGuardException
     */
    public function loginById(
        int|string $id,
    ): ?AuthenticatableInterface {
        throw StatelessGuardException::forMethod(guard: $this->name, method: 'loginById');
    }

    /**
     * @throws StatelessGuardException
     */
    public function logout(): void
    {
        throw StatelessGuardException::forMethod(guard: $this->name, method: 'logout');
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getChallenge(): string
    {
        return 'Bearer';
    }

    /**
     * Forget the request, token and user resolved last, so a long-running
     * worker never holds a previous request's token or user between requests.
     */
    #[Override]
    public function reset(): void
    {
        $this->resolvedFor = null;
        $this->tokenResolved = false;
        $this->resolvedToken = null;
        $this->forgetUser();
        $this->failureReportedFor = null;
    }

    /**
     * Whether the current request's token grants the ability. A token with no
     * abilities (`[]` or NULL) or with `*` grants every ability; otherwise the
     * ability must be listed exactly. False without a valid token, when the
     * token's user cannot be loaded (the same cases where check() is false),
     * and for an abilities column that is not a JSON array (fail closed).
     *
     * @throws AuthException
     */
    public function hasAbility(
        string $ability,
    ): bool {
        $tokenEntity = $this->resolveTokenEntity();

        if (
            $tokenEntity === null
            || $this->user() === null
        ) {
            return false;
        }

        if ($tokenEntity->abilities === null) {
            return true;
        }

        $abilities = json_decode($tokenEntity->abilities, true);

        if (!is_array($abilities)) {
            return false;
        }

        if (
            $abilities === []
            || in_array(self::WILDCARD_ABILITY, $abilities, true)
        ) {
            return true;
        }

        return in_array($ability, $abilities, true);
    }

    /**
     * Forget the user loaded for the resolved token, so the provider is asked again.
     */
    private function forgetUser(): void
    {
        $this->userResolved = false;
        $this->resolvedUser = null;
    }

    /**
     * The request the guard reads: the one TokenRequestMiddleware passed on,
     * else the one the router received.
     */
    private function request(): ?Request
    {
        return $this->currentRequest->get() ?? $this->activeRequest?->get();
    }

    /**
     * Resolve the valid token entity for the current request, once per request.
     */
    private function resolveTokenEntity(): ?PersonalAccessToken
    {
        $request = $this->request();

        if (
            $this->tokenResolved
            && $this->resolvedFor === $request
        ) {
            return $this->resolvedToken;
        }

        $this->resolvedFor = $request;
        $this->tokenResolved = true;
        $this->resolvedToken = null;
        $this->forgetUser();
        $this->resolvedToken = $this->lookUpToken($request);

        return $this->resolvedToken;
    }

    private function lookUpToken(
        ?Request $request,
    ): ?PersonalAccessToken {
        $rawToken = $this->extractToken();

        if (
            $request === null
            || $rawToken === null
        ) {
            return null;
        }

        $token = $this->repository->findByToken(hash('sha256', $rawToken));

        if ($token === null) {
            $this->reportFailure($request, TokenFailureReason::Invalid, null);

            return null;
        }

        if (
            $token->expiresAt !== null
            && $this->databaseTimezoneConfig->parse(
                $token->expiresAt,
            ) < $this->clock->now()
        ) {
            $this->reportFailure($request, TokenFailureReason::Expired, $token->id);

            return null;
        }

        return $token;
    }

    private function reportFailure(
        Request $request,
        TokenFailureReason $reason,
        ?int $tokenId,
    ): void {
        $httpRequest = $this->activeRequest?->get() ?? $request;

        if ($this->failureReportedFor === $httpRequest) {
            return;
        }

        $this->failureReportedFor = $httpRequest;
        $this->eventDispatcher?->dispatch(new TokenAuthenticationFailedEvent(
            $this->name,
            $reason,
            $tokenId,
            $request->ip(),
        ));
    }
}
