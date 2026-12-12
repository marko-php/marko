<?php

declare(strict_types=1);

use Marko\Core\Exceptions\HttpExceptionInterface;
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
