<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\MissingUserProvider;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Exceptions\NoDriverException;
use Marko\Core\Application;
use Throwable;

describe('a project with no user provider binding', function (): void {
    beforeEach(function (): void {
        $this->app = null;
        $this->base = createIntegrationProject([
            'core',
            'clock',
            'config',
            'routing',
            'session',
            'session-file',
            'cache',
            'cache-array',
            'authentication',
        ]);
    });

    afterEach(function (): void {
        $this->app?->shutdown();
        removeIntegrationProject($this->base);
    });

    it(
        'throws an error naming the user provider interface when the default session guard has no user provider binding',
        function (): void {
            $this->app = Application::boot($this->base);
            $caught = null;

            try {
                $this->app->container->get(AuthManager::class)->guard();
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            expect($caught)->toBeInstanceOf(NoDriverException::class)
                ->and($caught->getMessage())->toContain(UserProviderInterface::class)
                ->and($caught->getSuggestion())->toContain('module.php')
                ->and($caught->getMessage())->not->toContain('marko/authentication-token')
                ->and($caught->getContext())->not->toContain('marko/authentication-token')
                ->and($caught->getSuggestion())->not->toContain('marko/authentication-token');
        },
    );
});
