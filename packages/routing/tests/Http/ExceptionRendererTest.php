<?php

declare(strict_types=1);

use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

class ExceptionRendererMisplacedHidden
{
    public string $name = 'Ada';

    /** @noinspection PhpUnused - Misplaced on purpose: JSON never contains a private property */
    #[Hidden]
    private string $secret = 'x';
}

function exceptionRendererJsonRequest(
    string $accept = 'application/json',
): Request {
    return new Request(server: ['HTTP_ACCEPT' => $accept]);
}

/**
 * Run the callback with error_log() pointed at a fresh file.
 *
 * @return array{result: Response, log: string}
 */
function exceptionRendererErrorLog(
    Closure $callback,
): array {
    $file = sys_get_temp_dir() . '/exception-renderer-log-' . bin2hex(random_bytes(8));
    $previous = ini_set('error_log', $file);

    try {
        $result = $callback();
    } finally {
        ini_set('error_log', $previous === false ? '' : $previous);
    }

    $log = is_file($file) ? (string) file_get_contents($file) : '';

    if (is_file($file)) {
        unlink($file);
    }

    return ['result' => $result, 'log' => $log];
}

describe('ExceptionRenderer', function (): void {
    it('renders JSON when Accept contains application/json', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::notFound('Post not found.'),
            exceptionRendererJsonRequest('text/html;q=0.9, application/json'),
        );

        expect($response->statusCode())->toBe(404)
            ->and($response->headers()['Content-Type'])->toBe('application/json')
            ->and(json_decode($response->body(), true))->toBe(['message' => 'Post not found.']);
    });

    it('renders JSON when Accept contains a +json media type', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::forbidden(),
            exceptionRendererJsonRequest('application/problem+json'),
        );

        expect($response->headers()['Content-Type'])->toBe('application/json')
            ->and(json_decode($response->body(), true))->toBe(['message' => 'Forbidden']);
    });

    it('renders JSON when Content-Type is JSON and Accept is absent', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::badRequest(),
            new Request(server: ['CONTENT_TYPE' => 'application/json; charset=utf-8']),
        );

        expect($response->headers()['Content-Type'])->toBe('application/json');
    });

    it('renders JSON for a JSON body with Accept */*', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::notFound(),
            new Request(server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => '*/*']),
        );

        expect($response->headers()['Content-Type'])->toBe('application/json');
    });

    it('renders HTML when Accept prefers HTML over JSON', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::notFound(),
            exceptionRendererJsonRequest('text/html, application/json;q=0.5'),
        );

        expect($response->headers()['Content-Type'])->toBe('text/html; charset=utf-8');
    });

    it('renders a minimal escaped HTML page otherwise', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::notFound('<script>alert(1)</script>'),
            new Request(server: ['HTTP_ACCEPT' => 'text/html', 'CONTENT_TYPE' => 'application/json']),
        );

        expect($response->statusCode())->toBe(404)
            ->and($response->headers()['Content-Type'])->toBe('text/html; charset=utf-8')
            ->and($response->body())
            ->toContain('<title>404 Not Found</title>')
            ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->not->toContain('<script>');
    });

    it('applies the exception status and headers', function (): void {
        $response = (new ExceptionRenderer())->render(
            HttpException::methodNotAllowed(['GET', 'HEAD']),
            exceptionRendererJsonRequest(),
        );

        expect($response->statusCode())->toBe(405)
            ->and($response->headers())->toBe([
                'Content-Type' => 'application/json',
                'Allow' => 'GET, HEAD',
            ]);
    });

    it('falls back to the reason phrase when response data has no message', function (): void {
        $exception = new class ('secret internals') extends RuntimeException implements HttpExceptionInterface
        {
            public function getStatusCode(): int
            {
                return 410;
            }

            public function getHeaders(): array
            {
                return [];
            }

            public function getResponseData(): array
            {
                return ['code' => 'gone'];
            }
        };

        $response = (new ExceptionRenderer())->render($exception, exceptionRendererJsonRequest());

        expect(json_decode($response->body(), true))->toBe(['message' => 'Gone', 'code' => 'gone']);
    });

    it('answers with the status, headers and message when the response data cannot be encoded', function (): void {
        $exception = new HttpException(
            statusCode: 429,
            message: 'Slow down',
            headers: ['Retry-After' => '30'],
            data: ['link' => fn (): int => 1],
        );

        $response = exceptionRendererErrorLog(
            fn (): Response => (new ExceptionRenderer())->render($exception, exceptionRendererJsonRequest()),
        )['result'];

        expect($response->statusCode())->toBe(429)
            ->and($response->headers())->toBe([
                'Content-Type' => 'application/json',
                'Retry-After' => '30',
            ])
            ->and(json_decode($response->body(), true))->toBe(['message' => 'Slow down']);
    });

    it('keeps the status of an http exception whose data has a misplaced hidden attribute', function (): void {
        $exception = new HttpException(
            statusCode: 404,
            message: 'Post not found',
            data: ['author' => new ExceptionRendererMisplacedHidden()],
        );

        $result = exceptionRendererErrorLog(
            fn (): Response => (new ExceptionRenderer())->render($exception, exceptionRendererJsonRequest()),
        );

        expect($result['result']->statusCode())->toBe(404)
            ->and(json_decode($result['result']->body(), true))->toBe(['message' => 'Post not found'])
            ->and($result['log'])->toContain(ExceptionRendererMisplacedHidden::class)
            ->toContain('Context: ')
            ->toContain('Suggestion: ');
    });

    it('uses the reason phrase when the message itself cannot be encoded', function (mixed $message): void {
        $exception = new class ($message) extends RuntimeException implements HttpExceptionInterface
        {
            public function __construct(
                private readonly mixed $responseMessage,
            ) {
                parent::__construct('secret internals');
            }

            public function getStatusCode(): int
            {
                return 422;
            }

            public function getHeaders(): array
            {
                return [];
            }

            public function getResponseData(): array
            {
                return ['message' => $this->responseMessage];
            }
        };

        $response = exceptionRendererErrorLog(
            fn (): Response => (new ExceptionRenderer())->render($exception, exceptionRendererJsonRequest()),
        )['result'];

        expect($response->statusCode())->toBe(422)
            ->and(json_decode($response->body(), true))->toBe(['message' => 'Unprocessable Content']);
    })->with([
        'a closure' => [fn (): Closure => fn (): int => 1],
        'invalid UTF-8' => ["bad \xB1\x31"],
    ]);

    it('writes why the response data could not be encoded to the error log once', function (): void {
        $exception = new HttpException(statusCode: 422, message: 'Invalid', data: ['link' => fn (): int => 1]);

        $log = exceptionRendererErrorLog(
            fn (): Response => (new ExceptionRenderer())->render($exception, exceptionRendererJsonRequest()),
        )['log'];

        expect(substr_count($log, "\n"))->toBe(1)
            ->and($log)
            ->toContain('could not be written as JSON')
            ->toContain(HttpException::class)
            ->toContain('Closure cannot be written as JSON')
            ->toContain('Context: ')
            ->toContain('Suggestion: ');
    });

    it('never reads the exception message directly', function (): void {
        $exception = new class ('secret internals') extends RuntimeException implements HttpExceptionInterface
        {
            public function getStatusCode(): int
            {
                return 400;
            }

            public function getHeaders(): array
            {
                return [];
            }

            public function getResponseData(): array
            {
                return [];
            }
        };

        $renderer = new ExceptionRenderer();

        expect($renderer->render($exception, exceptionRendererJsonRequest())->body())->not->toContain('secret')
            ->and($renderer->render($exception, new Request())->body())->not->toContain('secret');
    });
});
