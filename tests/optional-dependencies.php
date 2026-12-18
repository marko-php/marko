<?php

declare(strict_types=1);

/**
 * Uses of another package that are optional on purpose (see UndeclaredDependenciesTest).
 *
 * 'marko/x' => ['vendor/y' => reason marko/x works without vendor/y]
 *
 * Every listed package must also be in the `suggest` of marko/x. An entry that is no longer
 * used, or that marko/x now requires, fails the test, so this list only ever shrinks to what
 * is still true.
 */
return [
    'marko/admin-panel' => [
        'marko/log' => 'A failed dashboard widget is logged only when the container has a logger.',
    ],
    'marko/authentication' => [
        'marko/hashing' => 'Only HashManagerPasswordHasher uses it; it is bound when marko/hashing is loaded, else the built-in bcrypt hasher is used.',
        'marko/authentication-database' => 'The primary read scope is taken from it only when the module is loaded; a require would be a cycle.',
    ],
    'marko/broadcasting-amphp' => [
        'marko/pubsub-pgsql' => 'Only checked with instanceof, to read the Postgres payload limit when that driver is the publisher.',
    ],
    'marko/core' => [
        'marko/env' => 'The .env file is loaded only when EnvLoader exists.',
        'marko/routing' => 'HTTP requests are handled only when RoutingBootstrapper exists; a console-only app does not need it.',
    ],
    'marko/database' => [
        'marko/encryption' => 'Only #[Encrypted] columns use it; the exception import is for @throws.',
        'marko/routing' => 'Only #[BindEntity] needs it, to resolve a route parameter.',
    ],
    'marko/devserver' => [
        'marko/pubsub' => 'pubsub:listen is started only when the container has a subscriber.',
        'marko/amphp' => 'pubsub:listen is started only when the container has a message handler.',
    ],
    'marko/filesystem-local' => [
        'marko/routing' => 'Only the signed URL code uses it.',
        'marko/config' => 'Only the signed URL code uses it, and that code needs marko/routing, which requires marko/config.',
    ],
    'marko/health' => [
        'marko/filesystem' => 'FilesystemHealthCheck runs only when the app lists it in health.checks (none run by default).',
        'marko/database' => 'DatabaseHealthCheck runs only when the app lists it in health.checks (none run by default).',
        'marko/cache' => 'CacheHealthCheck runs only when the app lists it in health.checks (none run by default).',
    ],
    'marko/inertia' => [
        'marko/log' => 'An unusable SSR answer is logged only when the container has a logger.',
    ],
    'marko/mail' => [
        'marko/view' => 'Only a message with a template asks for it.',
    ],
    'marko/mcp' => [
        'marko/database' => 'Only the query_database tool uses it, and the tool is left out when the container cannot build its connection.',
    ],
    'marko/notification' => [
        'marko/queue' => 'The queue is used only when the container has one.',
        'marko/mail' => 'The mail channel is wired only when the container has a mailer.',
        'marko/database' => 'The database channel is wired only when the container has a connection.',
    ],
    'marko/page-cache' => [
        'marko/page-cache-entity' => 'Only a class name, to check at boot whether the bridge is installed; a require would be a cycle.',
    ],
    'marko/queue' => [
        'marko/cache' => 'Only unique job locks and the cache restart signal use it; the default restart signal is a file.',
    ],
    'marko/routing' => [
        'marko/filesystem' => 'Only FilesystemFileSource uses it.',
        'marko/errors' => 'Only the error reporters of routing.error_reporters use it (none are configured by default); a configured one without it fails loudly.',
    ],
    'marko/scheduler' => [
        'marko/cache' => 'Only LockTaskMutex uses it; it is not bound by default (FileTaskMutex is), an app that wants it binds it.',
    ],
    'marko/security' => [
        'marko/authentication' => 'Only the observers of its login, logout and impersonation events use it, and those never fire without it.',
    ],
    'marko/sse' => [
        'marko/pubsub' => 'Only pub/sub-driven streams use it.',
    ],
    'marko/testing' => [
        'marko/database' => 'Only TestDatabase and the database traits use it.',
        'marko/ratelimiter' => 'Only FakeRateLimiter uses it.',
        'pestphp/pest' => 'Only the Pest expectations use it; the fakes work without it.',
        'phpunit/phpunit' => 'Only TestCase and the assertions use it; Pest installs it.',
    ],
    'marko/vite' => [
        'marko/view' => 'Only the template functions use it.',
    ],
    'marko/webhook' => [
        'marko/cache' => 'Only webhook.replay_protection uses it.',
    ],
];
