<?php

declare(strict_types=1);

use Marko\Core\Attributes\Hidden;
use Marko\Core\Support\HiddenProperties;
use Marko\Routing\Http\Cookie;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\Http\Support\HeaderRecordingResponse;

readonly class HiddenResponseAccount implements JsonSerializable
{
    public function __construct(
        public string $name,
        #[Hidden] public string $password,
    ) {}

    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}

readonly class HiddenResponsePlainAccount
{
    public function __construct(
        public string $name,
        #[Hidden] public string $password,
    ) {}
}

it('accepts status code, headers, and body', function (): void {
    $response = new Response(
        body: 'Hello World',
        statusCode: 201,
        headers: ['X-Custom-Header' => 'custom-value'],
    );

    expect($response->body())->toBe('Hello World')
        ->and($response->statusCode())->toBe(201)
        ->and($response->headers())->toBe(['X-Custom-Header' => 'custom-value']);
});

it('defaults to 200 status code', function (): void {
    $response = new Response(body: 'Hello');

    expect($response->statusCode())->toBe(200)
        ->and($response->headers())->toBeEmpty();
});

it('creates JSON response with correct content-type', function (): void {
    $data = ['name' => 'John', 'age' => 30];
    $response = Response::json($data);

    expect($response->body())->toBe('{"name":"John","age":30}')
        ->and($response->headers())->toHaveKey('Content-Type')
        ->and($response->headers()['Content-Type'])->toBe('application/json')
        ->and($response->statusCode())->toBe(200);
});

it('writes dates in a JSON response as RFC 3339 strings', function (): void {
    $post = new class ()
    {
        public DateTimeImmutable $createdAt;

        /** @var array<string, DateTimeImmutable> */
        public array $history = [];

        public function __construct()
        {
            $this->createdAt = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York'));
            $this->history = ['edited' => new DateTimeImmutable('2026-12-19 10:00:00', new DateTimeZone('UTC'))];
        }
    };

    expect(Response::json($post)->body())->toBe(
        '{"createdAt":"2026-12-18T09:30:00-05:00","history":{"edited":"2026-12-19T10:00:00+00:00"}}',
    );
});

it('leaves a date that the app formatted itself as it is', function (): void {
    $date = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York'));

    expect(Response::json(['createdAt' => $date->format('d/m/Y')])->body())->toBe('{"createdAt":"18\/12\/2026"}');
});

it('leaves a hidden property out of a json response', function (): void {
    $account = new HiddenResponseAccount(name: 'Alice', password: 'secret');
    $plain = new HiddenResponsePlainAccount(name: 'Bob', password: 'secret');

    expect(Response::json($account)->body())->toBe('{"name":"Alice"}')
        ->and(Response::json($plain)->body())->toBe('{"name":"Bob"}')
        ->and(Response::json(['user' => $account, 'others' => [$plain]])->body())
        ->toBe('{"user":{"name":"Alice"},"others":[{"name":"Bob"}]}');
});

it('creates JSON response with custom status code', function (): void {
    $data = ['error' => 'Not Found'];
    $response = Response::json($data, 404);

    expect($response->statusCode())->toBe(404)
        ->and($response->headers()['Content-Type'])->toBe('application/json');
});

it('creates HTML response with correct content-type', function (): void {
    $html = '<html><body>Hello World</body></html>';
    $response = Response::html($html);

    expect($response->body())->toBe($html)
        ->and($response->headers())->toHaveKey('Content-Type')
        ->and($response->headers()['Content-Type'])->toBe('text/html; charset=utf-8')
        ->and($response->statusCode())->toBe(200);
});

it('creates HTML response with custom status code', function (): void {
    $html = '<html><body>Not Found</body></html>';
    $response = Response::html($html, 404);

    expect($response->statusCode())->toBe(404)
        ->and($response->headers()['Content-Type'])->toBe('text/html; charset=utf-8');
});

it('creates redirect response with Location header', function (): void {
    $response = Response::redirect('/dashboard');

    expect($response->headers())->toHaveKey('Location')
        ->and($response->headers()['Location'])->toBe('/dashboard')
        ->and($response->statusCode())->toBe(302)
        ->and($response->body())->toBe('');
});

it('creates redirect response with custom status code', function (): void {
    $response = Response::redirect('/new-location', 301);

    expect($response->statusCode())->toBe(301)
        ->and($response->headers()['Location'])->toBe('/new-location');
});

it('returns a new instance from withHeader leaving the original unchanged', function (): void {
    $response = new Response(body: 'Hello');

    $decorated = $response->withHeader('X-Custom-Header', 'custom-value');

    expect($decorated)->not->toBe($response)
        ->and($response->headers())->toBeEmpty();
});

it('merges the new header into the existing headers', function (): void {
    $response = new Response(body: 'Hello', headers: ['X-Existing' => 'existing-value']);

    $decorated = $response->withHeader('X-Custom-Header', 'custom-value');

    expect($decorated->headers())->toBe([
        'X-Existing' => 'existing-value',
        'X-Custom-Header' => 'custom-value',
    ]);
});

it('merges a map of headers with withHeaders', function (): void {
    $response = new Response(body: 'Hello', headers: ['X-Existing' => 'existing-value']);

    $decorated = $response->withHeaders([
        'X-First' => 'first-value',
        'X-Second' => 'second-value',
    ]);

    expect($decorated->headers())->toBe([
        'X-Existing' => 'existing-value',
        'X-First' => 'first-value',
        'X-Second' => 'second-value',
    ]);
});

it('returns a new instance from withStatus leaving the original unchanged', function (): void {
    $response = new Response(body: 'Hello', statusCode: 200);

    $decorated = $response->withStatus(404);

    expect($decorated)->not->toBe($response)
        ->and($decorated->statusCode())->toBe(404)
        ->and($response->statusCode())->toBe(200);
});

it('returns a new instance from withCookie leaving the original unchanged', function (): void {
    $response = new Response(body: 'Hello');
    $cookie = new Cookie(name: 'session_id', value: 'abc123');

    $decorated = $response->withCookie($cookie);

    expect($decorated)->not->toBe($response)
        ->and($response->cookies())->toBeEmpty();
});

it('accumulates cookies that differ in name path or domain', function (): void {
    $response = new Response(body: 'Hello');
    $sessionCookie = new Cookie(name: 'session_id', value: 'abc123');
    $adminPathCookie = new Cookie(name: 'session_id', value: 'def456', path: '/admin');
    $apiDomainCookie = new Cookie(name: 'session_id', value: 'ghi789', domain: 'api.example.com');

    $decorated = $response
        ->withCookie($sessionCookie)
        ->withCookie($adminPathCookie)
        ->withCookie($apiDomainCookie);

    expect($decorated->cookies())->toBe([$sessionCookie, $adminPathCookie, $apiDomainCookie]);
});

it('replaces a cookie matching an existing name path and domain', function (): void {
    $response = new Response(body: 'Hello');
    $original = new Cookie(name: 'session_id', value: 'abc123', path: '/', domain: 'example.com');
    $replacement = new Cookie(name: 'session_id', value: 'xyz999', path: '/', domain: 'example.com');

    $decorated = $response
        ->withCookie($original)
        ->withCookie($replacement);

    expect($decorated->cookies())->toBe([$replacement]);
});

it('keeps cookies out of the headers collection', function (): void {
    $response = new Response(body: 'Hello', headers: ['X-Existing' => 'existing-value']);
    $cookie = new Cookie(name: 'session_id', value: 'abc123');

    $decorated = $response->withCookie($cookie);

    expect($decorated->headers())->toBe(['X-Existing' => 'existing-value']);
});

it('outputs headers and body when sent', function (): void {
    $response = new Response(
        body: 'Hello World',
        statusCode: 201,
        headers: ['X-Custom-Header' => 'custom-value'],
    );

    ob_start();
    $response->send();
    $output = ob_get_clean();

    expect($output)->toBe('Hello World');
});

it('returns regular headers as name colon value lines', function (): void {
    $response = new Response(
        body: 'Hello',
        headers: ['X-Custom-Header' => 'custom-value', 'Content-Type' => 'text/plain'],
    );

    expect($response->headerLines())->toBe([
        'X-Custom-Header: custom-value',
        'Content-Type: text/plain',
    ]);
});

it('returns a distinct set-cookie line for each cookie', function (): void {
    $response = new Response(body: 'Hello');
    $sessionCookie = new Cookie(name: 'session_id', value: 'abc123');
    $csrfCookie = new Cookie(name: 'csrf_token', value: 'def456');

    $decorated = $response
        ->withCookie($sessionCookie)
        ->withCookie($csrfCookie);

    expect($decorated->headerLines())->toBe([
        'Set-Cookie: ' . $sessionCookie->toSetCookieString(),
        'Set-Cookie: ' . $csrfCookie->toSetCookieString(),
    ]);
});

it('returns only regular header lines when the response has no cookies', function (): void {
    $response = new Response(body: 'Hello', headers: ['X-Custom-Header' => 'custom-value']);

    expect($response->headerLines())->toBe(['X-Custom-Header: custom-value']);
});

it('preserves cookie order in the emitted lines', function (): void {
    $response = new Response(body: 'Hello');
    $thirdCookie = new Cookie(name: 'third', value: '3');
    $firstCookie = new Cookie(name: 'first', value: '1');
    $secondCookie = new Cookie(name: 'second', value: '2');

    $decorated = $response
        ->withCookie($thirdCookie)
        ->withCookie($firstCookie)
        ->withCookie($secondCookie);

    expect($decorated->headerLines())->toBe([
        'Set-Cookie: ' . $thirdCookie->toSetCookieString(),
        'Set-Cookie: ' . $firstCookie->toSetCookieString(),
        'Set-Cookie: ' . $secondCookie->toSetCookieString(),
    ]);
});

describe('withoutBody', function (): void {
    it('removes the body while keeping status headers and cookies', function (): void {
        $cookie = new Cookie(name: 'session_id', value: 'abc123');
        $response = new Response(body: 'Hello', statusCode: 201, headers: ['X-Custom' => 'value'])
            ->withCookie($cookie);

        $stripped = $response->withoutBody();

        expect($stripped->body())->toBe('')
            ->and($stripped->statusCode())->toBe(201)
            ->and($stripped->headers())->toBe(['X-Custom' => 'value'])
            ->and($stripped->cookies())->toBe([$cookie])
            ->and($response->body())->toBe('Hello');
    });

    it('preserves the concrete response subclass when removing the body', function (): void {
        $response = new class ('Hello') extends Response {};

        expect($response->withoutBody())->toBeInstanceOf($response::class);
    });

    it('reports whether the body was omitted', function (): void {
        $response = new Response(body: '');

        expect($response->isBodyOmitted())->toBeFalse()
            ->and($response->withoutBody()->isBodyOmitted())->toBeTrue();
    });

    it('outputs nothing when a response without body is sent', function (): void {
        $response = new Response(body: 'Hello World')->withoutBody();

        ob_start();
        $response->send();
        $output = ob_get_clean();

        expect($output)->toBe('');
    });
});

describe('header emission', function (): void {
    it('emits one set-cookie header per cookie without replacing the previous one', function (): void {
        $sessionCookie = new Cookie(name: 'marko_session', value: 'abc', path: '/');
        $rememberCookie = new Cookie(name: 'remember_session', value: 'sel:val', path: '/');

        $response = new HeaderRecordingResponse(body: 'ok')
            ->withCookie($sessionCookie)
            ->withCookie($rememberCookie);

        ob_start();
        $response->send();
        ob_end_clean();

        expect($response->emitted)->toBe([
            ['line' => 'Set-Cookie: ' . $sessionCookie->toSetCookieString(), 'replace' => false],
            ['line' => 'Set-Cookie: ' . $rememberCookie->toSetCookieString(), 'replace' => false],
        ]);
    });

    it('emits regular headers replacing any earlier header of the same name', function (): void {
        $cookie = new Cookie(name: 'session_id', value: 'abc123');

        $response = new HeaderRecordingResponse(
            body: 'ok',
            headers: ['Content-Type' => 'text/plain', 'X-Custom-Header' => 'custom-value'],
        )->withCookie($cookie);

        ob_start();
        $response->send();
        ob_end_clean();

        expect($response->emitted)->toBe([
            ['line' => 'Content-Type: text/plain', 'replace' => true],
            ['line' => 'X-Custom-Header: custom-value', 'replace' => true],
            ['line' => 'Set-Cookie: ' . $cookie->toSetCookieString(), 'replace' => false],
        ]);
    });

    it('emits no headers once headers have already been sent', function (): void {
        $response = new HeaderRecordingResponse(body: 'ok')
            ->withCookie(new Cookie(name: 'a', value: '1'));
        $response->headersSent = true;

        ob_start();
        $response->send();
        ob_end_clean();

        expect($response->emitted)->toBe([]);
    });
});
