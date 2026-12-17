<?php

declare(strict_types=1);

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\RequestBody;

function countingBody(
    string $contents,
    int &$reads,
): RequestBody {
    return new RequestBody(function () use ($contents, &$reads): string {
        $reads++;

        return $contents;
    });
}

function oversizedMultipartRequest(
    string $method = 'POST',
    array $query = [],
): Request {
    return new Request(
        query: $query,
        server: ['REQUEST_METHOD' => $method, 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'],
        body: RequestBody::fromStream('/never', declaredLength: 2048, maxLength: 1024),
    );
}

describe('RequestBody', function (): void {
    it('does not read the body until its contents are accessed', function (): void {
        $reads = 0;
        $body = countingBody('payload', $reads);

        expect($reads)->toBe(0)
            ->and($body->contents())->toBe('payload')
            ->and($reads)->toBe(1);
    });

    it('reads the body only once across repeated access', function (): void {
        $reads = 0;
        $body = countingBody('payload', $reads);

        $body->contents();
        $body->contents();

        expect($reads)->toBe(1);
    });

    it('wraps an already-known string', function (): void {
        expect(RequestBody::fromString('known')->contents())->toBe('known');
    });

    it('reads a stream lazily on first access', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'marko-body-');
        file_put_contents($path, 'before');

        $body = RequestBody::fromStream($path);
        file_put_contents($path, 'after');

        try {
            expect($body->contents())->toBe('after');
        } finally {
            unlink($path);
        }
    });

    it('throws a 413 instead of reading a body whose declared length exceeds the limit', function (): void {
        $body = RequestBody::fromStream('/path/that/must/never/be/opened', declaredLength: 2048, maxLength: 1024);

        expect(fn () => $body->contents())->toThrow(RequestBodyTooLargeException::class);

        try {
            $body->contents();
        } catch (RequestBodyTooLargeException $e) {
            expect($e)->toBeInstanceOf(HttpExceptionInterface::class)
                ->and($e->getStatusCode())->toBe(413)
                ->and($e->getContext())->toContain('2048')
                ->and($e->getContext())->toContain('1024');
        }
    });

    it('throws a 413 when a stream without a declared length grows past the limit', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'marko-body-');
        file_put_contents($path, '0123456789');

        try {
            $body = RequestBody::fromStream($path, declaredLength: 0, maxLength: 3);

            expect(fn () => $body->contents())->toThrow(RequestBodyTooLargeException::class);
        } finally {
            unlink($path);
        }
    });

    it('reads a body within the limit, and treats a limit of 0 as unlimited', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'marko-body-');
        file_put_contents($path, 'abc');

        try {
            expect(RequestBody::fromStream($path, declaredLength: 3, maxLength: 3)->contents())->toBe('abc')
                ->and(RequestBody::fromStream($path, declaredLength: 4096, maxLength: 0)->contents())->toBe('abc');
        } finally {
            unlink($path);
        }
    });

    it('derives the body limit from post_max_size and treats 0 as unlimited', function (): void {
        expect(RequestBody::maxLengthFrom('8M'))->toBe(8 * 1024 * 1024)
            ->and(RequestBody::maxLengthFrom('0'))->toBe(0)
            ->and(RequestBody::maxLengthFrom(''))->toBe(0)
            ->and(RequestBody::maxLengthFrom('-1'))->toBe(0);
    });

    it('reports whether the declared length exceeds the limit without reading', function (): void {
        expect(RequestBody::fromStream('/never', declaredLength: 10, maxLength: 5)->exceedsLimit())->toBeTrue()
            ->and(RequestBody::fromStream('/never', declaredLength: 5, maxLength: 5)->exceedsLimit())->toBeFalse()
            ->and(RequestBody::fromStream('/never', declaredLength: 10, maxLength: 0)->exceedsLimit())->toBeFalse()
            ->and(RequestBody::fromString('x')->exceedsLimit())->toBeFalse();
    });
});

describe('Request with a lazy body', function (): void {
    it('does not read the body when a JSON request is built', function (): void {
        $reads = 0;

        new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'],
            body: countingBody('{"a":1}', $reads),
        );

        expect($reads)->toBe(0);
    });

    it('reads and decodes the body on first json() access, once', function (): void {
        $reads = 0;
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'],
            body: countingBody('{"user":{"email":"a@b.c"}}', $reads),
        );

        expect($request->json('user.email'))->toBe('a@b.c')
            ->and($request->input('user.email'))->toBe('a@b.c')
            ->and($request->body())->toBe('{"user":{"email":"a@b.c"}}')
            ->and($reads)->toBe(1);
    });

    it('never reads the body of a form or multipart request for post(), input() or files()', function (): void {
        $reads = 0;
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x'],
            post: ['name' => 'Ada'],
            body: countingBody('--x huge upload --x--', $reads),
        );

        expect($request->post('name'))->toBe('Ada')
            ->and($request->input('name'))->toBe('Ada')
            ->and($request->files())->toBeEmpty()
            ->and($request->json())->toBeEmpty()
            ->and($reads)->toBe(0);
    });

    it('shares the lazily read body with a request cloned by withRoute()', function (): void {
        $reads = 0;
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'],
            body: countingBody('{"a":1}', $reads),
        );

        $routed = $request->withRoute('Controller', 'action');

        expect($routed->json('a'))->toBe(1)
            ->and($request->json('a'))->toBe(1)
            ->and($reads)->toBe(1);
    });

    it('parses a urlencoded PUT body on first access to its fields', function (): void {
        $reads = 0;
        $request = new Request(
            server: ['REQUEST_METHOD' => 'PUT', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            body: countingBody('name=Ada&role=admin', $reads),
        );

        expect($reads)->toBe(0)
            ->and($request->post('name'))->toBe('Ada')
            ->and($request->input('role'))->toBe('admin')
            ->and($reads)->toBe(1);
    });

    it('parses a lazily read form body once across withRoute clones', function (): void {
        $reads = 0;
        $request = new Request(
            server: ['REQUEST_METHOD' => 'PATCH', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            body: countingBody('name=Ada', $reads),
        );

        $routed = $request->withRoute('Controller', 'action');

        expect($routed->post('name'))->toBe('Ada')
            ->and($request->post('name'))->toBe('Ada')
            ->and($request->input('name'))->toBe('Ada')
            ->and($reads)->toBe(1);
    });

    it('throws a 413 from json() for an oversized JSON body instead of exhausting memory', function (): void {
        $request = new Request(
            server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'],
            body: RequestBody::fromStream('/never', declaredLength: 2048, maxLength: 1024),
        );

        expect(fn () => $request->json())->toThrow(RequestBodyTooLargeException::class)
            ->and($request->isJson())->toBeTrue();
    });

    it('throws a 413 from files() for an oversized multipart request', function (): void {
        $request = oversizedMultipartRequest();

        expect(fn () => $request->files())->toThrow(RequestBodyTooLargeException::class)
            ->and(fn () => $request->files('upload'))->toThrow(RequestBodyTooLargeException::class);
    });

    it('throws a 413 from file() for an oversized multipart request', function (): void {
        $request = oversizedMultipartRequest();

        expect(fn () => $request->file('upload'))->toThrow(RequestBodyTooLargeException::class);
    });

    it('throws a 413 from hasFile() for an oversized multipart request', function (): void {
        $request = oversizedMultipartRequest();

        expect(fn () => $request->hasFile('upload'))->toThrow(RequestBodyTooLargeException::class);
    });

    it('throws a 413 from post() for an oversized multipart request', function (): void {
        $request = oversizedMultipartRequest();

        expect(fn () => $request->post())->toThrow(RequestBodyTooLargeException::class)
            ->and(fn () => $request->post('name'))->toThrow(RequestBodyTooLargeException::class);
    });

    it('throws a 413 from input() for an oversized multipart request', function (): void {
        $request = oversizedMultipartRequest(query: ['page' => '2']);

        expect(fn () => $request->input())->toThrow(RequestBodyTooLargeException::class)
            ->and(fn () => $request->input('page'))->toThrow(RequestBodyTooLargeException::class)
            ->and($request->query('page'))->toBe('2');
    });

    it('throws a 413 from post() and files() for an oversized request of any method', function (string $method): void {
        $request = oversizedMultipartRequest($method);

        expect(fn () => $request->post())->toThrow(RequestBodyTooLargeException::class)
            ->and(fn () => $request->files())->toThrow(RequestBodyTooLargeException::class);
    })->with(['GET', 'PUT', 'PATCH', 'DELETE']);

    it('answers query(), header() and json() for an oversized multipart request without throwing', function (): void {
        $request = new Request(
            query: ['page' => '2'],
            server: [
                'REQUEST_METHOD' => 'POST',
                'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
                'HTTP_X_TRACE' => 'abc',
            ],
            body: RequestBody::fromStream('/never', declaredLength: 2048, maxLength: 1024),
        );

        expect($request->query('page'))->toBe('2')
            ->and($request->header('X-Trace'))->toBe('abc')
            ->and($request->json())->toBeEmpty();
    });
});

describe('RequestBody::fromGlobals limit', function (): void {
    it('limits a PUT, PATCH or DELETE body to post_max_size', function (string $method): void {
        $body = RequestBody::fromGlobals([
            'REQUEST_METHOD' => $method,
            'CONTENT_LENGTH' => (string) PHP_INT_MAX,
        ]);

        expect($body->exceedsLimit())->toBeTrue();
    })->with(['PUT', 'PATCH', 'DELETE'])->skip(
        RequestBody::maxLengthFrom((string) ini_get('post_max_size')) === 0,
        'post_max_size is unlimited',
    );

    it('limits a GET body to post_max_size', function (): void {
        $body = RequestBody::fromGlobals([
            'REQUEST_METHOD' => 'GET',
            'CONTENT_LENGTH' => (string) PHP_INT_MAX,
        ]);

        expect($body->exceedsLimit())->toBeTrue();
    })->skip(
        RequestBody::maxLengthFrom((string) ini_get('post_max_size')) === 0,
        'post_max_size is unlimited',
    );
});

describe('Request::fromGlobals body', function (): void {
    it('throws a 413 from post() for a POST larger than post_max_size built from globals', function (): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'multipart/form-data; boundary=x';
        $_SERVER['CONTENT_LENGTH'] = (string) PHP_INT_MAX;
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        $_COOKIE = [];

        try {
            $request = Request::fromGlobals();

            expect(fn () => $request->post())->toThrow(RequestBodyTooLargeException::class)
                ->and(fn () => $request->body())->toThrow(RequestBodyTooLargeException::class);
        } finally {
            unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
        }
    })->skip(
        (int) ini_parse_quantity((string) ini_get('post_max_size')) <= 0,
        'post_max_size is unlimited',
    );

    it('does not read a urlencoded PUT body while building the request', function (): void {
        $_SERVER['REQUEST_METHOD'] = 'PUT';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_SERVER['CONTENT_LENGTH'] = (string) PHP_INT_MAX;
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        $_COOKIE = [];

        try {
            $request = Request::fromGlobals();

            expect(fn () => $request->post())->toThrow(RequestBodyTooLargeException::class);
        } finally {
            unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
            $_SERVER['REQUEST_METHOD'] = 'GET';
        }
    })->skip(
        RequestBody::maxLengthFrom((string) ini_get('post_max_size')) === 0,
        'post_max_size is unlimited',
    );
});

function bodyFile(
    string $contents,
): string {
    $path = tempnam(sys_get_temp_dir(), 'marko-body-');
    file_put_contents($path, $contents);

    return $path;
}

/**
 * @return resource
 */
function memoryTarget(): mixed
{
    return fopen('php://memory', 'w+b');
}

function targetContents(
    mixed $target,
): string {
    rewind($target);

    return (string) stream_get_contents($target);
}

/**
 * A write-only stream whose acceptance is scripted, to prove how the body copy handles a target that
 * takes fewer bytes than it is given.
 *
 * @noinspection PhpUnused - Invoked by PHP as a stream wrapper
 */
class ScriptedTargetStream
{
    /** @var resource|null */
    public $context;

    /** @var array<int, int> bytes accepted by each write, in order; an exhausted script accepts nothing */
    public static array $script = [];

    public static string $received = '';

    public static function register(
        array $script,
    ): string {
        if (!in_array('marko-scripted', stream_get_wrappers(), true)) {
            stream_wrapper_register('marko-scripted', self::class);
        }

        self::$script = $script;
        self::$received = '';

        return 'marko-scripted://target';
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        return true;
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_write(
        string $data,
    ): int {
        $accepted = min(strlen($data), (int) array_shift(self::$script));
        self::$received .= substr($data, 0, $accepted);

        return $accepted;
    }
}

/**
 * A readable stream that reports itself seekable but refuses every seek.
 *
 * @noinspection PhpUnused - Invoked by PHP as a stream wrapper
 */
class RefusingSeekStream
{
    /** @var resource|null */
    public $context;

    private int $position = 0;

    public static function open(): mixed
    {
        if (!in_array('marko-refusing-seek', stream_get_wrappers(), true)) {
            stream_wrapper_register('marko-refusing-seek', self::class);
        }

        return fopen('marko-refusing-seek://source', 'rb');
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        return true;
    }

    public function stream_read(
        int $count,
    ): string {
        $chunk = substr('payload', $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= 7;
    }

    public function stream_seek(
        int $offset,
        int $whence,
    ): bool {
        return false;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}

/**
 * @return array{0: resource, 1: resource} the read end, with the data written and the other end closed
 */
function filledSocket(
    string $data,
): array {
    [$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($write, $data);
    fclose($write);

    return [$read, $write];
}

describe('RequestBody copying', function (): void {
    it('copies a stream-backed body into a writable stream and returns the byte count', function (
        int $length,
    ): void {
        $contents = $length > 0 ? random_bytes($length) : '';
        $path = bodyFile($contents);
        $target = memoryTarget();

        try {
            $copied = RequestBody::fromStream($path)->copyTo($target);

            expect($copied)->toBe($length)
                ->and(targetContents($target))->toBe($contents);
        } finally {
            unlink($path);
        }
    })->with([
        'several chunks' => 200000,
        'an exact multiple of the chunk size' => 131072,
        'an empty body' => 0,
    ]);

    it('copies a stream-backed body without reading it as a string', function (): void {
        $path = bodyFile('payload');
        $reads = 0;
        $body = new RequestBody(
            function () use (&$reads): string {
                $reads++;

                return 'unused';
            },
            opener: fn (): mixed => fopen($path, 'rb'),
        );
        $target = memoryTarget();

        try {
            $body->copyTo($target);

            expect($reads)->toBe(0)
                ->and(targetContents($target))->toBe('payload');
        } finally {
            unlink($path);
        }
    });

    it('refuses to copy a body whose declared length exceeds the limit without opening it', function (): void {
        $opened = 0;
        $body = new RequestBody(
            static fn (): string => 'unused',
            declaredLength: 2048,
            maxLength: 1024,
            opener: function () use (&$opened): mixed {
                $opened++;

                return fopen('php://memory', 'rb');
            },
        );

        expect(fn () => $body->copyTo(memoryTarget()))->toThrow(RequestBodyTooLargeException::class)
            ->and($opened)->toBe(0);
    });

    it('stops copying when a body without a declared length passes the limit', function (): void {
        $path = bodyFile(random_bytes(300000));
        $target = memoryTarget();

        try {
            RequestBody::fromStream($path, maxLength: 100000)->copyTo($target);
            $exception = null;
        } catch (RequestBodyTooLargeException $exception) {
        } finally {
            unlink($path);
        }

        $written = strlen(targetContents($target));

        expect($exception)->toBeInstanceOf(RequestBodyTooLargeException::class)
            ->and($written)->toBeGreaterThan(0)
            ->toBeLessThanOrEqual(100000)
            ->and($exception->getContext())->toContain("$written bytes")
            ->toContain('incomplete')
            ->and($exception->getStatusCode())->toBe(413);
    });

    it('copies a body exactly as long as the limit', function (): void {
        $path = bodyFile(str_repeat('a', 131072));
        $oneOver = bodyFile(str_repeat('a', 131073));

        try {
            $copied = RequestBody::fromStream($path, maxLength: 131072)->copyTo(memoryTarget());

            expect($copied)->toBe(131072)
                ->and(fn () => RequestBody::fromStream($oneOver, maxLength: 131072)->copyTo(memoryTarget()))
                ->toThrow(RequestBodyTooLargeException::class);
        } finally {
            unlink($path);
            unlink($oneOver);
        }
    });

    it('copies and streams a body built from a string', function (): void {
        $target = memoryTarget();
        $copied = RequestBody::fromString('payload')->copyTo($target);
        $stream = RequestBody::fromString('payload')->stream();

        expect($copied)->toBe(7)
            ->and(targetContents($target))->toBe('payload')
            ->and(stream_get_contents($stream))->toBe('payload');
    });

    it('copies and streams a body after it was read as a string', function (): void {
        $path = bodyFile('payload');
        $body = RequestBody::fromStream($path);
        $body->contents();
        unlink($path);
        $target = memoryTarget();

        $copied = $body->copyTo($target);

        expect($copied)->toBe(7)
            ->and(targetContents($target))->toBe('payload')
            ->and(stream_get_contents($body->stream()))->toBe('payload');
    });

    it('returns a readable stream of the body', function (): void {
        $path = bodyFile('payload');

        try {
            $stream = RequestBody::fromStream($path)->stream();

            expect(stream_get_contents($stream))->toBe('payload')
                ->and(fn () => RequestBody::fromStream('/never', declaredLength: 2048, maxLength: 1024)->stream())
                ->toThrow(RequestBodyTooLargeException::class);
        } finally {
            unlink($path);
        }
    });

    it('throws when the copy target is not a writable stream', function (): void {
        $path = bodyFile('payload');
        $opened = 0;
        $body = new RequestBody(
            static fn (): string => 'payload',
            opener: function () use (&$opened, $path): mixed {
                $opened++;

                return fopen($path, 'rb');
            },
        );
        $readOnly = fopen($path, 'rb');
        $closed = memoryTarget();
        fclose($closed);

        try {
            foreach ([$readOnly, $closed, 'not a stream'] as $target) {
                expect(fn () => $body->copyTo($target))->toThrow(RequestBodyStreamException::class);
            }

            expect($opened)->toBe(0);
        } finally {
            fclose($readOnly);
            unlink($path);
        }
    });

    it('throws when the target accepts fewer bytes than it is given', function (): void {
        $path = bodyFile(str_repeat('a', 200000));
        $bodies = [
            'stream-backed' => RequestBody::fromStream($path),
            'string' => RequestBody::fromString(str_repeat('a', 200000)),
        ];

        try {
            foreach ($bodies as $body) {
                $target = fopen(ScriptedTargetStream::register([100]), 'wb');

                expect(fn () => $body->copyTo($target))->toThrow(RequestBodyStreamException::class);
            }
        } finally {
            unlink($path);
        }
    });

    it('copies the whole body when a write is short', function (): void {
        $contents = random_bytes(200000);
        $path = bodyFile($contents);
        $bodies = [
            'stream-backed' => RequestBody::fromStream($path),
            'string' => RequestBody::fromString($contents),
        ];

        try {
            foreach ($bodies as $body) {
                $target = fopen(ScriptedTargetStream::register([100, 0, ...array_fill(0, 50, 1 << 20)]), 'wb');

                expect($body->copyTo($target))->toBe(200000)
                    ->and(ScriptedTargetStream::$received)->toBe($contents);
            }
        } finally {
            unlink($path);
        }
    });

    it('reads a resource-backed body more than once when the resource is seekable', function (): void {
        $resource = fopen('php://temp', 'w+b');
        fwrite($resource, 'payload');
        fseek($resource, 3);
        $body = RequestBody::fromResource($resource, declaredLength: 7);
        $first = memoryTarget();
        $second = memoryTarget();

        $body->copyTo($first);
        $body->copyTo($second);

        expect(targetContents($first))->toBe('payload')
            ->and(targetContents($second))->toBe('payload')
            ->and($body->contents())->toBe('payload')
            ->and(stream_get_contents($body->stream()))->toBe('payload');
    });

    it('throws instead of returning an empty body when a resource was closed or cannot be rewound', function (): void {
        $closed = fopen('php://temp', 'w+b');
        fwrite($closed, 'payload');
        $closedBody = RequestBody::fromResource($closed);
        $closedBody->stream();
        fclose($closed);

        [$twice] = filledSocket('payload');
        $twiceBody = RequestBody::fromResource($twice);
        $twiceBody->copyTo(memoryTarget());

        [$partlyRead] = filledSocket('payload');
        fread($partlyRead, 3);

        expect(fn () => $closedBody->copyTo(memoryTarget()))->toThrow(RequestBodyStreamException::class)
            ->and(fn () => RequestBody::fromResource(RefusingSeekStream::open())->copyTo(memoryTarget()))
            ->toThrow(RequestBodyStreamException::class)
            ->and(fn () => $twiceBody->copyTo(memoryTarget()))->toThrow(RequestBodyStreamException::class)
            ->and(fn () => RequestBody::fromResource($partlyRead)->copyTo(memoryTarget()))
            ->toThrow(RequestBodyStreamException::class);
    });

    it('throws when a source stops before its end', function (): void {
        $readers = [
            'copyTo' => fn (RequestBody $body): mixed => $body->copyTo(memoryTarget()),
            'contents' => fn (RequestBody $body): mixed => $body->contents(),
        ];

        foreach ($readers as $read) {
            [$source, $otherEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            fwrite($otherEnd, 'partial');
            stream_set_blocking($source, false);
            $body = RequestBody::fromResource($source);

            try {
                expect(fn () => $read($body))->toThrow(RequestBodyStreamException::class);
            } finally {
                fclose($source);
                fclose($otherEnd);
            }
        }
    });

    it('rejects a value that is not a readable stream resource in fromResource', function (): void {
        $closed = fopen('php://memory', 'r+b');
        fclose($closed);
        $path = bodyFile('');
        $writeOnly = fopen($path, 'wb');
        $values = [
            'a string' => 'php://memory',
            'a closed handle' => $closed,
            'a stream context' => stream_context_create(),
            'a write-only handle' => $writeOnly,
        ];

        try {
            foreach ($values as $value) {
                expect(fn () => RequestBody::fromResource($value))->toThrow(RequestBodyStreamException::class);
            }
        } finally {
            fclose($writeOnly);
            unlink($path);
        }
    });

    it('throws a body stream exception when the body source cannot be opened', function (): void {
        $missing = sys_get_temp_dir() . '/marko-missing-' . bin2hex(random_bytes(8));
        $attempts = [
            'copyTo' => fn (): mixed => RequestBody::fromStream($missing)->copyTo(memoryTarget()),
            'stream' => fn (): mixed => RequestBody::fromStream($missing)->stream(),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $exception = null;
            } catch (Throwable $exception) {
            }

            expect($exception)->toBeInstanceOf(RequestBodyStreamException::class)
                ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
                ->and($exception->getContext())->toContain($missing);
        }
    });

    it('converts a stream exception from the copy target', function (): void {
        [$target, $otherEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fclose($otherEnd);
        stream_context_set_option($target, 'stream', 'error_mode', StreamErrorMode::Exception);

        try {
            RequestBody::fromString(str_repeat('a', 100000))->copyTo($target);
            $exception = null;
        } catch (Throwable $exception) {
        }

        expect($exception)->toBeInstanceOf(RequestBodyStreamException::class)
            ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class);
    });
});
