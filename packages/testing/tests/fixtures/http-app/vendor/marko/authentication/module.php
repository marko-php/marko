<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\CookieJarInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Cookie\RequestCookieJar;
use Marko\Authentication\Guard\GuardDriverRegistry;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\Http\CurrentRequest;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Authentication\Middleware\QueuedCookiesMiddleware;
use Marko\Authentication\Throttle\LoginThrottle;
use Marko\Authentication\Throttle\NullLoginThrottle;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\UserProviderResolver;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\RateLimiter\Contracts\RateLimitKeyResolverInterface;
use Marko\Session\Contracts\SessionInterface;
use Psr\Clock\ClockInterface;

return [
    // Load after the session drivers so QueuedCookiesMiddleware runs inside SessionMiddleware.
    'sequence' => [
        'after' => ['marko/session-file', 'marko/session-database'],
    ],
    'bindings' => [
        PasswordHasherInterface::class => function (ContainerInterface $container): PasswordHasherInterface {
            $config = $container->get(AuthConfig::class);

            return new BcryptPasswordHasher(
                cost: $config->bcryptCost(),
            );
        },
        RememberTokenManager::class => function (ContainerInterface $container): RememberTokenManager {
            return new RememberTokenManager(
                clock: $container->get(ClockInterface::class),
                lifetime: $container->get(AuthConfig::class)->rememberLifetime(),
            );
        },
        // The guard and QueuedCookiesMiddleware must share one jar so queued cookies reach the response.
        CookieJarInterface::class => function (ContainerInterface $container): CookieJarInterface {
            return $container->get(RequestCookieJar::class);
        },
        AuthManager::class => function (ContainerInterface $container): AuthManager {
            return new AuthManager(
                config: $container->get(AuthConfig::class),
                session: $container->get(SessionInterface::class),
                providerResolver: $container->get(UserProviderResolver::class),
                eventDispatcher: $container->get(EventDispatcherInterface::class),
                cookieJar: $container->get(CookieJarInterface::class),
                rememberTokenManager: $container->get(RememberTokenManager::class),
                objectFactory: $container->get(ObjectFactoryInterface::class),
                guardDriverRegistry: $container->get(GuardDriverRegistry::class),
                loginThrottle: $container->get(LoginThrottleInterface::class),
                rememberTokenStorage: $container->has(RememberTokenStorageInterface::class)
                    ? $container->get(RememberTokenStorageInterface::class)
                    : null,
                currentRequest: $container->get(CurrentRequest::class),
            );
        },
        IntendedUrlInterface::class => IntendedUrl::class,
        GuardInterface::class => function (ContainerInterface $container): GuardInterface {
            return $container->get(AuthManager::class)->guard();
        },
        // Counts failed logins in the cache. A missing cache driver only fails when a
        // login is attempted, so guards that never call attempt() keep working. The
        // client identity comes from marko/ratelimiter when it is installed.
        LoginThrottleInterface::class => function (ContainerInterface $container): LoginThrottleInterface {
            $config = $container->get(AuthConfig::class);

            if (!$config->throttleEnabled()) {
                return new NullLoginThrottle();
            }

            return new LoginThrottle(
                cache: $container->has(CacheInterface::class) ? $container->get(CacheInterface::class) : null,
                clock: $container->get(ClockInterface::class),
                currentRequest: $container->get(CurrentRequest::class),
                maxAttempts: $config->throttleMaxAttempts(),
                decay: $config->throttleDecay(),
                lockout: $config->throttleLockout(),
                maxLockout: $config->throttleMaxLockout(),
                rateLimitKeyResolver: $container->has(RateLimitKeyResolverInterface::class)
                    ? $container->get(RateLimitKeyResolverInterface::class)
                    : null,
            );
        },
    ],
    'singletons' => [
        AuthManager::class,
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
