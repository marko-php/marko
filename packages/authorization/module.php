<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authorization\Config\AuthorizationConfig;
use Marko\Authorization\Contracts\GateInterface;
use Marko\Authorization\Discovery\GateHookCacheContributor;
use Marko\Authorization\Gate;
use Marko\Authorization\GateHookRegistry;
use Marko\Authorization\Middleware\AuthorizationMiddleware;
use Marko\Authorization\PolicyRegistry;
use Marko\Core\Container\ContainerInterface;

// Called with the container; returns a closure that asks for the guard at every check.
// Not named $guard: this file is loaded with a plain require, so the variable lands in the caller's scope.
$authorizationGuard = fn (ContainerInterface $container): Closure => fn (): GuardInterface => $container
    ->get(AuthManager::class)
    ->guard($container->get(AuthorizationConfig::class)->defaultGuard());

return [
    // SessionMiddleware is registered globally by the session drivers; it must run first.
    'sequence' => [
        'after' => ['marko/session-file', 'marko/session-database'],
    ],
    'bindings' => [
        GateInterface::class => Gate::class,
    ],
    'arguments' => [
        // Lazy: each value is itself a closure, so the Gate is built only when a route with #[Can] is matched.
        // Authentication is checked against the same guard the Gate authorizes with. Both ask for it per check.
        AuthorizationMiddleware::class => [
            'gate' => fn (ContainerInterface $container): Closure => fn (): GateInterface => $container->get(
                GateInterface::class,
            ),
            'guard' => $authorizationGuard,
        ],
        Gate::class => [
            'guard' => $authorizationGuard,
        ],
    ],
    'singletons' => [
        PolicyRegistry::class,
        // Shared: hooks are discovered (or read from the cache) once per process and built once per reset.
        GateHookRegistry::class,
        GateInterface::class,
        AuthorizationMiddleware::class,
    ],
    'discovery' => [
        GateHookCacheContributor::class,
    ],
    'globalMiddleware' => [
        AuthorizationMiddleware::class,
    ],
];
