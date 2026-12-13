<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\CookieJarInterface;
use Marko\Authentication\Contracts\EmailVerifierInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\PasswordConfirmationInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\PasswordResetBrokerInterface;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Contracts\PasswordVerifierInterface;
use Marko\Authentication\Contracts\PrimaryReadScopeInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Cookie\RequestCookieJar;
use Marko\Authentication\Database\Connection\DatabasePrimaryReadScope;
use Marko\Authentication\Database\Repository\DatabasePasswordResetTokenRepository;
use Marko\Authentication\EmailVerification\EmailVerifier;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Guard\GuardDriverRegistry;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\Hashing\HashManagerPasswordHasher;
use Marko\Authentication\Hashing\PasswordVerifier;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Authentication\Middleware\GuestMiddleware;
use Marko\Authentication\Middleware\QueuedCookiesMiddleware;
use Marko\Authentication\PasswordConfirmation\PasswordConfirmation;
use Marko\Authentication\PasswordReset\CachePasswordResetTokenRepository;
use Marko\Authentication\PasswordReset\PasswordResetBroker;
use Marko\Authentication\Throttle\LoginThrottle;
use Marko\Authentication\Throttle\NullLoginThrottle;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\Session\Contracts\SessionInterface;
use Time\Duration;

// Whether a module is installed, for defaults a sibling package replaces when present.
$moduleLoaded = static fn (ContainerInterface $container, string $name): bool => $container->has(
    ModuleRepositoryInterface::class,
)
    && array_any(
        $container->get(ModuleRepositoryInterface::class)->all(),
        fn (ModuleManifest $module): bool => $module->name === $name,
    );

return [
    // Load after the session drivers so QueuedCookiesMiddleware runs inside SessionMiddleware.
    'sequence' => [
        'after' => ['marko/session-file', 'marko/session-database'],
    ],
    'bindings' => [
        PasswordHasherInterface::class => function (ContainerInterface $container) use ($moduleLoaded): PasswordHasherInterface {
            // With marko/hashing loaded, its driver config (HASH_DRIVER) governs login passwords too
            if ($moduleLoaded($container, 'marko/hashing')) {
                return $container->get(HashManagerPasswordHasher::class);
            }

            return $container->get(BcryptPasswordHasher::class);
        },
        // The guard and QueuedCookiesMiddleware must share one jar so queued cookies reach the response.
        CookieJarInterface::class => function (ContainerInterface $container): CookieJarInterface {
            return $container->get(RequestCookieJar::class);
        },
        // Apps bind UserPersisterInterface, ResetLinkNotifierInterface and VerificationNotifierInterface themselves:
        // only they know how to save their user entity and what the emails say.
        EmailVerifierInterface::class => EmailVerifier::class,
        PasswordResetBrokerInterface::class => PasswordResetBroker::class,
        // Reset tokens live in the cache unless marko/authentication-database is installed. Its repository is
        // chosen here, not bound in its own module.php, because two vendor modules binding one interface is a
        // binding conflict. An app module binding the interface still overrides both.
        PasswordResetTokenRepositoryInterface::class => function (
            ContainerInterface $container,
        ) use ($moduleLoaded): PasswordResetTokenRepositoryInterface {
            if ($moduleLoaded($container, 'marko/authentication-database')) {
                return $container->get(DatabasePasswordResetTokenRepository::class);
            }

            return $container->get(CachePasswordResetTokenRepository::class);
        },
        PasswordVerifierInterface::class => PasswordVerifier::class,
        PasswordConfirmationInterface::class => PasswordConfirmation::class,
        IntendedUrlInterface::class => IntendedUrl::class,
        GuardInterface::class => function (ContainerInterface $container): GuardInterface {
            return $container->get(AuthManager::class)->guard();
        },
        // Counts failed logins in the cache. A missing cache driver only fails when a
        // login is attempted, so guards that never call attempt() keep working. The
        // client identity comes from marko/ratelimiter when it is installed.
        LoginThrottleInterface::class => function (ContainerInterface $container): LoginThrottleInterface {
            if (!$container->get(AuthConfig::class)->throttleEnabled()) {
                return new NullLoginThrottle();
            }

            return $container->get(LoginThrottle::class);
        },
    ],
    'arguments' => [
        BcryptPasswordHasher::class => [
            'cost' => fn (ContainerInterface $container): int => $container->get(AuthConfig::class)->bcryptCost(),
        ],
        LoginThrottle::class => [
            'cache' => fn (ContainerInterface $container): ?CacheInterface => $container->has(CacheInterface::class)
                ? $container->get(CacheInterface::class)
                : null,
            'maxAttempts' => fn (ContainerInterface $container): int => $container
                ->get(AuthConfig::class)
                ->throttleMaxAttempts(),
            'decay' => fn (ContainerInterface $container): Duration => $container
                ->get(AuthConfig::class)
                ->throttleDecay(),
            'lockout' => fn (ContainerInterface $container): Duration => $container
                ->get(AuthConfig::class)
                ->throttleLockout(),
            'maxLockout' => fn (ContainerInterface $container): Duration => $container
                ->get(AuthConfig::class)
                ->throttleMaxLockout(),
            'rateLimitKeyResolver' => fn (ContainerInterface $container): ?RateLimitKeyResolverInterface => $container
                ->has(RateLimitKeyResolverInterface::class)
                ? $container->get(RateLimitKeyResolverInterface::class)
                : null,
        ],
        // Per-device remember-me tokens are used when a module (e.g. marko/authentication-database)
        // binds RememberTokenStorageInterface; without one, session guards fall back to the user
        // provider's single remember_token column. The session is optional because only session
        // guards need it; an API with token guards only runs without a session driver.
        AuthManager::class => [
            'session' => fn (ContainerInterface $container): ?SessionInterface => $container
                ->has(SessionInterface::class)
                ? $container->get(SessionInterface::class)
                : null,
            'rememberTokenStorage' => fn (ContainerInterface $container): ?RememberTokenStorageInterface => $container
                ->has(RememberTokenStorageInterface::class)
                ? $container->get(RememberTokenStorageInterface::class)
                : null,
            'primaryReadScope' => function (ContainerInterface $container) use ($moduleLoaded): ?PrimaryReadScopeInterface {
                if ($container->has(PrimaryReadScopeInterface::class)) {
                    return $container->get(PrimaryReadScopeInterface::class);
                }

                if ($moduleLoaded($container, 'marko/authentication-database')) {
                    return $container->get(DatabasePrimaryReadScope::class);
                }

                if (
                    $moduleLoaded($container, 'marko/database-readwrite')
                    && $container->get(ConfigRepositoryInterface::class)->has('database.driver')
                    && $container->get(ConfigRepositoryInterface::class)->get('database.driver') === 'readwrite'
                ) {
                    throw AuthException::primaryReadScopeMissing();
                }

                return null;
            },
        ],
        // A guest is sent to the configured login page. The URL is remembered only when a session driver is
        // installed: IntendedUrlInterface is always bound, but needs a SessionInterface, so a token-only app
        // gets null instead of a "No session driver installed" error.
        AuthMiddleware::class => [
            'redirectTo' => fn (ContainerInterface $container): string => $container
                ->get(AuthConfig::class)
                ->loginRedirect(),
            'intendedUrl' => fn (ContainerInterface $container): ?IntendedUrlInterface => $container->has(
                SessionInterface::class,
            )
                ? $container->get(IntendedUrlInterface::class)
                : null,
        ],
        GuestMiddleware::class => [
            'redirectTo' => fn (ContainerInterface $container): string => $container
                ->get(AuthConfig::class)
                ->homeRedirect(),
        ],
        // Only the session driver packages bind a SessionInterface. Without one there are no sessions for a reset
        // to end, and the broker would otherwise build its session guards and fail.
        PasswordResetBroker::class => [
            'authManager' => fn (ContainerInterface $container): ?AuthManager => $container->has(
                SessionInterface::class,
            )
                ? $container->get(AuthManager::class)
                : null,
        ],
        RememberTokenManager::class => [
            'lifetime' => fn (ContainerInterface $container): Duration => $container
                ->get(AuthConfig::class)
                ->rememberLifetime(),
        ],
    ],
    'singletons' => [
        AuthManager::class,
        // Drivers registered from module boot callbacks must reach the AuthManager.
        GuardDriverRegistry::class,
        GuardInterface::class,
        RequestCookieJar::class,
        CookieJarInterface::class,
        RememberTokenManager::class,
        CurrentRequest::class,
        LoginThrottleInterface::class,
    ],
    'globalMiddleware' => [
        QueuedCookiesMiddleware::class,
    ],
];
