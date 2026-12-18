<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Exceptions\SsrException;
use Marko\Inertia\Ssr\CurlSsrTransport;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Inertia\Ssr\SsrTransportInterface;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\LogLevel;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeLogger;
use Time\Duration;

function createSsrClient(
    SsrTransportInterface $transport,
    array $config = [],
    ?AppEnvironment $appEnvironment = null,
    ?ContainerInterface $container = null,
): SsrClient {
    return new SsrClient(
        new FakeConfigRepository(array_merge([
            'inertia.ssr.url' => 'http://localhost:13714',
        ], $config)),
        $transport,
        $appEnvironment ?? new AppEnvironment(['APP_ENV' => 'production']),
        $container,
    );
}

function ssrLoggerContainer(
    FakeLogger $logger,
): Container {
    $container = new Container();
    $container->instance(LoggerInterface::class, $logger);

    return $container;
}

test('ssr client posts page json and returns head and body', function () {
    $transport = new FakeSsrTransport(json_encode([
        'head' => '<title>Dashboard</title>',
        'body' => '<div>Rendered</div>',
    ], JSON_THROW_ON_ERROR));

    $client = createSsrClient($transport);
    $result = $client->render(['component' => 'Dashboard', 'props' => ['user' => 'Marko']]);

    expect($transport->url)->toBe('http://localhost:13714/render');
    expect(json_decode($transport->body, true))->toMatchArray([
        'component' => 'Dashboard',
        'props' => ['user' => 'Marko'],
    ]);
    expect($result)->toBe([
        'head' => '<title>Dashboard</title>',
        'body' => '<div>Rendered</div>',
    ]);
});

it('sends dates in props to the SSR server as RFC 3339 strings', function (): void {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport)->render([
        'component' => 'Posts',
        'props' => ['publishedAt' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('-05:00'))],
    ]);

    expect(json_decode($transport->body, true)['props']['publishedAt'])->toBe('2026-12-18T09:30:00-05:00');
});

it('returns null without calling the SSR server when the page contains itself', function (): void {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');
    $node = new stdClass();
    $node->self = $node;

    $result = createSsrClient($transport)->render(['component' => 'Posts', 'props' => ['node' => $node]]);

    expect($result)->toBeNull()
        ->and($transport->url)->toBeNull();
});

it('posts to /render on the configured base URL', function () {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($transport->url)->toBe('http://localhost:13714/render');
});

it('does not add /render twice', function () {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport, ['inertia.ssr.url' => 'http://localhost:13714/render'])
        ->render(['component' => 'Dashboard']);

    expect($transport->url)->toBe('http://localhost:13714/render');
});

it('handles a trailing slash in the configured URL', function (string $configured) {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport, ['inertia.ssr.url' => $configured])
        ->render(['component' => 'Dashboard']);

    expect($transport->url)->toBe('http://localhost:13714/render');
})->with([
    'base with slash' => ['http://localhost:13714/'],
    'render with slash' => ['http://localhost:13714/render/'],
    'base with slashes' => ['http://localhost:13714//'],
]);

it('joins a head list into one string', function () {
    $transport = new FakeSsrTransport(json_encode([
        'head' => ['<title>From SSR</title>', '<meta name="a" content="b">'],
        'body' => '<div>Rendered</div>',
    ], JSON_THROW_ON_ERROR));

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['head'])->toBe("<title>From SSR</title>\n<meta name=\"a\" content=\"b\">");
});

it('still accepts a head string', function () {
    $transport = new FakeSsrTransport('{"head":"<title>From SSR</title>","body":"<div>Rendered</div>"}');

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['head'])->toBe('<title>From SSR</title>');
});

it('returns an empty head when the list is empty', function () {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['head'])->toBe('');
});

it('throws in development when the server answers NOT_FOUND', function () {
    $transport = new FakeSsrTransport('{"status":"NOT_FOUND","timestamp":1700000000000}');
    $client = createSsrClient($transport, appEnvironment: new AppEnvironment(['APP_ENV' => 'development']));

    $thrown = null;

    try {
        $client->render(['component' => 'Dashboard']);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(SsrException::class)
        ->and($thrown->getMessage())->toContain('http://localhost:13714/render')
        ->toContain('NOT_FOUND');
});

it('logs and falls back to client rendering in production when the server answers NOT_FOUND', function () {
    $logger = new FakeLogger();
    $transport = new FakeSsrTransport('{"status":"NOT_FOUND","timestamp":1700000000000}');
    $client = createSsrClient($transport, container: ssrLoggerContainer($logger));

    $result = $client->render(['component' => 'Dashboard']);
    $entries = $logger->entriesForLevel(LogLevel::Error);

    expect($result)->toBeNull()
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]['message'])->toStartWith('[marko/inertia] ')
        ->toContain('http://localhost:13714/render')
        ->toContain('NOT_FOUND')
        ->and($entries[0]['context'])->toBe(['url' => 'http://localhost:13714/render']);
});

it('falls back silently in development when the server cannot be reached', function () {
    $logger = new FakeLogger();
    $client = createSsrClient(
        new FakeSsrTransport(null),
        appEnvironment: new AppEnvironment(['APP_ENV' => 'development']),
        container: ssrLoggerContainer($logger),
    );

    expect($client->render(['component' => 'Dashboard']))->toBeNull()
        ->and($logger->entries)->toBeEmpty();
});

it('throws in development for every other unusable answer', function (string $payload) {
    $client = createSsrClient(
        new FakeSsrTransport($payload),
        appEnvironment: new AppEnvironment(['APP_ENV' => 'development']),
    );

    expect(fn () => $client->render(['component' => 'Dashboard']))
        ->toThrow(SsrException::class, 'http://localhost:13714/render');
})->with([
    'invalid json' => ['not-json'],
    'empty answer' => [''],
    'json that is not an array' => ['"text"'],
    'error key' => ['{"error":"Unknown page"}'],
    'missing body' => ['{"head":["<title>Dashboard</title>"]}'],
    'non-string body' => ['{"head":[],"body":42}'],
    'empty body' => ['{"head":[],"body":""}'],
]);

it('writes to the PHP error log when no logger can be used', function (string $setup) {
    $container = match ($setup) {
        'no container' => null,
        'no logger bound' => new Container(),
        'throwing logger' => (function (): Container {
            $container = new Container();
            $container->instance(LoggerInterface::class, new ThrowingSsrLogger());

            return $container;
        })(),
    };
    $client = createSsrClient(
        new FakeSsrTransport('{"status":"NOT_FOUND","timestamp":1700000000000}'),
        container: $container,
    );
    $errorLog = sys_get_temp_dir() . '/marko-inertia-ssr-' . bin2hex(random_bytes(6)) . '.log';
    $previous = ini_set('error_log', $errorLog);

    try {
        $result = $client->render(['component' => 'Dashboard']);
    } finally {
        ini_set('error_log', (string) $previous);
    }

    $written = (string) file_get_contents($errorLog);
    unlink($errorLog);

    expect($result)->toBeNull()
        ->and($written)->toContain('[marko/inertia] The Inertia SSR server at http://localhost:13714/render')
        ->toContain('NOT_FOUND');

    if ($setup === 'throwing logger') {
        expect($written)->toContain('RuntimeException: logger is broken');
    }
})->with([
    'no container',
    'no logger bound',
    'throwing logger',
]);

it('adds /render when only the host is named render', function () {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport, ['inertia.ssr.url' => 'http://render'])
        ->render(['component' => 'Dashboard']);

    expect($transport->url)->toBe('http://render/render');
});

it('adds /render to a URL with a path of its own', function () {
    $transport = new FakeSsrTransport('{"head":[],"body":"<div>Rendered</div>"}');

    createSsrClient($transport, ['inertia.ssr.url' => 'http://localhost:13714/ssr'])
        ->render(['component' => 'Dashboard']);

    expect($transport->url)->toBe('http://localhost:13714/ssr/render');
});

test('ssr client returns null for transport failures and invalid payloads', function (?string $payload) {
    $client = createSsrClient(
        new FakeSsrTransport($payload),
        container: ssrLoggerContainer(new FakeLogger()),
    );

    expect($client->render(['component' => 'Dashboard']))->toBeNull();
})->with([
    'transport failure' => [null],
    'invalid json' => ['not-json'],
    'error response' => ['{"error":"Unknown page"}'],
    'missing body' => ['{"head":"<title>Dashboard</title>"}'],
    'empty body' => ['{"head":"<title>Dashboard</title>","body":""}'],
]);

test('ssr client throws a loud exception when ssr url config is missing', function () {
    $client = createSsrClient(new FakeSsrTransport(null), ['inertia.ssr.url' => '']);

    expect(fn () => $client->render(['component' => 'Dashboard']))
        ->toThrow(
            InertiaConfigurationException::class,
            'Inertia configuration key "inertia.ssr.url" must not be empty.',
        );
});

it('ignores head items that are not strings', function () {
    $transport = new FakeSsrTransport(json_encode([
        'head' => ['<title>From SSR</title>', ['nested'], 42, '<meta name="a" content="b">'],
        'body' => '<div>Rendered</div>',
    ], JSON_THROW_ON_ERROR));

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['head'])->toBe("<title>From SSR</title>\n<meta name=\"a\" content=\"b\">");
});

it('leaves credentials out of the reported URL', function () {
    $answer = '{"status":"NOT_FOUND","timestamp":1700000000000}';
    $config = ['inertia.ssr.url' => 'http://user:secret@localhost:13714'];
    $developmentTransport = new FakeSsrTransport($answer);
    $developmentClient = createSsrClient(
        $developmentTransport,
        $config,
        new AppEnvironment(['APP_ENV' => 'development']),
    );
    $logger = new FakeLogger();
    $productionClient = createSsrClient(
        new FakeSsrTransport($answer),
        $config,
        container: ssrLoggerContainer($logger),
    );

    $thrown = null;

    try {
        $developmentClient->render(['component' => 'Dashboard']);
    } catch (SsrException $exception) {
        $thrown = $exception;
    }

    $productionClient->render(['component' => 'Dashboard']);
    $entry = $logger->entries[0];

    expect($developmentTransport->url)->toBe('http://user:secret@localhost:13714/render')
        ->and($thrown)->toBeInstanceOf(SsrException::class)
        ->and($thrown->getMessage())->toContain('http://localhost:13714/render')
        ->not->toContain('secret')
        ->and($thrown->getContext())->not->toContain('secret')
        ->and($entry['message'])->toContain('http://localhost:13714/render')
        ->not->toContain('secret')
        ->and($entry['context'])->toBe(['url' => 'http://localhost:13714/render']);
});

it('returns an empty head for a head that is a JSON object or another type', function (string $head) {
    $transport = new FakeSsrTransport('{"head":' . $head . ',"body":"<div>Rendered</div>"}');

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['head'])->toBe('');
})->with([
    'object' => ['{"title":"<title>x</title>"}'],
    'number' => ['42'],
    'null' => ['null'],
]);

it('still renders when the answer has an error that is null', function () {
    $transport = new FakeSsrTransport('{"error":null,"head":[],"body":"<div>Rendered</div>"}');

    $result = createSsrClient($transport)->render(['component' => 'Dashboard']);

    expect($result['body'])->toBe('<div>Rendered</div>');
});

it('limits the reported answer to 500 characters without cutting a character in half', function () {
    $answer = str_repeat('é', 600);
    $client = createSsrClient(
        new FakeSsrTransport($answer),
        appEnvironment: new AppEnvironment(['APP_ENV' => 'development']),
    );

    $thrown = null;

    try {
        $client->render(['component' => 'Dashboard']);
    } catch (SsrException $exception) {
        $thrown = $exception;
    }

    expect($thrown?->getMessage())->toEndWith(': ' . str_repeat('é', 500))
        ->and(mb_check_encoding((string) $thrown->getMessage(), 'UTF-8'))->toBeTrue();
});

it('treats a URL of only slashes as empty', function () {
    $client = createSsrClient(new FakeSsrTransport(null), ['inertia.ssr.url' => ' // ']);

    expect(fn () => $client->render(['component' => 'Dashboard']))
        ->toThrow(InertiaConfigurationException::class, 'must not be empty');
});

test('curl ssr transport returns null when curl extension is unavailable', function () {
    expect((new CurlSsrTransport())->post('http://localhost:13714/render', '{}'))->toBeNull();
})->skip(
    function_exists('curl_init'),
    'The curl extension is available in this environment.',
);

function closedLoopbackUrl(): string
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($server, false);
    fclose($server);

    return 'http://' . $name . '/render';
}

it('accepts Duration timeouts and returns null for a server that cannot be reached', function () {
    $transport = new CurlSsrTransport(
        timeout: Duration::fromMilliseconds(500),
        connectTimeout: Duration::fromMilliseconds(200),
    );

    expect($transport->post(closedLoopbackUrl(), '{}'))->toBeNull();
})->skip(
    ! function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

it('gives up on a silent server after a sub-second timeout', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $url = 'http://' . stream_socket_get_name($server, false) . '/render';
    $transport = new CurlSsrTransport(timeout: Duration::fromMilliseconds(300));

    $startedAt = hrtime(true);
    $result = $transport->post($url, '{}');
    $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
    fclose($server);

    expect($result)->toBeNull()
        ->and($elapsedSeconds)->toBeLessThan(30.0);
})->skip(
    ! function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

readonly class CurlOptionsProbe extends CurlSsrTransport
{
    /**
     * @return array<int, int>
     */
    public function options(): array
    {
        return $this->timeoutOptions();
    }
}

it('never passes a positive timeout to curl as 0', function () {
    $probe = new CurlOptionsProbe(
        timeout: Duration::fromNanoseconds(1),
        connectTimeout: Duration::fromNanoseconds(1),
    );

    expect($probe->options())->toBe([
        CURLOPT_TIMEOUT_MS => 1,
        CURLOPT_CONNECTTIMEOUT_MS => 1,
    ]);
})->skip(
    ! function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

it('uses a 5 second timeout and a 1 second connect timeout when none are given', function () {
    expect((new CurlOptionsProbe())->options())->toBe([
        CURLOPT_TIMEOUT_MS => 5000,
        CURLOPT_CONNECTTIMEOUT_MS => 1000,
    ]);
})->skip(
    ! function_exists('curl_init'),
    'The curl extension is not available in this environment.',
);

class ThrowingSsrLogger extends FakeLogger
{
    public function error(
        string $message,
        array $context = [],
    ): void {
        throw new RuntimeException('logger is broken');
    }
}

class FakeSsrTransport implements SsrTransportInterface
{
    public ?string $url = null;

    public ?string $body = null;

    public function __construct(
        private readonly ?string $response,
    ) {}

    public function post(
        string $url,
        string $body,
    ): ?string {
        $this->url = $url;
        $this->body = $body;

        return $this->response;
    }
}
