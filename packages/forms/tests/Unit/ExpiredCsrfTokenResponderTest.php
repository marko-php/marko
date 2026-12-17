<?php

declare(strict_types=1);

use Marko\Forms\Exceptions\FormsException;
use Marko\Forms\ExpiredCsrfTokenResponder;
use Marko\Forms\FlashedFormStateWriter;
use Marko\Forms\Tests\Fixtures\FormsHarness;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\UploadedFile;
use Marko\Security\Exceptions\CsrfTokenMismatchException;
use Marko\Testing\Fake\FakeSession;

/**
 * A post that fails the test when its body is read: a foreign post's input is never touched.
 */
readonly class UnreadablePostRequest extends Request
{
    public function post(
        ?string $key = null,
        mixed $default = null,
    ): never {
        throw new LogicException('The post body of a cross-origin request must not be read.');
    }
}

/**
 * @param array<string, string> $headers HTTP_* server keys
 */
function unreadablePost(
    array $headers = [],
): Request {
    return new UnreadablePostRequest(server: array_replace([
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/register',
        'HTTP_HOST' => 'example.com',
    ], $headers));
}

/**
 * @param array<string, mixed> $config
 */
function expiredCsrfHarness(
    array $config = [],
): FormsHarness {
    return new FormsHarness(array_replace([
        'forms.csrf_expired.redirect' => true,
        'forms.csrf_expired.message' => 'Your session expired. Please try again.',
    ], $config));
}

function expireCsrfToken(
    FormsHarness $harness,
    Request $request,
): ?Response {
    return new ExpiredCsrfTokenResponder($harness->session, $harness->writer, $harness->config)
        ->respond(CsrfTokenMismatchException::invalidToken(), $request);
}

describe('ExpiredCsrfTokenResponder', function (): void {
    it(
        'redirects a same-origin post with an expired token back with the message and the old input',
        function (): void {
            $harness = expiredCsrfHarness();
            $avatar = new UploadedFile('/tmp/php123', 'me.png', 'image/png', 10);

            $response = expireCsrfToken($harness, FormsHarness::post(
                [
                    'name' => 'Ann',
                    '_token' => 'expired-token',
                    'password' => 'hunter2',
                    'avatar' => $avatar,
                ],
                ['HTTP_REFERER' => 'https://example.com/register?step=2'],
            ));
            $harness->nextRequest();

            expect($response?->statusCode())->toBe(303)
                ->and($response?->headers()['Location'])->toBe('/register?step=2')
                ->and($harness->state->errors()->all())->toBe([
                    ExpiredCsrfTokenResponder::ERROR_KEY => ['Your session expired. Please try again.'],
                ])
                ->and($harness->state->old('name'))->toBe('Ann')
                ->and($harness->state->old('_token'))->toBeNull()
                ->and($harness->state->old('password'))->toBeNull()
                ->and($harness->state->old('avatar'))->toBeNull();
        },
    );

    it(
        'redirects a cross-origin post to the fallback with the message and no input',
        function (string $referer): void {
            $harness = expiredCsrfHarness();

            $response = expireCsrfToken($harness, unreadablePost(['HTTP_REFERER' => $referer]));
            $harness->nextRequest();

            expect($response?->statusCode())->toBe(303)
                ->and($response?->headers()['Location'])->toBe('/home')
                ->and($harness->state->errors()->all())->toBe([
                    ExpiredCsrfTokenResponder::ERROR_KEY => ['Your session expired. Please try again.'],
                ])
                ->and($harness->flashData->get(FlashedFormStateWriter::OLD_INPUT_KEY))->toBeArray()->toBeEmpty();
        },
    )->with([
        'other host' => 'https://evil.example/register',
        'other port' => 'https://example.com:8443/register',
        'subdomain' => 'https://evil.example.com/register',
    ]);

    it('redirects a post without a Referer to the fallback with the message and no input', function (): void {
        $harness = expiredCsrfHarness();

        $response = expireCsrfToken($harness, unreadablePost());
        $harness->nextRequest();

        expect($response?->statusCode())->toBe(303)
            ->and($response?->headers()['Location'])->toBe('/home')
            ->and($harness->state->errors()->all())->toBe([
                ExpiredCsrfTokenResponder::ERROR_KEY => ['Your session expired. Please try again.'],
            ])
            ->and($harness->flashData->get(FlashedFormStateWriter::OLD_INPUT_KEY))->toBeArray()->toBeEmpty();
    });

    it('passes when the redirect is not enabled', function (): void {
        $harness = expiredCsrfHarness(['forms.csrf_expired.redirect' => false]);

        $response = expireCsrfToken($harness, FormsHarness::post(
            ['name' => 'Ann'],
            ['HTTP_REFERER' => 'https://example.com/register'],
        ));
        $harness->nextRequest();

        expect($response)->toBeNull()
            ->and($harness->state->hasErrors())->toBeFalse()
            ->and($harness->state->old('name'))->toBeNull();
    });

    it('passes for requests that want JSON or send JSON', function (array $headers): void {
        $harness = expiredCsrfHarness();

        $response = expireCsrfToken($harness, FormsHarness::post(
            ['name' => 'Ann'],
            ['HTTP_REFERER' => 'https://example.com/register', ...$headers],
        ));
        $harness->nextRequest();

        expect($response)->toBeNull()
            ->and($harness->state->hasErrors())->toBeFalse();
    })->with([
        'wants JSON' => [['HTTP_ACCEPT' => 'application/json']],
        'sends JSON' => [['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html']],
    ]);

    it('passes when the route has no session', function (): void {
        $harness = expiredCsrfHarness();
        $responder = new ExpiredCsrfTokenResponder(new FakeSession(), $harness->writer, $harness->config);

        $response = $responder->respond(
            CsrfTokenMismatchException::invalidToken(),
            FormsHarness::post(headers: ['HTTP_REFERER' => 'https://example.com/register']),
        );
        $harness->nextRequest();

        expect($response)->toBeNull()
            ->and($harness->state->hasErrors())->toBeFalse();
    });

    it('throws when the message is blank', function (string $message): void {
        $harness = expiredCsrfHarness(['forms.csrf_expired.message' => $message]);

        expect(fn () => expireCsrfToken($harness, FormsHarness::post()))
            ->toThrow(FormsException::class, 'forms.csrf_expired.message');
    })->with([
        'empty' => '',
        'blank' => " \t ",
    ]);

    it('passes on other HTTP exceptions', function (): void {
        $harness = expiredCsrfHarness();
        $responder = new ExpiredCsrfTokenResponder($harness->session, $harness->writer, $harness->config);

        $response = $responder->respond(
            HttpException::notFound(),
            FormsHarness::post(headers: ['HTTP_REFERER' => 'https://example.com/register']),
        );
        $harness->nextRequest();

        expect($response)->toBeNull()
            ->and($harness->state->hasErrors())->toBeFalse();
    });
});
