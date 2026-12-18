<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\HandlerClosedException;
use GuzzleHttp\Exception\InvalidArgumentException as GuzzleInvalidArgumentException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Marko\Config\Exceptions\ConfigException;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\Exceptions\ConnectionException;
use Marko\Http\Exceptions\HttpException;
use Marko\Http\Exceptions\InvalidRequestOptionException;
use Marko\Http\Exceptions\ResponseTooLargeException;
use Marko\Http\Guzzle\GuzzleHttpClient;
use Marko\Http\HttpResponse;
use Marko\Testing\Fake\FakeConfigRepository;

function guzzleConfig(
    float $timeout = 30.0,
    float $connectTimeout = 10.0,
): FakeConfigRepository {
    return new FakeConfigRepository([
        'http-guzzle.timeout' => $timeout,
        'http-guzzle.connect_timeout' => $connectTimeout,
    ]);
}

function createTestableClient(
    MockHandler $mock,
    array &$history = [],
    float $timeout = 30.0,
    float $connectTimeout = 10.0,
): GuzzleHttpClient {
    $handlerStack = HandlerStack::create($mock);
    $handlerStack->push(Middleware::history($history));
    $guzzle = new Client(['handler' => $handlerStack]);
    $config = guzzleConfig($timeout, $connectTimeout);

    return new class ($guzzle, $config) extends GuzzleHttpClient
    {
        public function __construct(
            private readonly GuzzleClientInterface $testClient,
            FakeConfigRepository $config,
        ) {
            parent::__construct($config);
        }

        protected function createClient(): GuzzleClientInterface
        {
            return $this->testClient;
        }
    };
}

describe('GuzzleHttpClient', function (): void {
    it('implements HttpClientInterface', function (): void {
        $client = new GuzzleHttpClient(guzzleConfig());

        expect($client)->toBeInstanceOf(HttpClientInterface::class);
    });

    it('sends GET request and returns response', function (): void {
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/plain'], 'Hello World'),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->get('https://example.com/api');

        expect($response)->toBeInstanceOf(HttpResponse::class)
            ->and($response->statusCode())->toBe(200)
            ->and($response->body())->toBe('Hello World')
            ->and($response->headers())->toHaveKey('Content-Type')
            ->and($history)->toHaveCount(1)
            ->and($history[0]['request']->getMethod())->toBe('GET')
            ->and((string) $history[0]['request']->getUri())->toBe('https://example.com/api');
    });

    it('sends POST request with json body', function (): void {
        $mock = new MockHandler([
            new Response(201, [], '{"id":1}'),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->post('https://example.com/api/users', [
            'json' => ['name' => 'Marko'],
        ]);

        expect($response->statusCode())->toBe(201)
            ->and($response->json())->toBe(['id' => 1])
            ->and($history[0]['request']->getMethod())->toBe('POST')
            ->and((string) $history[0]['request']->getBody())->toBe('{"name":"Marko"}');
    });

    it('sends PUT request with body', function (): void {
        $mock = new MockHandler([
            new Response(200, [], '{"updated":true}'),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->put('https://example.com/api/users/1', [
            'body' => '{"name":"Updated"}',
        ]);

        expect($response->statusCode())->toBe(200)
            ->and($history[0]['request']->getMethod())->toBe('PUT');
    });

    it('sends DELETE request', function (): void {
        $mock = new MockHandler([
            new Response(204, [], ''),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->delete('https://example.com/api/users/1');

        expect($response->statusCode())->toBe(204)
            ->and($response->body())->toBe('')
            ->and($history[0]['request']->getMethod())->toBe('DELETE');
    });

    it('includes custom headers in request', function (): void {
        $mock = new MockHandler([
            new Response(200, [], ''),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', [
            'headers' => ['Authorization' => 'Bearer token123'],
        ]);

        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer token123');
    });

    it('maps response status code', function (): void {
        $mock = new MockHandler([
            new Response(204, [], ''),
        ]);
        $client = createTestableClient($mock);

        $response = $client->get('https://example.com/api');

        expect($response->statusCode())->toBe(204)
            ->and($response->isSuccessful())->toBeTrue();
    });

    it('maps response headers', function (): void {
        $mock = new MockHandler([
            new Response(200, [
                'X-Custom' => 'value1',
                'X-Rate-Limit' => '100',
            ], ''),
        ]);
        $client = createTestableClient($mock);

        $response = $client->get('https://example.com/api');

        expect($response->headers())->toHaveKey('X-Custom')
            ->and($response->headers()['X-Custom'])->toBe('value1')
            ->and($response->headers()['X-Rate-Limit'])->toBe('100');
    });

    it('throws HttpException with the response when Guzzle reports a client or server error', function (
        string $exceptionClass,
        int $status,
        string $body,
    ): void {
        $mock = new MockHandler([
            new $exceptionClass(
                'Bad response',
                new Request('GET', 'https://example.com/api'),
                new Response($status, [], $body),
            ),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://example.com/api');
            test()->fail('Expected HttpException to be thrown');
        } catch (HttpException $e) {
            expect($e->getMessage())->toBe('Bad response')
                ->and($e->getResponse())->not->toBeNull()
                ->and($e->getResponse()->statusCode())->toBe($status)
                ->and($e->getResponse()->body())->toBe($body);
        }
    })->with([
        'client error' => [ClientException::class, 404, 'Not Found'],
        'server error' => [ServerException::class, 503, 'Unavailable'],
    ]);

    it("throws HttpException without a response when Guzzle's request exception has none", function (): void {
        $mock = new MockHandler([
            new RequestException('Request failed', new Request('GET', 'https://example.com/api')),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://example.com/api');
            test()->fail('Expected HttpException to be thrown');
        } catch (HttpException $e) {
            expect($e->getMessage())->toBe('Request failed')
                ->and($e->getResponse())->toBeNull()
                ->and($e->getPrevious())->toBeInstanceOf(RequestException::class);
        }
    });

    it('sends the request method in upper case', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->request('patch', 'https://example.com/api');

        expect($history[0]['request']->getMethod())->toBe('PATCH');
    });

    it('throws ConnectionException for network failures', function (): void {
        $mock = new MockHandler([
            new ConnectException(
                'Connection refused',
                new Request('GET', 'https://example.com/api'),
            ),
        ]);
        $client = createTestableClient($mock);

        expect(fn () => $client->get('https://example.com/api'))
            ->toThrow(ConnectionException::class, 'Connection refused');
    });
});

describe('GuzzleHttpClient request options', function (): void {
    it('throws InvalidRequestOptionException for an unknown option key before sending', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        try {
            $client->post('https://example.com/api', ['form_param' => ['a' => 1]]);
            test()->fail('Expected InvalidRequestOptionException');
        } catch (InvalidRequestOptionException $e) {
            expect($e->getMessage())->toContain('form_param')
                ->and($e->getSuggestion())->toContain('form_params')
                ->and($e->getSuggestion())->toContain('guzzle')
                ->and($history)->toBeEmpty();
        }
    });

    it('forwards form_params as a url-encoded body', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->post('https://example.com/api', ['form_params' => ['name' => 'Marko', 'v' => '1']]);

        expect((string) $history[0]['request']->getBody())->toBe('name=Marko&v=1')
            ->and($history[0]['request']->getHeaderLine('Content-Type'))
            ->toBe('application/x-www-form-urlencoded');
    });

    it('forwards multipart as a multipart body', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->post('https://example.com/upload', [
            'multipart' => [
                ['name' => 'file', 'contents' => 'hello', 'filename' => 'hello.txt'],
            ],
        ]);

        $request = $history[0]['request'];

        expect($request->getHeaderLine('Content-Type'))->toStartWith('multipart/form-data; boundary=')
            ->and((string) $request->getBody())->toContain('filename="hello.txt"')
            ->and((string) $request->getBody())->toContain('hello');
    });

    it('forwards basic auth credentials', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', ['auth' => ['user', 'secret']]);

        expect($history[0]['request']->getHeaderLine('Authorization'))
            ->toBe('Basic ' . base64_encode('user:secret'));
    });

    it('forwards a bearer token as an Authorization header', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', [
            'headers' => ['Accept' => 'application/json'],
            'auth' => ['bearer' => 'token-123'],
        ]);

        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer token-123')
            ->and($history[0]['request']->getHeaderLine('Accept'))->toBe('application/json')
            ->and($history[0]['options'])->not->toHaveKey('auth');
    });

    it('forwards connect_timeout, verify and proxy to guzzle', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', [
            'timeout' => 10,
            'connect_timeout' => 2.5,
            'verify' => '/etc/ssl/ca.pem',
            'proxy' => 'http://proxy.local:8080',
        ]);

        expect($history[0]['options']['timeout'])->toBe(10)
            ->and($history[0]['options']['connect_timeout'])->toBe(2.5)
            ->and($history[0]['options']['verify'])->toBe('/etc/ssl/ca.pem')
            ->and($history[0]['options']['proxy'])->toBe('http://proxy.local:8080');
    });

    it('forwards allow_redirects as a bool or a maximum redirect count', function (): void {
        $mock = new MockHandler([new Response(200), new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a', ['allow_redirects' => false]);
        $client->get('https://example.com/b', ['allow_redirects' => 3]);

        expect($history[0]['options']['allow_redirects'])->toBeFalse()
            ->and($history[1]['options']['allow_redirects'])->toBeArray()
            ->and($history[1]['options']['allow_redirects']['max'])->toBe(3);
    });

    it('rejects an allow_redirects value that is neither bool nor int', function (): void {
        $client = createTestableClient(new MockHandler([new Response(200)]));

        expect(fn () => $client->get('https://example.com/a', ['allow_redirects' => 'yes']))
            ->toThrow(InvalidRequestOptionException::class, 'allow_redirects');
    });

    it('merges the guzzle escape-hatch options verbatim', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', [
            'timeout' => 10,
            'guzzle' => [
                'cert' => '/path/to/cert.pem',
                'decode_content' => false,
                'timeout' => 30,
            ],
        ]);

        expect($history[0]['options']['cert'])->toBe('/path/to/cert.pem')
            ->and($history[0]['options']['decode_content'])->toBeFalse()
            ->and($history[0]['options']['timeout'])->toBe(30);
    });

    it('rejects a guzzle escape-hatch value that is not an array', function (): void {
        $client = createTestableClient(new MockHandler([new Response(200)]));

        expect(fn () => $client->get('https://example.com/api', ['guzzle' => 'debug']))
            ->toThrow(InvalidRequestOptionException::class, 'guzzle');
    });

    it('sends dates in the json option as RFC 3339 strings', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->post('https://example.com/api', [
            'json' => ['at' => new DateTimeImmutable('2026-12-18T09:30:00-05:00')],
        ]);

        expect((string) $history[0]['request']->getBody())->toBe('{"at":"2026-12-18T09:30:00-05:00"}')
            ->and($history[0]['request']->getHeaderLine('Content-Type'))->toBe('application/json');
    });

    it('throws InvalidRequestOptionException for a json option that contains itself', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);
        $loop = new stdClass();
        $loop->self = $loop;

        try {
            $client->post('https://example.com/api', ['json' => $loop]);
            $thrown = null;
        } catch (InvalidRequestOptionException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(InvalidRequestOptionException::class)
            ->and($thrown->getMessage())->toBe('json_encode error: Recursion detected')
            ->and($thrown->getContext())->toBe('Guzzle rejected a request option value before sending the request')
            ->and($thrown->getSuggestion())->toBe('Check the option types documented on RequestOptions')
            ->and($history)->toBeEmpty();
    });

    it('throws when two body options are given', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->post('https://example.com/api', [
            'body' => 'raw',
            'json' => ['a' => 1],
        ]))->toThrow(InvalidRequestOptionException::class, 'Only one body option')
            ->and($history)->toBeEmpty();
    });

    it('returns 4xx and 5xx responses when http_errors is false', function (): void {
        $mock = new MockHandler([
            new Response(404, [], 'Not Found'),
            new Response(500, [], 'boom'),
        ]);
        $client = createTestableClient($mock);

        $notFound = $client->get('https://example.com/missing', ['http_errors' => false]);
        $serverError = $client->get('https://example.com/broken', ['http_errors' => false]);

        expect($notFound->statusCode())->toBe(404)
            ->and($notFound->isClientError())->toBeTrue()
            ->and($notFound->body())->toBe('Not Found')
            ->and($serverError->statusCode())->toBe(500)
            ->and($serverError->isServerError())->toBeTrue();
    });

    it('throws HttpException with the response attached by default for 4xx responses', function (): void {
        $mock = new MockHandler([new Response(404, [], 'Not Found')]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://example.com/missing');
            test()->fail('Expected HttpException');
        } catch (HttpException $e) {
            expect($e)->not->toBeInstanceOf(ConnectionException::class)
                ->and($e->getResponse())->not->toBeNull()
                ->and($e->getResponse()->statusCode())->toBe(404)
                ->and($e->getResponse()->isClientError())->toBeTrue();
        }
    });

    it('joins repeated response header values with a comma', function (): void {
        $mock = new MockHandler([
            new Response(200, ['Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/']], ''),
        ]);
        $client = createTestableClient($mock);

        $response = $client->get('https://example.com/api');

        expect($response->headers()['Set-Cookie'])->toBe('a=1; Path=/, b=2; Path=/');
    });

    it('passes repeated response header values through intact', function (): void {
        $cookies = [
            'session=abc; Expires=Wed, 21 Oct 2026 07:28:00 GMT; Path=/',
            'theme=dark; Expires=Thu, 22 Oct 2026 07:28:00 GMT; Path=/',
        ];
        $mock = new MockHandler([new Response(200, ['Set-Cookie' => $cookies], '')]);
        $client = createTestableClient($mock);

        $response = $client->get('https://example.com/api');

        expect($response->headerValues('set-cookie'))->toBe($cookies)
            ->and($response->header('Set-Cookie'))->toBe(implode(', ', $cookies));
    });

    it('passes repeated header values through on the response attached to an HttpException', function (): void {
        $mock = new MockHandler([
            new Response(401, ['Set-Cookie' => ['a=1; Expires=Wed, 21 Oct 2026 07:28:00 GMT', 'b=2']], ''),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://example.com/login');
            test()->fail('Expected HttpException');
        } catch (HttpException $e) {
            expect($e->getResponse()?->headerValues('set-cookie'))
                ->toBe(['a=1; Expires=Wed, 21 Oct 2026 07:28:00 GMT', 'b=2']);
        }
    });
});

describe('GuzzleHttpClient safe defaults', function (): void {
    it('applies a default timeout and connect_timeout so a slow upstream cannot hang a worker', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api');

        expect($history[0]['options']['timeout'])->toBe(30.0)
            ->and($history[0]['options']['connect_timeout'])->toBe(10.0);
    });

    it('uses the timeouts from config', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history, timeout: 5.0, connectTimeout: 1.5);

        $client->get('https://example.com/api');

        expect($history[0]['options']['timeout'])->toBe(5.0)
            ->and($history[0]['options']['connect_timeout'])->toBe(1.5);
    });

    it('lets per-request timeout options override the defaults', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', ['timeout' => 0, 'connect_timeout' => 3]);

        expect($history[0]['options']['timeout'])->toBe(0)
            ->and($history[0]['options']['connect_timeout'])->toBe(3);
    });

    it('rejects a negative configured timeout', function (): void {
        $client = createTestableClient(new MockHandler([new Response(200)]), timeout: -1.0);

        expect(fn () => $client->get('https://example.com/api'))
            ->toThrow(ConfigException::class, 'http-guzzle.timeout');
    });

    it('rejects a negative configured connect_timeout', function (): void {
        $client = createTestableClient(new MockHandler([new Response(200)]), connectTimeout: -1.0);

        expect(fn () => $client->get('https://example.com/api'))
            ->toThrow(ConfigException::class, 'http-guzzle.connect_timeout');
    });

    it('lets the guzzle escape hatch override the configured timeouts', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/api', ['guzzle' => ['timeout' => 120, 'connect_timeout' => 0]]);

        expect($history[0]['options']['timeout'])->toBe(120)
            ->and($history[0]['options']['connect_timeout'])->toBe(0);
    });

    it('keeps query-string secrets out of the HttpException message', function (): void {
        $mock = new MockHandler([new Response(401, [], 'denied')]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://api.example.com/v1/data?api_key=sk_live_SECRET123&page=2');
            test()->fail('Expected HttpException');
        } catch (HttpException $e) {
            expect($e->getMessage())->not->toContain('sk_live_SECRET123')
                ->and($e->getMessage())->not->toContain('api_key')
                ->and($e->getMessage())->toContain('https://api.example.com/v1/data')
                ->and($e->getResponse()?->statusCode())->toBe(401);
        }
    });

    it('throws ConnectionException when Guzzle reports a network timeout', function (): void {
        $mock = new MockHandler([
            new NetworkTimeoutException(
                'Operation timed out',
                new Request('GET', 'https://example.com/api'),
            ),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get('https://example.com/api');
            test()->fail('Expected ConnectionException to be thrown');
        } catch (ConnectionException $e) {
            expect($e->getMessage())->toBe('Operation timed out')
                ->and($e->getPrevious())->toBeInstanceOf(NetworkTimeoutException::class);
        }
    });

    it(
        'throws ConnectionException without a response when Guzzle reports a timeout after the response headers',
        function (): void {
            $url = 'https://api.example.com/v1/data?token=SECRET123';
            $mock = new MockHandler([
                new ResponseTimeoutException(
                    "Operation timed out for $url",
                    new Request('GET', $url),
                    new Response(200, [], 'partial'),
                ),
            ]);
            $client = createTestableClient($mock);

            try {
                $client->get($url);
                test()->fail('Expected ConnectionException to be thrown');
            } catch (ConnectionException $e) {
                expect($e->getMessage())->not->toContain('SECRET123')
                    ->and($e->getMessage())->toContain('https://api.example.com/v1/data')
                    ->and($e->getResponse())->toBeNull()
                    ->and($e->getPrevious())->toBeInstanceOf(ResponseTimeoutException::class);
            }
        },
    );

    it(
        'throws HttpException when Guzzle reports a failure that is neither a network nor a request exception',
        function (): void {
            $mock = new MockHandler([
                new HandlerClosedException('Handler closed', new Request('GET', 'https://example.com/api')),
            ]);
            $client = createTestableClient($mock);

            try {
                $client->get('https://example.com/api');
                test()->fail('Expected HttpException to be thrown');
            } catch (HttpException $e) {
                expect($e)->not->toBeInstanceOf(ConnectionException::class)
                    ->and($e->getMessage())->toBe('Handler closed')
                    ->and($e->getResponse())->toBeNull()
                    ->and($e->getPrevious())->toBeInstanceOf(HandlerClosedException::class);
            }
        },
    );

    it('throws InvalidRequestOptionException when Guzzle rejects an option value', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        try {
            $client->get('https://example.com/api', ['headers' => ['X-Count' => 5]]);
            test()->fail('Expected InvalidRequestOptionException to be thrown');
        } catch (InvalidRequestOptionException $e) {
            expect($e->getPrevious())->toBeInstanceOf(GuzzleInvalidArgumentException::class)
                ->and($history)->toBeEmpty();
        }
    });

    it('redacts the query string and userinfo from ConnectionException messages', function (): void {
        $url = 'https://admin:hunter2@api.example.com/v1/data?token=SECRET123';
        $mock = new MockHandler([
            new ConnectException(
                "cURL error 28: Operation timed out (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for $url",
                new Request('GET', $url),
            ),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get($url);
            test()->fail('Expected ConnectionException');
        } catch (ConnectionException $e) {
            expect($e->getMessage())->not->toContain('SECRET123')
                ->and($e->getMessage())->not->toContain('hunter2')
                ->and($e->getMessage())->not->toContain('admin')
                ->and($e->getMessage())->toContain('cURL error 28: Operation timed out')
                ->and($e->getMessage())->toContain('https://***@api.example.com/v1/data?…')
                ->and($e->getMessage())->toContain('https://curl.haxx.se/libcurl/c/libcurl-errors.html');
        }
    });

    it('redacts urls in RequestException messages without a response', function (): void {
        $url = 'https://api.example.com/v1?key=SECRET123#frag';
        $mock = new MockHandler([
            new RequestException("Error sending request to $url", new Request('GET', $url)),
        ]);
        $client = createTestableClient($mock);

        try {
            $client->get($url);
            test()->fail('Expected HttpException');
        } catch (HttpException $e) {
            expect($e->getMessage())->toBe('Error sending request to https://api.example.com/v1?…');
        }
    });
});

describe('GuzzleHttpClient resolve_to', function (): void {
    it('pins the connection with CURLOPT_RESOLVE for the URL host and default port', function (
        string $url,
        string $address,
        string $entry,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->post($url, ['resolve_to' => $address, 'allow_redirects' => false]);

        expect($history[0]['options']['curl'][CURLOPT_RESOLVE])->toBe([$entry])
            ->and($history[0]['options']['curl'][CURLOPT_FRESH_CONNECT])->toBeTrue()
            ->and($history[0]['options'])->not->toHaveKey('resolve_to')
            ->and($history[0]['request']->getHeaderLine('Host'))->toBe(parse_url($url, PHP_URL_HOST)
                . (parse_url($url, PHP_URL_PORT) !== null ? ':' . parse_url($url, PHP_URL_PORT) : ''));
    })->with([
        'https default port' => ['https://hooks.example.com/in', '93.184.215.14', 'hooks.example.com:443:93.184.215.14'],
        'http default port' => ['http://hooks.example.com/in', '93.184.215.14', 'hooks.example.com:80:93.184.215.14'],
        'explicit port' => ['https://hooks.example.com:8443/in', '93.184.215.14', 'hooks.example.com:8443:93.184.215.14'],
        'ipv6 address' => ['https://hooks.example.com/in', '2606:2800:21f::1', 'hooks.example.com:443:[2606:2800:21f::1]'],
        'inner hyphen' => ['https://my-hooks.example.com/in', '93.184.215.14', 'my-hooks.example.com:443:93.184.215.14'],
        'underscore' => ['https://_hooks.example.com/in', '93.184.215.14', '_hooks.example.com:443:93.184.215.14'],
    ]);

    it('pins a host exactly as written, including upper case and a trailing dot', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://Hooks.Example.COM./in', ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]);

        expect($history[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['Hooks.Example.COM.:443:93.184.215.14']);
    });

    it('refuses to pin a URL whose host cURL would resolve itself', function (
        string $host,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(
            fn () => $client->get("https://$host/in", ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]),
        )
            ->toThrow(InvalidRequestOptionException::class, 'cannot pin the host')
            ->and($history)->toBeEmpty();
    })->with([
        'leading hyphen' => '-hooks.example.com',
        'inner label leading hyphen' => 'hooks.-example.com',
        'decimal integer' => '2130706433',
        'ipv4 shorthand' => '127.1',
        'hex shorthand' => '0x7f.1',
        'percent encoded dot' => 'hooks%2eexample.com',
        'empty label' => 'hooks..example.com',
        'plus' => '+hooks.example.com',
        'wildcard' => '*.example.com',
    ]);

    it('refuses to pin other hosts cURL would read differently', function (
        string $url,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(
            fn () => $client->get($url, ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]),
        )->toThrow(InvalidRequestOptionException::class)
            ->and($history)->toBeEmpty();
    })->with([
        'octal ipv4' => 'http://0177.0.0.1/a',
        'wildcard host' => 'https://*/a',
        'ipv4 with trailing dot' => 'https://93.184.215.14./a',
        'two trailing dots' => 'https://hooks.example.com../a',
        'apostrophe' => "https://exa'mple.com/a",
        'ipvfuture' => 'https://[v1.x]/a',
        'non-ascii' => 'https://exämple.com/a',
    ]);

    it('accepts an IPv4-literal URL that names the pinned address', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://93.184.215.14/a', ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]);

        expect($history[0]['options']['curl'])->not->toHaveKey(CURLOPT_RESOLVE)
            ->and($history[0]['options']['curl'][CURLOPT_FRESH_CONNECT])->toBeTrue();
    });

    it('writes the resolve entry with the host exactly as the URL spells it', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get(
            'https://Hooks.Example.COM.:8443/in',
            ['resolve_to' => '93.184.215.14', 'allow_redirects' => false],
        );

        expect($history[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['Hooks.Example.COM.:8443:93.184.215.14']);
    });

    it('refuses to pin a URL with an empty host or a port Guzzle cannot use', function (
        string $url,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(
            fn () => $client->get($url, ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]),
        )->toThrow(InvalidRequestOptionException::class, 'needs an absolute http or https URL')
            ->and($history)->toBeEmpty();
    })->with([
        'empty host' => 'https:///a',
        'port above 65535' => 'https://example.com:99999/a',
        'huge port' => 'https://example.com:99999999999999999999/a',
        'six digit port' => 'https://example.com:000443/a',
    ]);

    it('pins a URL whose path or query holds characters Guzzle encodes', function (
        string $url,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get($url, ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]);

        expect($history[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:93.184.215.14']);
    })->with([
        'bracket in query' => 'https://hooks.example.com/in?filter[a]=1',
        'space in path' => 'https://hooks.example.com/a b',
        'non-ascii in path' => 'https://hooks.example.com/é',
    ]);

    it('refuses to pin a URL whose host part is not valid RFC 3986 or that holds a control character', function (
        string $url,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(
            fn () => $client->get($url, ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]),
        )->toThrow(InvalidRequestOptionException::class, 'needs an absolute http or https URL')
            ->and($history)->toBeEmpty();
    })->with([
        'backslash before at sign' => 'https://example.com\@evil.test/a',
        'tab in path' => "https://example.com/a\tb",
        'two at signs' => 'https://a@b@c.com/',
    ]);

    it('refuses to pin an IPv4 address written in brackets', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(
            fn () => $client->get('https://[93.184.215.14]/a', [
                'resolve_to' => '93.184.215.14',
                'allow_redirects' => false,
            ]),
        )->toThrow(InvalidRequestOptionException::class)
            ->and($history)->toBeEmpty();
    });

    it('sets no curl options when resolve_to is absent', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a');

        expect($history[0]['options'])->not->toHaveKey('curl');
    });

    it('keeps other escape-hatch curl options alongside the pin', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a', [
            'resolve_to' => '93.184.215.14',
            'allow_redirects' => false,
            'guzzle' => ['curl' => [CURLOPT_TCP_NODELAY => true]],
        ]);

        expect($history[0]['options']['curl'][CURLOPT_TCP_NODELAY])->toBeTrue()
            ->and($history[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['example.com:443:93.184.215.14']);
    });

    it('accepts an IP-literal URL that names the pinned address', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://[2606:2800:21f::1]/a', [
            'resolve_to' => '2606:2800:21f:0::1',
            'allow_redirects' => false,
        ]);

        expect($history[0]['options']['curl'])->not->toHaveKey(CURLOPT_RESOLVE)
            ->and($history[0]['options']['curl'][CURLOPT_FRESH_CONNECT])->toBeTrue();
    });

    it('rejects pinning options that would bypass or override the pin, before sending', function (
        string $url,
        array $guzzle,
        string $message,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->get($url, [
            'resolve_to' => '93.184.215.14',
            'allow_redirects' => false,
            'guzzle' => $guzzle,
        ]))->toThrow(InvalidRequestOptionException::class, $message)
            ->and($history)->toBeEmpty();
    })->with([
        'streamed request' => ['https://example.com/a', ['stream' => true], "with the 'stream' Guzzle option"],
        'guzzle proxy' => ['https://example.com/a', ['proxy' => 'http://proxy:8080'], "'guzzle.proxy'"],
        'guzzle redirects' => ['https://example.com/a', ['allow_redirects' => true], "requires 'allow_redirects' => false"],
        'curl resolve' => ['https://example.com/a', ['curl' => [CURLOPT_RESOLVE => ['x:443:1.1.1.1']]], 'CURLOPT_RESOLVE'],
        'curl connect_to' => ['https://example.com/a', ['curl' => [CURLOPT_CONNECT_TO => ['::1.1.1.1:']]], 'CURLOPT_CONNECT_TO'],
        'curl proxy' => ['https://example.com/a', ['curl' => [CURLOPT_PROXY => 'http://proxy:8080']], 'CURLOPT_PROXY'],
        'curl noproxy' => ['https://example.com/a', ['curl' => [CURLOPT_NOPROXY => 'example.com']], 'CURLOPT_NOPROXY'],
        'curl pre_proxy' => ['https://example.com/a', ['curl' => [CURLOPT_PRE_PROXY => 'socks5://proxy:1080']], 'CURLOPT_PRE_PROXY'],
        'curl not an array' => ['https://example.com/a', ['curl' => 'x'], "'guzzle.curl'"],
        'relative url' => ['/a', [], 'needs an absolute http or https URL'],
        'ftp url' => ['ftp://example.com/a', [], 'needs an absolute http or https URL'],
        'different ip literal' => ['https://10.0.0.1/a', [], "'resolve_to' and 'the URL host' cannot be used together"],
    ]);

    it('connects to the pinned address while sending the original Host header', function (): void {
        $server = startPinningTestServer();

        try {
            $client = new GuzzleHttpClient(guzzleConfig());
            $response = $client->get("http://pinned.marko.invalid:{$server['port']}/hook", [
                'resolve_to' => '127.0.0.1',
                'allow_redirects' => false,
            ]);

            expect($response->statusCode())->toBe(200)
                ->and($response->body())->toBe("pinned.marko.invalid:{$server['port']}");
        } finally {
            proc_terminate($server['process']);
            proc_close($server['process']);
            unlink($server['router']);
        }
    });

    it('sends a pinned request without a proxy when a proxy environment variable is set', function (): void {
        withEnvironment(
            ['HTTPS_PROXY' => 'http://127.0.0.1:1', 'https_proxy' => 'http://127.0.0.1:1', 'ALL_PROXY' => 'http://127.0.0.1:1'],
            function (): void {
                $history = [];
                $client = createTestableClient(new MockHandler([new Response(200)]), $history);

                $client->get('https://example.com/a', ['resolve_to' => '93.184.215.14', 'allow_redirects' => false]);

                expect($history[0]['options']['proxy'])->toBe('');
            },
        );
    });

    it('leaves proxy handling unchanged for requests without a pin', function (): void {
        withEnvironment(
            ['HTTPS_PROXY' => 'http://127.0.0.1:1', 'https_proxy' => 'http://127.0.0.1:1', 'ALL_PROXY' => 'http://127.0.0.1:1'],
            function (): void {
                $history = [];
                $client = createTestableClient(new MockHandler([new Response(200)]), $history);

                $client->get('https://example.com/a');

                expect($history[0]['options']['proxy'])->toBe(['https' => 'http://127.0.0.1:1']);
            },
        );
    });

    it('reaches the pinned address directly when an environment proxy points elsewhere', function (): void {
        $server = startPinningTestServer();

        try {
            withEnvironment(
                ['HTTP_PROXY' => 'http://127.0.0.1:1', 'http_proxy' => 'http://127.0.0.1:1'],
                function () use ($server): void {
                    $client = new GuzzleHttpClient(guzzleConfig());
                    $response = $client->get("http://pinned.marko.invalid:{$server['port']}/hook", [
                        'resolve_to' => '127.0.0.1',
                        'allow_redirects' => false,
                    ]);

                    expect($response->statusCode())->toBe(200);
                },
            );
        } finally {
            stopLoopbackTestServer($server);
        }
    });

    it('cannot reach a name that does not resolve without resolve_to', function (): void {
        $client = new GuzzleHttpClient(guzzleConfig(connectTimeout: 5.0));

        expect(fn () => $client->get('http://pinned.marko.invalid/hook'))
            ->toThrow(ConnectionException::class);
    });
});

describe('GuzzleHttpClient max_response_bytes', function (): void {
    it('forwards decode_content false to guzzle', function (): void {
        $mock = new MockHandler([new Response(200, [], 'ok')]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a', ['decode_content' => false]);

        expect($history[0]['options']['decode_content'])->toBeFalse();
    });

    it('does not pass max_response_bytes through to guzzle', function (): void {
        $mock = new MockHandler([new Response(200, [], 'ok')]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a', ['max_response_bytes' => 1000]);

        expect($history[0]['options'])->not->toHaveKey('max_response_bytes');
    });

    it('rejects a response whose Content-Length exceeds the maximum before reading the body', function (): void {
        $mock = new MockHandler([new Response(200, ['Content-Length' => '5000'], 'tiny')]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->get('https://example.com/a', [
            'max_response_bytes' => 1000,
            'http_errors' => false,
        ]))->toThrow(ResponseTooLargeException::class);
    });

    it('throws ResponseTooLargeException when a body without Content-Length exceeds the maximum', function (): void {
        $mock = new MockHandler([new Response(200, [], str_repeat('a', 1001))]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->get('https://example.com/a', ['max_response_bytes' => 1000]))
            ->toThrow(ResponseTooLargeException::class);
    });

    it('releases the max_response_bytes buffer after the request', function (string $body): void {
        $mock = new MockHandler([new Response(200, [], $body)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        try {
            $client->get('https://example.com/a', ['max_response_bytes' => 1000]);
        } catch (ResponseTooLargeException) {
            // The buffer must be released on this path too.
        }

        expect(is_resource($history[0]['options']['sink']))->toBeFalse();
    })->with([
        'within the limit' => ['ok'],
        'over the limit' => [str_repeat('a', 1001)],
    ]);

    it('returns a body whose size equals the maximum unchanged', function (): void {
        $body = str_repeat('a', 1000);
        $mock = new MockHandler([new Response(200, ['Content-Length' => '1000'], $body)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->get('https://example.com/a', ['max_response_bytes' => 1000]);

        expect($response->body())->toBe($body);
    });

    it('applies the maximum per response when following redirects', function (): void {
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://example.com/b'], str_repeat('a', 600)),
            new Response(200, [], str_repeat('b', 600)),
        ]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $response = $client->get('https://example.com/a', [
            'max_response_bytes' => 1000,
            'allow_redirects' => true,
        ]);

        expect($response->body())->toBe(str_repeat('b', 600));
    });

    it('rejects escape-hatch options that would bypass max_response_bytes, before sending', function (
        array $guzzle,
        string $message,
    ): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->get('https://example.com/a', [
            'max_response_bytes' => 1000,
            'guzzle' => $guzzle,
        ]))->toThrow(InvalidRequestOptionException::class, $message)
            ->and($history)->toBeEmpty();
    })->with([
        'sink' => [['sink' => '/dev/null'], "'guzzle.sink'"],
        'on_headers' => [['on_headers' => static fn (): null => null], "'guzzle.on_headers'"],
        'stream' => [['stream' => true], "'guzzle.stream'"],
        'curl write function' => [['curl' => [CURLOPT_WRITEFUNCTION => static fn (): int => 0]], 'CURLOPT_WRITEFUNCTION'],
        'curl header function' => [['curl' => [CURLOPT_HEADERFUNCTION => static fn (): int => 0]], 'CURLOPT_HEADERFUNCTION'],
        'decode_content' => [['decode_content' => false], "'guzzle.decode_content'"],
    ]);

    it('rejects a curl write function combined with resolve_to and max_response_bytes', function (): void {
        $mock = new MockHandler([new Response(200)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect(fn () => $client->get('https://example.com/a', [
            'max_response_bytes' => 1000,
            'resolve_to' => '93.184.215.14',
            'allow_redirects' => false,
            'guzzle' => ['curl' => [CURLOPT_WRITEFUNCTION => static fn (): int => 0]],
        ]))->toThrow(InvalidRequestOptionException::class, 'CURLOPT_WRITEFUNCTION')
            ->and($history)->toBeEmpty();
    });

    it('adds no sink or on_headers when no maximum is set', function (): void {
        $mock = new MockHandler([new Response(200, [], 'ok')]);
        $history = [];
        $client = createTestableClient($mock, $history);

        $client->get('https://example.com/a');

        expect($history[0]['options'])->not->toHaveKey('on_headers')
            ->and($history[0]['options'])->not->toHaveKey('sink');
    });

    it('reads the whole body when no maximum is set', function (): void {
        $body = str_repeat('a', 100_000);
        $mock = new MockHandler([new Response(200, [], $body)]);
        $history = [];
        $client = createTestableClient($mock, $history);

        expect($client->get('https://example.com/a')->body())->toBe($body);
    });

    it('aborts a real transfer once the maximum is exceeded', function (): void {
        $server = startLoopbackTestServer(<<<'PHP'
            <?php
            set_time_limit(0);
            header('Content-Type: application/octet-stream');
            $chunk = str_repeat('a', 65536);
            for ($sent = 0; $sent < 1024; $sent++) {
                echo $chunk;
                flush();
            }
            PHP);

        try {
            $client = new GuzzleHttpClient(guzzleConfig());
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $thrown = null;

            try {
                $client->get("http://127.0.0.1:{$server['port']}/big", ['max_response_bytes' => 65536]);
            } catch (HttpException $exception) {
                $thrown = $exception;
            }

            $growth = memory_get_peak_usage() - $before;

            expect($thrown)->toBeInstanceOf(ResponseTooLargeException::class)
                ->and($growth)->toBeLessThan(16 * 1024 * 1024);
        } finally {
            stopLoopbackTestServer($server);
        }
    });
});

/**
 * Runs $callback with the given environment variables set, then restores each one.
 * The $_SERVER copy is cleared too, because Guzzle reads it before getenv().
 *
 * @param array<string, string> $variables
 */
function withEnvironment(
    array $variables,
    Closure $callback,
): void {
    $originals = [];
    $serverOriginals = [];

    foreach (array_keys($variables) as $name) {
        $originals[$name] = getenv($name);

        if (array_key_exists($name, $_SERVER)) {
            $serverOriginals[$name] = $_SERVER[$name];
            unset($_SERVER[$name]);
        }
    }

    try {
        foreach ($variables as $name => $value) {
            putenv("$name=$value");
        }

        $callback();
    } finally {
        foreach ($originals as $name => $original) {
            putenv($original === false ? $name : "$name=$original");
        }

        foreach ($serverOriginals as $name => $original) {
            $_SERVER[$name] = $original;
        }
    }
}

/**
 * Starts PHP's built-in server on a free loopback port, answering every request with its Host header.
 *
 * @return array{process: resource, port: int, router: string}
 */
function startPinningTestServer(): array
{
    return startLoopbackTestServer('<?php echo $_SERVER["HTTP_HOST"] ?? "";');
}

/**
 * Starts PHP's built-in server on a free loopback port, routing every request to $routerCode.
 *
 * @return array{process: resource, port: int, router: string}
 */
function startLoopbackTestServer(
    string $routerCode,
): array {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $router = sys_get_temp_dir() . '/marko-loopback-router-' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($router, $routerCode);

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
        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline) {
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

    throw new RuntimeException("The loopback test server did not start on port $port.");
}

/**
 * @param array{process: resource, port: int, router: string} $server
 */
function stopLoopbackTestServer(
    array $server,
): void {
    proc_terminate($server['process']);
    proc_close($server['process']);
    unlink($server['router']);
}
