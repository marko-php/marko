<?php

declare(strict_types=1);

namespace Marko\Security\Tests\Feature;

use Marko\Core\Application;
use Marko\Session\Exceptions\NoDriverException;
use Marko\Testing\Http\TestClient;

const SECURITY_BOOT_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
    'ENCRYPTION_KEY',
];

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the routes of the checks. No encryption package is linked and no key is set,
 * so only what marko/security needs itself is installed.
 *
 * @return string the project base path
 */
function securityBootProject(
    bool $withSessionDriver = true,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-security-boot-' . bin2hex(random_bytes(6));
    $namespace = 'SecurityBoot' . bin2hex(random_bytes(6));
    $packages = ['core', 'clock', 'config', 'routing', 'security', 'session'];

    if ($withSessionDriver) {
        $packages[] = 'session-file';
    }

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/boot/src", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/app/boot/composer.json",
        json_encode([
            'name' => 'app/boot',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents("$base/app/boot/src/BootController.php", securityBootController($namespace));

    return $base;
}

function securityBootController(
    string $namespace,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Attributes\\Post;
        use Marko\\Routing\\Http\\Request;
        use Marko\\Routing\\Http\\Response;
        use Marko\\Security\\Contracts\\CsrfTokenManagerInterface;
        use Marko\\Session\\Contracts\\SessionInterface;

        readonly class BootController
        {
            public function __construct(
                private CsrfTokenManagerInterface \$csrfTokenManager,
                private SessionInterface \$session,
            ) {}

            #[Get('/')]
            public function home(): Response
            {
                return new Response('Home');
            }

            #[Post('/contact')]
            public function submit(): Response
            {
                return new Response('Submitted');
            }

            #[Get('/token')]
            public function token(): Response
            {
                return new Response(\$this->csrfTokenManager->get());
            }

            #[Get('/store-token')]
            public function store(
                Request \$request,
            ): Response {
                \$this->session->set('_csrf_token', (string) \$request->query('token'));

                return new Response('Stored');
            }
        }
        PHP;
}

/**
 * Delete a project built by securityBootProject(). Symlinks are unlinked, never followed.
 */
function securityBootCleanup(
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
            securityBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A token as an older version stored it: base64 of a JSON object holding iv, value and tag,
 * each base64 of random bytes.
 */
function securityBootOldFormatToken(): string
{
    return base64_encode(json_encode([
        'iv' => base64_encode(random_bytes(12)),
        'value' => base64_encode(random_bytes(32)),
        'tag' => base64_encode(random_bytes(16)),
    ], JSON_THROW_ON_ERROR));
}

describe('marko/security with only a session driver', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (SECURITY_BOOT_ENV_KEYS as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            securityBootCleanup($this->base);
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

    it('serves a GET route with a session driver and no encryption driver', function (): void {
        $this->base = securityBootProject();
        $this->app = Application::boot($this->base);

        $response = TestClient::forApplication($this->app)->get('/');

        expect($response->status())->toBe(200)
            ->and($response->body())->toBe('Home');
    });

    it('refuses a POST without a token with no encryption driver installed', function (): void {
        $this->base = securityBootProject();
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $without = $client->post('/contact');
        $empty = $client->post('/contact', ['_token' => '']);

        expect($without->status())->toBe(419)
            ->and($empty->status())->toBe(419);
    });

    it('accepts a POST with the token from the session with no encryption driver installed', function (): void {
        $this->base = securityBootProject();
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $token = $client->get('/token')->body();
        $response = $client->post('/contact', ['_token' => $token]);

        expect($response->status())->toBe(200)
            ->and($response->body())->toBe('Submitted');
    });

    it('accepts a form that was open during the upgrade', function (): void {
        $this->base = securityBootProject();
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);
        $oldToken = securityBootOldFormatToken();

        $client->get('/store-token', ['token' => $oldToken]);
        $response = $client->post('/contact', ['_token' => $oldToken]);
        $afterwards = $client->get('/token')->body();

        expect($response->status())->toBe(200)
            ->and($afterwards)->toBe($oldToken);
    });

    it('fails loudly when no session driver is installed', function (): void {
        $this->base = securityBootProject(withSessionDriver: false);
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        expect(fn () => $client->get('/'))->toThrow(NoDriverException::class);
    });
});
