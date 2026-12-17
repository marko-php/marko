<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Http;

use Marko\Core\Upload\UploadedPathRegistry;
use Marko\Roadrunner\Http\Psr7RequestBridge;
use Marko\Routing\Http\UploadedFile;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile as Psr7UploadedFile;
use Psr\Http\Message\StreamInterface;

describe('Psr7RequestBridge', function (): void {
    it('maps the request method from the psr7 request', function (): void {
        $psr7Request = new ServerRequest('POST', 'https://example.test/users');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->method())->toBe('POST');
    });

    it('maps the request path from the psr7 uri', function (): void {
        $psr7Request = new ServerRequest('GET', 'https://example.test/users/42');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->path())->toBe('/users/42');
    });

    it('maps query parameters from the psr7 request', function (): void {
        $psr7Request = new ServerRequest('GET', 'https://example.test/users?page=2&sort=name');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->query('page'))->toBe('2')
            ->and($request->query('sort'))->toBe('name');
    });

    it('maps parsed body parameters to the post array', function (): void {
        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withParsedBody(['name' => 'Ada']);

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->post('name'))->toBe('Ada');
    });

    it('maps psr7 headers so that header lookup works', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            ['X-Custom-Header' => 'custom-value'],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('X-Custom-Header'))->toBe('custom-value');
    });

    it('joins multi value psr7 headers into a single server entry', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            ['Accept' => ['text/html', 'application/json']],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('Accept'))->toBe('text/html, application/json');
    });

    it('drops an underscore header so it cannot override the dash form it would collide with', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            [
                'X-Forwarded-For' => '10.0.0.1',
                'X_Forwarded_For' => '6.6.6.6',
            ],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('X-Forwarded-For'))->toBe('10.0.0.1')
            ->and($request->server('HTTP_X_FORWARDED_FOR'))->toBe('10.0.0.1');
    });

    it('drops an underscore header even when it is iterated before the dash form', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            [
                'X_Forwarded_Proto' => 'http',
                'X-Forwarded-Proto' => 'https',
            ],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('X-Forwarded-Proto'))->toBe('https');
    });

    it('ignores an underscore header when no dash form is present', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            ['X_Forwarded_For' => '6.6.6.6'],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('X-Forwarded-For'))->toBeNull()
            ->and($request->server('HTTP_X_FORWARDED_FOR'))->toBeNull();
    });

    it('still maps legitimate dash headers alongside a dropped underscore header', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            [
                'X_Request_Id' => 'spoofed',
                'X-Request-Id' => 'abc-123',
                'Content-Type' => 'application/json',
            ],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->header('X-Request-Id'))->toBe('abc-123')
            ->and($request->server('CONTENT_TYPE'))->toBe('application/json');
    });

    it('includes the query string in the request uri server key', function (): void {
        $psr7Request = new ServerRequest('GET', 'https://example.test/users?page=2&sort=name');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->server('REQUEST_URI'))->toBe('/users?page=2&sort=name');
    });

    it('maps the remote address so that ip lookup works', function (): void {
        $psr7Request = new ServerRequest(
            'GET',
            'https://example.test/users',
            [],
            null,
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.7'],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->ip())->toBe('203.0.113.7');
    });

    it('maps content type and content length as bare server keys', function (): void {
        $psr7Request = new ServerRequest(
            'POST',
            'https://example.test/users',
            [
                'Content-Type' => 'application/json',
                'Content-Length' => '42',
            ],
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->server('CONTENT_TYPE'))->toBe('application/json')
            ->and($request->server('CONTENT_LENGTH'))->toBe('42');
    });

    it('sets the https server key only for https requests', function (): void {
        $httpsRequest = new ServerRequest('GET', 'https://example.test/users');
        $httpRequest = new ServerRequest('GET', 'http://example.test/users');

        $bridge = new Psr7RequestBridge();

        expect($bridge->bridge($httpsRequest)->server('HTTPS'))->toBe('on')
            ->and($bridge->bridge($httpRequest)->server('HTTPS'))->toBeNull();
    });

    it('maps cookies from the psr7 request', function (): void {
        $psr7Request = (new ServerRequest('GET', 'https://example.test/users'))
            ->withCookieParams(['session' => 'abc123']);

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->cookie('session'))->toBe('abc123');
    });

    it('parses a form encoded body for put patch and delete requests', function (): void {
        $psr7Request = new ServerRequest(
            'PUT',
            'https://example.test/users/1',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'name=Ada&role=admin',
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->post('name'))->toBe('Ada')
            ->and($request->post('role'))->toBe('admin');
    });

    it('passes the psr7 body through as a stream', function (): void {
        $resource = fopen('php://temp', 'w+b');
        fwrite($resource, 'streamed body');
        $psr7Request = new ServerRequest('POST', 'https://example.test/upload', [], $resource);

        $request = (new Psr7RequestBridge())->bridge($psr7Request);
        unset($psr7Request);

        $stream = $request->bodyStream();

        expect($stream)->toBe($resource)
            ->and(stream_get_contents($stream))->toBe('streamed body');
    });

    it('copies a large psr7 body into a file', function (): void {
        $contents = str_repeat('0123456789abcdef', 20000);
        $psr7Request = new ServerRequest('POST', 'https://example.test/upload', [], Stream::create($contents));
        $path = tempnam(sys_get_temp_dir(), 'rr-body-');
        $target = fopen($path, 'wb');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);
        $copied = $request->copyBodyTo($target);
        fclose($target);

        expect($copied)->toBe(strlen($contents))
            ->and(file_get_contents($path))->toBe($contents);

        unlink($path);
    });

    it('still reads the body as a string and as json', function (): void {
        $psr7Request = new ServerRequest(
            'POST',
            'https://example.test/users',
            ['Content-Type' => 'application/json'],
            '{"name":"Ada"}',
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->body())->toBe('{"name":"Ada"}')
            ->and($request->json('name'))->toBe('Ada');
    });

    it('reads the body from the start when the psr7 stream was already read', function (): void {
        $psr7Body = Stream::create('already read');
        $psr7Body->getContents();
        $psr7Request = new ServerRequest('POST', 'https://example.test/upload', [], $psr7Body);

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->body())->toBe('already read');
    });

    it('falls back to a string for a psr7 stream of another implementation', function (): void {
        $other = new class () implements StreamInterface
        {
            public bool $detached = false;

            public function __toString(): string
            {
                return 'own string';
            }

            public function close(): void {}

            public function detach(): mixed
            {
                $this->detached = true;
                $resource = fopen('php://memory', 'r+b');
                fwrite($resource, 'detached content');

                return $resource;
            }

            public function getSize(): ?int
            {
                return 10;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(
                int $offset,
                int $whence = SEEK_SET,
            ): void {}

            public function rewind(): void {}

            public function isWritable(): bool
            {
                return false;
            }

            public function write(
                string $string,
            ): int {
                return 0;
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(
                int $length,
            ): string {
                return '';
            }

            public function getContents(): string
            {
                return 'own string';
            }

            public function getMetadata(
                ?string $key = null,
            ): null {
                return null;
            }
        };
        $psr7Request = new ServerRequest('POST', 'https://example.test/upload', [], $other);
        $target = fopen('php://memory', 'r+b');

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->body())->toBe('own string')
            ->and($other->detached)->toBeFalse()
            ->and(stream_get_contents($request->bodyStream()))->toBe('own string')
            ->and($request->copyBodyTo($target))->toBe(10);

        rewind($target);

        expect(stream_get_contents($target))->toBe('own string');
    });

    it('does not apply post_max_size to the body', function (): void {
        $psr7Request = new ServerRequest(
            'POST',
            'https://example.test/upload',
            ['Content-Length' => '999999999999'],
            'small body',
        );

        $request = (new Psr7RequestBridge())->bridge($psr7Request);

        expect($request->body())->toBe('small body')
            ->and(stream_get_contents($request->bodyStream()))->toBe('small body');
    });

    it('maps a psr7 uploaded file to an UploadedFile', function (): void {
        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(
                    Stream::create('file contents'),
                    13,
                    UPLOAD_ERR_OK,
                    'avatar.png',
                    'image/png',
                ),
            ]);

        $bridge = new Psr7RequestBridge();
        $file = $bridge->bridge($psr7Request)->file('avatar');

        expect($file)->toBeInstanceOf(UploadedFile::class)
            ->and($file->clientFilename())->toBe('avatar.png')
            ->and($file->clientMediaType())->toBe('image/png')
            ->and($file->size())->toBe(13)
            ->and($file->error())->toBe(UPLOAD_ERR_OK)
            ->and($file->contents())->toBe('file contents');

        $bridge->removeTemporaryFiles();
    });

    it('maps nested and multiple psr7 uploaded files', function (): void {
        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'photos' => [
                    new Psr7UploadedFile(Stream::create('one'), 3, UPLOAD_ERR_OK, 'one.jpg', 'image/jpeg'),
                    new Psr7UploadedFile(Stream::create('two'), 3, UPLOAD_ERR_OK, 'two.jpg', 'image/jpeg'),
                ],
                'user' => [
                    'avatar' => new Psr7UploadedFile(Stream::create('me'), 2, UPLOAD_ERR_OK, 'me.png', 'image/png'),
                ],
            ]);

        $bridge = new Psr7RequestBridge();
        $request = $bridge->bridge($psr7Request);

        expect($request->files('photos'))->toHaveCount(2)
            ->and($request->files('photos')[1]->contents())->toBe('two')
            ->and($request->file('user.avatar')->clientFilename())->toBe('me.png');

        $bridge->removeTemporaryFiles();
    });

    it('maps a failed psr7 upload with its error code', function (): void {
        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(Stream::create(''), 0, UPLOAD_ERR_INI_SIZE, 'huge.png', 'image/png'),
            ]);

        $file = (new Psr7RequestBridge())->bridge($psr7Request)->file('avatar');

        expect($file->error())->toBe(UPLOAD_ERR_INI_SIZE)
            ->and($file->isValid())->toBeFalse()
            ->and($file->clientFilename())->toBe('huge.png');
    });

    it('reuses the file path of a file-backed psr7 upload stream', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'rr-upload-');
        file_put_contents($path, 'from roadrunner');

        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(
                    Stream::create(fopen($path, 'rb')),
                    15,
                    UPLOAD_ERR_OK,
                    'a.txt',
                    'text/plain',
                ),
            ]);

        $bridge = new Psr7RequestBridge();
        $file = $bridge->bridge($psr7Request)->file('avatar');
        $bridge->removeTemporaryFiles();

        expect($file->tempPath())->toBe($path)
            ->and(file_exists($path))->toBeTrue();

        unlink($path);
    });

    it('removes temporary upload files it created', function (): void {
        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(
                    Stream::create('file contents'),
                    13,
                    UPLOAD_ERR_OK,
                    'avatar.png',
                    'image/png',
                ),
            ]);

        $bridge = new Psr7RequestBridge();
        $tempPath = $bridge->bridge($psr7Request)->file('avatar')->tempPath();

        expect(file_exists($tempPath))->toBeTrue();

        $bridge->removeTemporaryFiles();

        expect(file_exists($tempPath))->toBeFalse();
    });

    it('activates the uploaded path registry when it bridges a request without uploads', function (): void {
        $registry = new UploadedPathRegistry();

        (new Psr7RequestBridge($registry))->bridge(new ServerRequest('GET', 'https://example.test/'));

        expect($registry->isActive())->toBeTrue();
    });

    it('registers the temp file roadrunner wrote for an upload', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'rr-upload-');
        file_put_contents($path, 'from roadrunner');
        $registry = new UploadedPathRegistry();

        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(
                    Stream::create(fopen($path, 'rb')),
                    15,
                    UPLOAD_ERR_OK,
                    'a.txt',
                    'text/plain',
                ),
            ]);

        $file = (new Psr7RequestBridge($registry))->bridge($psr7Request)->file('avatar');

        expect($registry->isRegistered($file->tempPath()))->toBeTrue()
            ->and($registry->isRegistered($path . '-other'))->toBeFalse();

        unlink($path);
    });

    it('registers the temp file it copied a non-file upload stream to', function (): void {
        $registry = new UploadedPathRegistry();

        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(
                    Stream::create('file contents'),
                    13,
                    UPLOAD_ERR_OK,
                    'a.png',
                    'image/png',
                ),
            ]);

        $bridge = new Psr7RequestBridge($registry);
        $file = $bridge->bridge($psr7Request)->file('avatar');

        expect($registry->isRegistered($file->tempPath()))->toBeTrue();

        $bridge->removeTemporaryFiles();
    });

    it('does not register a path for an upload that failed', function (): void {
        $registry = new UploadedPathRegistry();

        $psr7Request = (new ServerRequest('POST', 'https://example.test/users'))
            ->withUploadedFiles([
                'avatar' => new Psr7UploadedFile(Stream::create(''), 0, UPLOAD_ERR_INI_SIZE, 'huge.png', 'image/png'),
            ]);

        (new Psr7RequestBridge($registry))->bridge($psr7Request);

        expect($registry->isRegistered(''))->toBeFalse();
    });
});
