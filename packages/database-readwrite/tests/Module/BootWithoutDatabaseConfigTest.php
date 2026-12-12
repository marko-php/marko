<?php

declare(strict_types=1);

namespace Marko\Database\ReadWrite\Tests\Module;

use Marko\Core\Application;
use Marko\Core\Module\ModuleManifest;

describe('boot without config/database.php', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->project = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->project !== null) {
            removeIntegrationProject($this->project);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('boots in an app without config/database.php', function (): void {
        $this->project = createIntegrationProject(['core', 'clock', 'config', 'database', 'database-readwrite']);
        $this->app = Application::boot($this->project);

        expect(array_map(
            static fn (ModuleManifest $module): string => $module->name,
            $this->app->modules,
        ))->toContain('marko/database-readwrite');
    });
});
