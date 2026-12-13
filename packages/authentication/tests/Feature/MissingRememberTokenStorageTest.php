<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\MissingRememberTokenStorage;

use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Exceptions\NoDriverException;
use Marko\Core\Application;
use Throwable;

describe('a project with no remember token storage binding', function (): void {
    beforeEach(function (): void {
        $this->app = null;
        $this->base = createIntegrationProject([
            'core',
            'cli',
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

    it('suggests marko/authentication-database when no remember token storage is bound', function (): void {
        $this->app = Application::boot($this->base);

        $caught = null;

        try {
            runIntegrationCommand($this->app, 'auth:clear-tokens', ['--no-interaction']);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        expect($caught)->toBeInstanceOf(NoDriverException::class)
            ->and($caught->getMessage())->toContain(RememberTokenStorageInterface::class)
            ->and($caught->getSuggestion())->toContain('composer require marko/authentication-database')
            ->and($caught->getSuggestion())->toContain('marko db:migrate');
    });
});
