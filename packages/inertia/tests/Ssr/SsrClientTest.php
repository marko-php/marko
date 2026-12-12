<?php

declare(strict_types=1);

use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Ssr\CurlSsrTransport;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Inertia\Ssr\SsrTransportInterface;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

function createSsrClient(
    SsrTransportInterface $transport,
    array $config = [],
): SsrClient {
    return new SsrClient(new FakeConfigRepository(array_merge([
        'inertia.ssr.url' => 'http://localhost:13714/render',
    ], $config)), $transport);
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

test('ssr client returns null for transport failures and invalid payloads', function (?string $payload) {
    $client = createSsrClient(new FakeSsrTransport($payload));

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
        ->and($elapsedSeconds)->toBeLessThan(4.0);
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
