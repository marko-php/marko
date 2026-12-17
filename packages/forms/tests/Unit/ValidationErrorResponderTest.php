<?php

declare(strict_types=1);

use Marko\Forms\Tests\Fixtures\FormsHarness;
use Marko\Forms\ValidationErrorResponder;
use Marko\Routing\Attributes\HttpExceptionResponder;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\HttpExceptionResponderInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\Http\UploadedFile;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;
use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Validation\ValidationErrors;

/**
 * A redirect Location that cannot leave the request's own origin.
 */
function expectLocalLocation(
    ?string $location,
): void {
    $beforeQuery = explode('?', (string) $location, 2)[0];
    $startsLocally = $location === '/'
        || preg_match('/\A\/[^\/\\\\]/', (string) $location) === 1;

    expect($location)->not->toBeNull()
        ->and($startsLocally)->toBeTrue()
        ->and(preg_match('/[\x00-\x20\x7F]/', (string) $location))->toBe(0)
        ->and(str_contains($beforeQuery, '\\'))->toBeFalse();
}

/**
 * A form post resolved the way the router does it, behind the trusted proxy 10.0.0.1.
 *
 * @param array<string, string> $headers HTTP_* server keys
 */
function validationResponderResolvedPost(
    array $headers,
): Request {
    $config = new FakeConfigRepository([
        'routing.trusted_proxies' => ['10.0.0.1'],
        'routing.trusted_proxy_headers' => 'x-forwarded',
    ]);
    $request = FormsHarness::post(headers: $headers);
    $origin = new TrustedProxies(new RoutingConfig($config))->resolve($headers);

    return $origin === null ? $request : $request->withForwardedOrigin($origin);
}

describe('ValidationErrorResponder', function (): void {
    it('is a discoverable HTTP exception responder', function (): void {
        $attributes = new ReflectionClass(ValidationErrorResponder::class)->getAttributes(
            HttpExceptionResponder::class,
        );

        expect(new FormsHarness()->responder)->toBeInstanceOf(HttpExceptionResponderInterface::class)
            ->and($attributes)->toHaveCount(1);
    });

    it('is registered for validation exceptions only', function (): void {
        $attribute = new ReflectionClass(ValidationErrorResponder::class)
            ->getAttributes(HttpExceptionResponder::class)[0]
            ->newInstance();

        expect($attribute->exception)->toBe(ValidationException::class)
            ->and($attribute->method)->toBeNull()
            ->and($attribute->path)->toBeNull();
    });

    it('passes on HTTP exceptions other than ValidationException', function (): void {
        $harness = new FormsHarness();

        expect($harness->responder->respond(HttpException::notFound(), FormsHarness::post()))->toBeNull();
    });

    it('redirects a failed POST back to the same-origin Referer with 303', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            ['email' => ''],
            ['HTTP_REFERER' => 'https://example.com/register?plan=pro'],
        ));

        expect($response?->statusCode())->toBe(303)
            ->and($response?->headers()['Location'])->toBe('/register?plan=pro');
    });

    it('flashes the errors and old input for the next request', function (): void {
        $harness = new FormsHarness();

        $harness->failValidation(FormsHarness::post(
            ['name' => 'Ann', 'email' => 'not-an-email'],
            ['HTTP_REFERER' => 'https://example.com/register'],
        ), ['email' => ['The email must be a valid email address.']]);
        $harness->nextRequest();

        expect($harness->state->hasErrors())->toBeTrue()
            ->and($harness->state->errors()->all())->toBe(['email' => ['The email must be a valid email address.']])
            ->and($harness->state->old('name'))->toBe('Ann')
            ->and($harness->state->old('email'))->toBe('not-an-email');
    });

    it('drops the flashed state on the request after the next one', function (): void {
        $harness = new FormsHarness();

        $harness->failValidation(FormsHarness::post(['name' => 'Ann']));
        $harness->nextRequest();
        $harness->nextRequest();

        expect($harness->state->hasErrors())->toBeFalse()
            ->and($harness->state->old('name'))->toBeNull();
    });

    it('never flashes passwords, the CSRF token or uploaded files', function (): void {
        $harness = new FormsHarness();
        $avatar = new UploadedFile('/tmp/php123', 'me.png', 'image/png', 10);

        $harness->failValidation(FormsHarness::post([
            'name' => 'Ann',
            '_token' => 'secret-token',
            'password' => 'hunter2',
            'password_confirmation' => 'hunter2',
            'current_password' => 'old',
            'avatar' => $avatar,
            'gallery' => [$avatar, 'caption'],
        ]));
        $harness->nextRequest();

        expect($harness->state->old('name'))->toBe('Ann')
            ->and($harness->state->old('_token'))->toBeNull()
            ->and($harness->state->old('password'))->toBeNull()
            ->and($harness->state->old('password_confirmation'))->toBeNull()
            ->and($harness->state->old('current_password'))->toBeNull()
            ->and($harness->state->old('avatar'))->toBeNull()
            ->and($harness->state->old('gallery'))->toBe([1 => 'caption']);
    });

    it('redirects to the fallback when the Referer has another origin', function (string $referer): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));

        expect($response?->statusCode())->toBe(303)
            ->and($response?->headers()['Location'])->toBe('/home');
    })->with([
        'other host' => 'https://evil.example/register',
        'subdomain' => 'https://evil.example.com/register',
        'other port' => 'https://example.com:8443/register',
        'protocol-relative' => '//evil.example/register',
        'not http' => 'javascript://example.com/%0Aalert(1)',
        'relative path' => '/register',
        'garbage' => 'http:///nothing',
    ]);

    it('redirects to the fallback when the request has no Referer', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post());

        expect($response?->statusCode())->toBe(303)
            ->and($response?->headers()['Location'])->toBe('/home');
    });

    it('redirects to the fallback when the request has no Host', function (): void {
        $harness = new FormsHarness();
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'HTTP_REFERER' => 'https://example.com/register'],
        );

        $response = $harness->failValidation($request);

        expect($response?->headers()['Location'])->toBe('/home');
    });

    it(
        'redirects back to a Referer on the visitor\'s host behind a trusted proxy that changes the Host header',
        function (): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(validationResponderResolvedPost([
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_HOST' => 'app.internal:8080',
                'HTTP_X_FORWARDED_HOST' => 'example.com',
                'HTTP_REFERER' => 'https://example.com/register',
            ]));

            expect($response?->headers()['Location'])->toBe('/register');
        },
    );

    it('redirects to the fallback when an untrusted address forwards the Referer\'s host', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(validationResponderResolvedPost([
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_HOST' => 'app.internal',
            'HTTP_X_FORWARDED_HOST' => 'example.com',
            'HTTP_REFERER' => 'https://example.com/register',
        ]));

        expect($response?->headers()['Location'])->toBe('/home');
    });

    it('redirects to the fallback when the request has a server name but no Host', function (): void {
        $harness = new FormsHarness();
        $request = new Request(server: [
            'REQUEST_METHOD' => 'POST',
            'SERVER_NAME' => 'example.com',
            'HTTP_REFERER' => 'https://example.com/register',
        ]);

        $response = $harness->failValidation($request);

        expect($response?->headers()['Location'])->toBe('/home');
    });

    it(
        'matches the Referer origin ignoring case, default ports and scheme',
        function (string $referer, string $host): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(FormsHarness::post(
                headers: ['HTTP_REFERER' => $referer, 'HTTP_HOST' => $host],
            ));

            expect($response?->headers()['Location'])->toBe('/register');
        },
    )->with([
        'case' => ['https://EXAMPLE.com/register', 'example.COM'],
        'default port' => ['https://example.com:443/register', 'example.com'],
        'explicit port on both' => ['http://localhost:8000/register', 'localhost:8000'],
        'tls proxy' => ['https://example.com/register', 'example.com:80'],
    ]);

    it('never redirects to a protocol-relative path taken from the Referer', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://example.com//evil.example/x'],
        ));

        expect($response?->headers()['Location'])->toBe('/evil.example/x');
    });

    it(
        'passes for requests that want JSON or send JSON so they get the 422 response',
        function (array $headers): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(FormsHarness::post(['name' => 'Ann'], $headers));
            $harness->nextRequest();

            expect($response)->toBeNull()
                ->and($harness->state->hasErrors())->toBeFalse();
        },
    )->with([
        'accepts json' => [['HTTP_ACCEPT' => 'application/json']],
        'json body' => [['CONTENT_TYPE' => 'application/json']],
    ]);

    it('redirects a form post whose Accept prefers HTML over JSON', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            ['name' => 'Ann'],
            ['HTTP_ACCEPT' => 'text/html, application/json;q=0.5'],
        ));

        expect($response?->statusCode())->toBe(303);
    });

    it('passes for a JSON body even when Accept asks for HTML', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            ['name' => 'Ann'],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html'],
        ));
        $harness->nextRequest();

        expect($response)->toBeNull()
            ->and($harness->state->hasErrors())->toBeFalse();
    });

    it('passes when the route has no session', function (): void {
        $harness = new FormsHarness();
        $responder = new ValidationErrorResponder(new FakeSession(), $harness->writer, $harness->config);
        $exception = ValidationException::withErrors(new ValidationErrors(['email' => ['Required.']]));

        expect($responder->respond($exception, FormsHarness::post()))->toBeNull();
    });

    it('works with a session that is armed but not started yet', function (): void {
        $harness = new FormsHarness();
        $session = new FakeSession();
        $session->arm();
        $responder = new ValidationErrorResponder($session, $harness->writer, $harness->config);
        $exception = ValidationException::withErrors(new ValidationErrors(['email' => ['Required.']]));

        $response = $responder->respond($exception, FormsHarness::post());

        expect($response?->statusCode())->toBe(303);
    });

    it('keeps raw square brackets in the Referer query', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://example.com/products?filter[color]=red'],
        ));
        $location = $response?->headers()['Location'];

        expectLocalLocation($location);
        expect($location)->toBe('/products?filter[color]=red');
    });

    it(
        'ignores ports 80 and 443 on either side whatever the scheme',
        function (string $referer, string $host): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(FormsHarness::post(
                headers: ['HTTP_REFERER' => $referer, 'HTTP_HOST' => $host],
            ));
            $location = $response?->headers()['Location'];

            expectLocalLocation($location);
            expect($location)->toBe('/register');
        },
    )->with([
        'http referer on 443' => ['http://example.com:443/register', 'example.com'],
        'host on 443' => ['http://example.com/register', 'example.com:443'],
        'https referer on 80' => ['https://example.com:80/register', 'example.com'],
    ]);

    it(
        'keeps encoded slashes and backslashes encoded in the redirect',
        function (string $referer, string $path): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));
            $location = $response?->headers()['Location'];

            expectLocalLocation($location);
            expect($location)->toBe($path);
        },
    )->with([
        'encoded slashes' => ['https://example.com/%2F%2Fevil.test/x', '/%2F%2Fevil.test/x'],
        'encoded backslashes' => ['https://example.com/%5C%5Cevil.test/x', '/%5C%5Cevil.test/x'],
        'encoded tab' => ['https://example.com/%09/evil.test/x', '/%09/evil.test/x'],
    ]);

    it('strips mixed leading slashes and backslashes from the Referer path', function (string $referer): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));
        $location = $response?->headers()['Location'];

        expectLocalLocation($location);
        expect($location)->toBe('/evil.test/x');
    })->with([
        'backslash' => 'https://example.com/\evil.test/x',
        'slash backslash mix' => 'https://example.com/\/\evil.test/x',
        'many slashes' => 'https://example.com////evil.test/x',
    ]);

    it('falls back for a malformed Referer that names another host', function (string $referer): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));

        expect($response?->headers()['Location'])->toBe('/home');
    })->with([
        'leading space' => ' https://evil.test/x',
        'no slashes' => 'https:evil.test/x',
        'one slash' => 'https:/evil.test/x',
        'two backslashes' => 'https:\\\\evil.test/x',
        'backslash before at' => 'https://evil.test\@example.org/x',
    ]);

    it('falls back when a backslash hides another host in front of the request host', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://evil.example\@example.com/register'],
        ));

        expect($response?->headers()['Location'])->toBe('/home');
    });

    it(
        'redirects only to a local path for a malformed Referer a browser repairs',
        function (string $referer, string $path): void {
            $harness = new FormsHarness();

            $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));
            $location = $response?->headers()['Location'];

            expectLocalLocation($location);
            expect($location)->toBe($path);
        },
    )->with([
        'backslash after the host' => ['https://example.com\@evil.example/x', '/@evil.example/x'],
        'leading space' => [' https://example.com/x', '/x'],
        'no slashes' => ['https:example.com/x', '/x'],
        'one slash' => ['https:/example.com/x', '/x'],
        'two backslashes' => ['https:\\\\example.com/x', '/x'],
    ]);

    it('stays local when a repaired Referer puts another host in the path', function (string $referer): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(headers: ['HTTP_REFERER' => $referer]));
        $location = $response?->headers()['Location'];

        expectLocalLocation($location);
        expect($location)->toBe('/evil.test/x');
    })->with([
        'double backslash' => 'https://example.com\\\\evil.test/x',
        'tab between slashes' => "https://example.com/\t/evil.test/x",
        'newline between slashes' => "https://example.com/\r\n/evil.test/x",
        'dot segment' => 'https://example.com/.//evil.test/x',
        'parent segment' => 'https://example.com/a/..//evil.test/x',
        'encoded dot segment' => 'https://example.com/%2e//evil.test/x',
    ]);

    it('redirects to the path a browser would request for the Referer', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://example.com/a/../register?x=1'],
        ));
        $location = $response?->headers()['Location'];

        expectLocalLocation($location);
        expect($location)->toBe('/register?x=1');
    });

    it('matches an internationalised Referer host against its punycode Host header', function (): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://exämple.com/register', 'HTTP_HOST' => 'xn--exmple-cua.com'],
        ));
        $location = $response?->headers()['Location'];

        expectLocalLocation($location);
        expect($location)->toBe('/register');
    });

    it('falls back when the Host header is more than a host and port', function (string $host): void {
        $harness = new FormsHarness();

        $response = $harness->failValidation(FormsHarness::post(
            headers: ['HTTP_REFERER' => 'https://example.com/register', 'HTTP_HOST' => $host],
        ));

        expect($response?->headers()['Location'])->toBe('/home');
    })->with([
        'userinfo' => 'user@example.com',
        'path' => 'example.com/x',
    ]);
});
