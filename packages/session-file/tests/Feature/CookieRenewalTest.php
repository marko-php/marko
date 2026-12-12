<?php

declare(strict_types=1);

namespace Marko\Session\File\Tests\Feature;

use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Http\TestClient;
use Psr\Clock\ClockInterface;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that
 * has a /write route (stores user = 7) and a /read route (returns it, or "null").
 */
function cookieRenewalProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "CookieRenewal$id";
    $base = sys_get_temp_dir() . "/marko-cookie-renewal-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/modules", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'session', 'session-file'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'require' => ['marko/session-file' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/shop/module.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        return [];
        PHP);
    file_put_contents("$src/RenewalController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Http\\Response;
        use Marko\\Session\\Contracts\\SessionInterface;

        readonly class RenewalController
        {
            public function __construct(
                private SessionInterface \$session,
            ) {}

            #[Get('/write')]
            public function write(): Response
            {
                \$this->session->set('user', 7);

                return new Response('written');
            }

            #[Get('/read')]
            public function read(): Response
            {
                return new Response((string) \$this->session->get('user', 'null'));
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by cookieRenewalProject(). Symlinks are unlinked, never followed.
 */
function cookieRenewalCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            cookieRenewalCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Session cookie renewal with the real module wiring', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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

        if ($this->base !== null) {
            cookieRenewalCleanup($this->base);
        }
    });

    it('keeps the session of a user who returns after the first cookie would have expired', function (): void {
        $this->base = cookieRenewalProject();
        $clock = new FakeClock('2026-03-02 12:00:00 UTC');
        $client = TestClient::boot($this->base);
        $client->application()->container->instance(ClockInterface::class, $clock);

        $client->get('/write');
        $firstExpiry = $client->cookieJar()[0]->expiresAt;

        $clock->travelTo('2026-03-02 13:40:00 UTC');
        $second = $client->get('/read');
        $secondExpiry = $client->cookieJar()[0]->expiresAt;

        $clock->travelTo('2026-03-02 14:10:00 UTC');
        $third = $client->get('/read');

        expect($firstExpiry)->toBe(strtotime('2026-03-02 14:00:00 UTC'))
            ->and($second->body())->toBe('7')
            ->and($secondExpiry)->toBe(strtotime('2026-03-02 15:40:00 UTC'))
            ->and($third->body())->toBe('7');
    });

    it(
        'keeps the session of a user active every 100 minutes past the first lifetime, with the real module wiring, a file session and a fake clock',
        function (): void {
            $this->base = cookieRenewalProject();
            $clock = new FakeClock('2026-03-02 12:00:00 UTC');
            $client = TestClient::boot($this->base);
            $client->application()->container->instance(ClockInterface::class, $clock);

            $client->get('/write');
            $bodies = [];

            foreach ([100, 200, 300] as $minutes) {
                $clock->travelTo('2026-03-02 12:00:00 UTC');
                $clock->travel("+$minutes minutes");
                $bodies[] = $client->get('/read')->body();
            }

            expect($bodies)->toBe(['7', '7', '7']);
        },
    );
});
