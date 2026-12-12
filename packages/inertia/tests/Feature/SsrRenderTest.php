<?php

declare(strict_types=1);

namespace Marko\Inertia\Tests\Feature\SsrRender;

use Marko\Core\Environment\AppEnvironment;
use Marko\Inertia\Exceptions\SsrException;
use Marko\Inertia\Ssr\CurlSsrTransport;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Http\TestClient;
use RuntimeException;

const SSR_RENDER_PACKAGES = [
    'clock',
    'config',
    'core',
    'inertia',
    'routing',
    'session',
    'session-file',
    'validation',
    'vite',
];

const SSR_RENDER_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
    'INERTIA_SSR_ENABLED',
    'INERTIA_SSR_URL',
    'VITE_USE_DEV_SERVER',
    'VITE_ENTRY',
];

/**
 * Inertia's server answers only POST /render. Every other request gets status 200 and NOT_FOUND. The page
 * comes back as "SSR {component}" in the body.
 */
const SSR_RENDER_ROUTER = <<<'PHP'
    <?php

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

    header('Content-Type: application/json');

    if (
        $_SERVER['REQUEST_METHOD'] === 'POST'
        && $path === '/render'
    ) {
        $page = json_decode(file_get_contents('php://input'), true);
        $component = $page['component'] ?? '';

        if ($component === 'Broken') {
            http_response_code(500);
            echo json_encode(['error' => 'boom', 'component' => $component, 'type' => 'render']);

            return;
        }

        $heads = [
            'Untitled' => ['<meta name="a" content="b">'],
            'UppercaseTitle' => ['<TITLE>From SSR</TITLE>', '<meta name="a" content="b">'],
            'AttributeTitle' => ['<title inertia>From SSR</title>', '<meta name="a" content="b">'],
            'TitleLikeElement' => ['<titles>From SSR</titles>', '<meta name="a" content="b">'],
        ];
        $head = $heads[$component] ?? ['<title>From SSR</title>', '<meta name="a" content="b">'];

        echo json_encode([
            'head' => $head,
            'body' => '<div id="app">SSR ' . $component . '</div>',
        ]);

        return;
    }

    echo json_encode(['status' => 'NOT_FOUND', 'timestamp' => 1700000000000]);
    PHP;

/**
 * A project in a temp folder with the Inertia packages symlinked in and one app module whose controller
 * renders the Dashboard page. It has no config/inertia.php: the shipped one is used.
 *
 * @return string the project path
 */
function ssrRenderProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "SsrRender$id";
    $base = sys_get_temp_dir() . "/marko-inertia-ssr-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/ssr/src", 0755, true);
    mkdir("$base/public/build/.vite", 0755, true);

    foreach (SSR_RENDER_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/ssr/composer.json", json_encode([
        'name' => 'app/ssr',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents(
        "$base/public/build/.vite/manifest.json",
        '{"resources/js/app.js": {"file": "assets/app.123.js", "isEntry": true}}',
    );
    file_put_contents("$base/app/ssr/src/DashboardController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Inertia\\Inertia;
        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Http\\Request;
        use Marko\\Routing\\Http\\Response;

        readonly class DashboardController
        {
            public function __construct(
                private Inertia \$inertia,
            ) {}

            #[Get('/dashboard')]
            public function index(
                Request \$request,
            ): Response {
                return \$this->inertia->render(\$request, 'Dashboard');
            }

            #[Get('/page/{component}')]
            public function page(
                Request \$request,
                string \$component,
            ): Response {
                return \$this->inertia->render(\$request, \$component);
            }
        }

        PHP);

    return $base;
}

function ssrRenderCleanup(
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
            ssrRenderCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Starts PHP's built-in server on a free loopback port, routing every request to the SSR router.
 *
 * @return array{process: resource, port: int, router: string}
 */
function startSsrRenderServer(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $router = sys_get_temp_dir() . '/marko-inertia-ssr-router-' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($router, SSR_RENDER_ROUTER);

    $environment = array_filter(
        getenv(),
        static fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $environment,
    );

    // Connection attempts are refused until the server is listening; those warnings are expected.
    set_error_handler(static fn (): bool => true);

    try {
        for ($attempt = 0; $attempt < 250; $attempt++) {
            $connection = fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return ['process' => $process, 'port' => $port, 'router' => $router];
            }

            usleep(20_000);
        }
    } finally {
        restore_error_handler();
    }

    proc_terminate($process);
    unlink($router);

    throw new RuntimeException("The SSR test server did not start on port $port.");
}

/**
 * @param array{process: resource, port: int, router: string} $server
 */
function stopSsrRenderServer(
    array $server,
): void {
    proc_terminate($server['process']);
    proc_close($server['process']);
    unlink($server['router']);
}

beforeEach(function (): void {
    $this->paths = [];
    $this->server = null;
    $this->savedEnv = [];

    foreach (SSR_RENDER_ENV_KEYS as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    $this->startProject = function (): array {
        $this->server = startSsrRenderServer();
        $port = $this->server['port'];

        foreach ([
            'APP_ENV' => 'production',
            'INERTIA_SSR_ENABLED' => 'true',
            'INERTIA_SSR_URL' => "http://127.0.0.1:$port",
            'VITE_USE_DEV_SERVER' => 'false',
            'VITE_ENTRY' => 'resources/js/app.js',
        ] as $key => $value) {
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }

        $base = ssrRenderProject();
        $this->paths[] = $base;

        return ['base' => $base, 'port' => $port];
    };
});

afterEach(function (): void {
    if ($this->server !== null) {
        stopSsrRenderServer($this->server);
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

    foreach ($this->paths as $path) {
        ssrRenderCleanup($path);
    }
});

it('renders through a real HTTP server with the shipped config', function (): void {
    ['base' => $base] = ($this->startProject)();

    $response = TestClient::boot($base)->get('/dashboard');
    $body = $response->body();

    expect($response->status())->toBe(200)
        ->and($body)->toContain('<title>From SSR</title>')
        ->toContain('<meta name="a" content="b">')
        ->toContain('<div id="app">SSR Dashboard</div>')
        ->not->toContain('data-page="app"');
})->skip(
    !function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

it('shows the title of the rendered head instead of the default one', function (string $component): void {
    ['base' => $base] = ($this->startProject)();

    $body = TestClient::boot($base)->get("/page/$component")->body();

    expect($body)->toContain('From SSR</')
        ->and(preg_match_all('/<title[\s>]/i', $body))->toBe(1)
        ->and($body)->not->toContain('Marko + Inertia');
})->with([
    'lowercase' => ['Dashboard'],
    'uppercase' => ['UppercaseTitle'],
    'with an attribute' => ['AttributeTitle'],
])->skip(
    !function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

it('keeps the default title when the rendered head has none', function (string $component): void {
    ['base' => $base] = ($this->startProject)();

    $body = TestClient::boot($base)->get("/page/$component")->body();

    expect($body)->toContain('<title>Marko + Inertia</title>')
        ->and(preg_match_all('/<title[\s>]/i', $body))->toBe(1)
        ->and($body)->toContain('<div id="app">SSR ' . $component . '</div>');
})->with([
    'no title' => ['Untitled'],
    'an element whose name starts with title' => ['TitleLikeElement'],
])->skip(
    !function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

it('reports a render that the server answered with status 500', function (): void {
    ['base' => $base, 'port' => $port] = ($this->startProject)();
    $errorLog = sys_get_temp_dir() . '/marko-inertia-ssr-' . bin2hex(random_bytes(6)) . '.log';
    $this->paths[] = $errorLog;
    $previous = ini_set('error_log', $errorLog);

    try {
        $response = TestClient::boot($base)->get('/page/Broken');
    } finally {
        ini_set('error_log', (string) $previous);
    }

    $written = (string) file_get_contents($errorLog);
    $client = new SsrClient(
        new FakeConfigRepository(['inertia.ssr.url' => "http://127.0.0.1:$port"]),
        new CurlSsrTransport(),
        new AppEnvironment(['APP_ENV' => 'development']),
    );

    expect($response->status())->toBe(200)
        ->and($response->body())->toContain('data-page="app"')
        ->and($written)->toContain('[marko/inertia]')
        ->toContain('boom')
        ->and(fn () => $client->render(['component' => 'Broken']))
        ->toThrow(SsrException::class, 'boom');
})->skip(
    !function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);
