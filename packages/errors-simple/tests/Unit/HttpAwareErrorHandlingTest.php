<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple\Tests\Unit\HttpAware;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Exceptions\UnencodableValueException;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsSimple\Environment;
use Marko\ErrorsSimple\Formatters\JsonFormatter;
use Marko\ErrorsSimple\HttpErrorStatus;
use Marko\ErrorsSimple\SimpleErrorHandler;
use Marko\Testing\Fake\FakeClock;
use RuntimeException;
use Throwable;

class CapturingErrorHandler extends SimpleErrorHandler
{
    public ?int $statusCodeSet = null;

    /** @var array<string, string> */
    public array $headersSent = [];

    protected function clearOutputBuffers(): void {}

    protected function setHttpStatusCode(
        int $code,
    ): void {
        $this->statusCodeSet = $code;
    }

    protected function sendHeader(
        string $name,
        string $value,
    ): void {
        $this->headersSent[$name] = $value;
    }
}

class TeapotException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 429;
    }

    public function getHeaders(): array
    {
        return ['Retry-After' => '30'];
    }

    public function getResponseData(): array
    {
        return ['message' => 'Slow down.'];
    }
}

class LockedUntilException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 423;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function getResponseData(): array
    {
        return [
            'message' => 'Locked.',
            'lockedUntil' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York')),
        ];
    }
}

class MisplacedHiddenData
{
    public string $name = 'Ada';

    /** @noinspection PhpUnused - Misplaced on purpose: JSON never contains a private property */
    #[Hidden]
    private string $secret = 'x';
}

class MisplacedHiddenDataException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 404;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function getResponseData(): array
    {
        return ['message' => 'Post not found.', 'author' => new MisplacedHiddenData()];
    }
}

class UnencodableDataException extends RuntimeException implements HttpExceptionInterface
{
    public function __construct(
        private readonly mixed $responseMessage,
    ) {
        parent::__construct('internal detail');
    }

    public function getStatusCode(): int
    {
        return 422;
    }

    public function getHeaders(): array
    {
        return ['X-Reason' => 'bad'];
    }

    public function getResponseData(): array
    {
        return ['message' => $this->responseMessage, 'link' => static fn (): int => 1];
    }
}

/**
 * @param array<string, string> $server
 */
function webEnvironment(
    bool $production,
    array $server = ['HTTP_ACCEPT' => 'application/json'],
): Environment {
    return new Environment(
        sapi: 'fpm-fcgi',
        envVars: ['MARKO_ENV' => $production ? 'production' : 'development'],
        server: $server,
    );
}

/**
 * @return array{0: CapturingErrorHandler, 1: string}
 */
function handleWith(
    Environment $environment,
    Throwable $throwable,
): array {
    $handler = new CapturingErrorHandler($environment, new FakeClock());

    ob_start();
    $handler->handleException($throwable);
    $output = (string) ob_get_clean();

    return [$handler, $output];
}

/**
 * Like handleWith(), but captures what error_log() writes as a third element.
 *
 * @return array{0: CapturingErrorHandler, 1: string, 2: list<string>}
 */
function handleWithErrorLog(
    Environment $environment,
    Throwable $throwable,
): array {
    $logFile = sys_get_temp_dir() . '/marko-json-formatter-' . bin2hex(random_bytes(8)) . '.log';
    $previous = ini_set('error_log', $logFile);

    try {
        [$handler, $output] = handleWith($environment, $throwable);
    } finally {
        ini_set('error_log', (string) $previous);
    }

    $lines = [];

    if (is_file($logFile)) {
        $lines = file($logFile, FILE_IGNORE_NEW_LINES);
        unlink($logFile);
    }

    return [$handler, $output, $lines];
}

describe('Environment::acceptsJson()', function (): void {
    it('detects a JSON-accepting request from the server Accept header', function (): void {
        expect((new Environment(server: ['HTTP_ACCEPT' => 'application/json']))->acceptsJson())->toBeTrue()
            ->and((new Environment(server: ['HTTP_ACCEPT' => 'application/vnd.api+json']))->acceptsJson())->toBeTrue()
            ->and((new Environment(server: ['CONTENT_TYPE' => 'application/json']))->acceptsJson())->toBeTrue()
            ->and(
                (new Environment(
                    server: ['HTTP_ACCEPT' => 'text/html', 'CONTENT_TYPE' => 'application/json'],
                ))->acceptsJson(),
            )->toBeFalse()
            ->and((new Environment(server: []))->acceptsJson())->toBeFalse();
    });

    it('accepts JSON for a JSON body with Accept */*', function (): void {
        $environment = new Environment(server: ['HTTP_ACCEPT' => '*/*', 'CONTENT_TYPE' => 'application/json']);

        expect($environment->acceptsJson())->toBeTrue();
    });

    it('does not accept JSON when Accept refuses it with q=0', function (): void {
        $environment = new Environment(server: ['HTTP_ACCEPT' => 'application/json;q=0']);

        expect($environment->acceptsJson())->toBeFalse();
    });

    it('accepts the format with the highest q value when Accept names HTML and JSON', function (): void {
        expect((new Environment(server: ['HTTP_ACCEPT' => 'text/html, application/json;q=0.5']))->acceptsJson())
            ->toBeFalse()
            ->and((new Environment(server: ['HTTP_ACCEPT' => 'text/html;q=0.5, application/json']))->acceptsJson())
            ->toBeTrue();
    });

    it('reads HTTP_CONTENT_TYPE before CONTENT_TYPE', function (): void {
        $textFirst = new Environment(
            server: ['HTTP_CONTENT_TYPE' => 'text/plain', 'CONTENT_TYPE' => 'application/json'],
        );
        $jsonFirst = new Environment(
            server: ['HTTP_CONTENT_TYPE' => 'application/json', 'CONTENT_TYPE' => 'text/plain'],
        );

        expect($textFirst->acceptsJson())->toBeFalse()
            ->and($jsonFirst->acceptsJson())->toBeTrue();
    });
});

describe('JsonFormatter', function (): void {
    it('renders a generic JSON body in production', function (): void {
        $report = ErrorReport::fromThrowable(
            new RuntimeException('SQLSTATE secret at /var/www'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        $json = (new JsonFormatter(webEnvironment(production: true)))->format($report);

        expect(json_decode($json, true))->toBe(['message' => 'Server Error'])
            ->and($json)->not->toContain('SQLSTATE')->not->toContain('/var/www');
    });

    it('renders message, class and trimmed trace as JSON in development', function (): void {
        $report = ErrorReport::fromThrowable(new RuntimeException('Boom'), Severity::Error, new DateTimeImmutable());

        $data = json_decode((new JsonFormatter(webEnvironment(production: false)))->format($report), true);

        expect($data['message'])->toBe('Boom')
            ->and($data['exception'])->toBe(RuntimeException::class)
            ->and($data['file'])->toBe(__FILE__)
            ->and($data['line'])->toBeInt()
            ->and($data['trace'])->toBeArray()
            ->and(count($data['trace']))->toBeLessThanOrEqual(JsonFormatter::MAX_TRACE_FRAMES)
            ->and($data['trace'][0])->toBeString();
    });

    it('renders an HTTP exception response data even in production', function (): void {
        $report = ErrorReport::fromThrowable(
            new TeapotException('internal detail'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        $json = (new JsonFormatter(webEnvironment(production: true)))->format($report);

        expect(json_decode($json, true))->toBe(['message' => 'Slow down.']);
    });

    it('writes dates in the response data of an HTTP exception as RFC 3339 strings', function (): void {
        $report = ErrorReport::fromThrowable(
            new LockedUntilException('internal detail'),
            Severity::Error,
            new DateTimeImmutable(),
        );

        $json = (new JsonFormatter(webEnvironment(production: true)))->format($report);

        expect(json_decode($json, true))->toBe([
            'message' => 'Locked.',
            'lockedUntil' => '2026-12-18T09:30:00-05:00',
        ]);
    });
});

describe('JsonFormatter with unencodable data', function (): void {
    it('writes only the message when the response data of an HTTP exception cannot be encoded', function (): void {
        [$handler, $output] = handleWithErrorLog(
            webEnvironment(production: true),
            new UnencodableDataException('Please fix the form.'),
        );

        expect($handler->statusCodeSet)->toBe(422)
            ->and($handler->headersSent['X-Reason'])->toBe('bad')
            ->and($handler->headersSent['Content-Type'])->toBe('application/json')
            ->and(json_decode($output, true))->toBe(['message' => 'Please fix the form.']);
    });

    it('writes a generic message when the message itself cannot be encoded', function (): void {
        [$handler, $output] = handleWithErrorLog(
            webEnvironment(production: true),
            new UnencodableDataException(static fn (): int => 2),
        );

        expect($handler->statusCodeSet)->toBe(422)
            ->and(json_decode($output, true))->toBe(['message' => 'Error']);
    });

    it('writes why the response data could not be encoded to the error log once', function (): void {
        [, , $lines] = handleWithErrorLog(
            webEnvironment(production: true),
            new UnencodableDataException('Please fix the form.'),
        );

        expect($lines)->toHaveCount(1)
            ->and($lines[0] ?? '')->toContain(
                'The response data of ' . UnencodableDataException::class . ' could not be written as JSON: Closure cannot be written as JSON',
            )
            ->toContain('. Context: ')
            ->toContain('. Suggestion: ');
    });

    it('still answers when the error data has a misplaced hidden attribute', function (): void {
        [$handler, $output, $lines] = handleWithErrorLog(
            webEnvironment(production: true),
            new MisplacedHiddenDataException(),
        );

        expect($handler->statusCodeSet)->toBe(404)
            ->and(json_decode($output, true))->toBe(['message' => 'Post not found.'])
            ->and($lines)->toHaveCount(1)
            ->and($lines[0] ?? '')->toContain(MisplacedHiddenData::class)
            ->toContain('. Context: ')
            ->toContain('. Suggestion: ');
    });

    it('renders an UnencodableValueException as JSON in production and development', function (): void {
        $exception = UnencodableValueException::forObject(
            class: Closure::class,
            path: 'link',
            context: 'While writing JSON',
            suggestion: 'Write a string instead',
        );

        [, $production] = handleWith(webEnvironment(production: true), $exception);
        [, $development] = handleWith(webEnvironment(production: false), $exception);

        expect(json_decode($production, true))->toBe(['message' => 'Server Error'])
            ->and(json_decode($development, true)['message'])->toContain('Closure cannot be written as JSON')
            ->and(json_decode($development, true)['exception'])->toBe(UnencodableValueException::class);
    });
});

describe('HttpErrorStatus', function (): void {
    it('uses the status and headers of an HttpExceptionInterface and 500 otherwise', function (): void {
        expect(HttpErrorStatus::statusCode(new TeapotException()))->toBe(429)
            ->and(HttpErrorStatus::headers(new TeapotException()))->toBe(['Retry-After' => '30'])
            ->and(HttpErrorStatus::statusCode(new RuntimeException()))->toBe(500)
            ->and(HttpErrorStatus::headers(new RuntimeException()))->toBeEmpty();
    });
});

describe('SimpleErrorHandler HTTP awareness', function (): void {
    it('uses the status of an HttpExceptionInterface that reaches the handler', function (): void {
        [$handler] = handleWith(webEnvironment(production: true, server: []), new TeapotException());

        expect($handler->statusCodeSet)->toBe(429)
            ->and($handler->headersSent['Retry-After'])->toBe('30');
    });

    it('sends the JSON content type header', function (): void {
        [$handler, $output] = handleWith(webEnvironment(production: true), new RuntimeException('secret'));

        expect($handler->statusCodeSet)->toBe(500)
            ->and($handler->headersSent['Content-Type'])->toBe('application/json')
            ->and(json_decode($output, true))->toBe(['message' => 'Server Error']);
    });

    it('keeps rendering HTML when the client does not accept JSON', function (): void {
        [$handler, $output] = handleWith(
            webEnvironment(production: true, server: ['HTTP_ACCEPT' => 'text/html']),
            new RuntimeException('secret'),
        );

        expect($handler->headersSent['Content-Type'])->toBe('text/html; charset=UTF-8')
            ->and($output)->toContain('<html>')->not->toContain('secret');
    });
});
