<?php

declare(strict_types=1);

use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Filesystem\S3\Tests\Support\MockS3Client;
use Marko\Filesystem\S3\Tests\Support\RangeAnsweringObject;
use Marko\Filesystem\Tests\Support\RangedReadContract;
use Time\Duration;

RangedReadContract::register(
    diskName: 'S3',
    makeDisk: function (string $path, string $contents): RangedReadInterface {
        $client = MockS3Client::create([
            'getObject' => RangeAnsweringObject::handler('data/blocks.bin', $contents),
        ]);

        return new S3Filesystem($client, MockS3Client::createConfig());
    },
);

it('asks S3 for the range and streams the answer', function (): void {
    $contents = RangedReadContract::contents();
    $client = MockS3Client::create([
        'getObject' => RangeAnsweringObject::handler('data/blocks.bin', $contents),
    ]);
    $disk = new S3Filesystem($client, MockS3Client::createConfig());

    $bounded = RangedReadContract::collect($disk->readRange('data/blocks.bin', 100, 50));
    $openEnded = RangedReadContract::collect($disk->readRange('data/blocks.bin', 199_000));
    $unbounded = RangedReadContract::collect($disk->readRange('data/blocks.bin', 199_990, PHP_INT_MAX));
    $requests = array_column($client->calls, 'args');

    expect($bounded)->toBe(substr($contents, 100, 50))
        ->and($openEnded)->toBe(substr($contents, 199_000))
        ->and($unbounded)->toBe(substr($contents, 199_990))
        ->and($requests[0]['Range'])->toBe('bytes=100-149')
        ->and($requests[1]['Range'])->toBe('bytes=199000-')
        ->and($requests[2]['Range'])->toBe('bytes=199990-')
        ->and($requests[0]['@http'])->toBe(['stream' => true])
        ->and($requests[0]['Key'])->toBe('data/blocks.bin');
});

it('throws when the service ignores the range', function (): void {
    $contents = RangedReadContract::contents();
    $answering = function (?string $contentRange) use ($contents): S3Filesystem {
        $client = MockS3Client::create([
            'getObject' => fn (): Result => new Result(array_filter([
                'Body' => Utils::streamFor(substr($contents, 100, 50)),
                'ContentLength' => 50,
                'ContentRange' => $contentRange,
            ])),
        ]);

        return new S3Filesystem($client, MockS3Client::createConfig());
    };

    expect(fn () => $answering(null)->readRange('data/blocks.bin', 100, 50))
        ->toThrow(FilesystemException::class, 'ContentRange')
        ->and(fn () => $answering('bytes 0-49/200000')->readRange('data/blocks.bin', 100, 50))
        ->toThrow(FilesystemException::class, 'bytes 0-49/200000')
        ->and(fn () => $answering('bytes 100-120/200000')->readRange('data/blocks.bin', 100, 50))
        ->toThrow(FilesystemException::class, 'bytes 100-120/200000')
        ->and(fn () => $answering('bytes 100-199999/200000')->readRange('data/blocks.bin', 100, 50))
        ->toThrow(FilesystemException::class, 'bytes 100-199999/200000')
        ->and(fn () => $answering('bytes 100-149/200000')->readRange('data/blocks.bin', 100))
        ->toThrow(FilesystemException::class, 'bytes 100-149/200000');
});

it('throws when the connection ends before the range is complete', function (): void {
    $contents = RangedReadContract::contents();
    $client = MockS3Client::create([
        'getObject' => fn (): Result => new Result([
            'Body' => Utils::streamFor(substr($contents, 100, 20)),
            'ContentRange' => 'bytes 100-149/200000',
        ]),
    ]);
    $disk = new S3Filesystem($client, MockS3Client::createConfig());
    $chunks = $disk->readRange('data/blocks.bin', 100, 50);

    expect(fn () => RangedReadContract::collect($chunks))
        ->toThrow(FileRangeException::class, 'Read only 20 of 50 expected bytes');
});

it("streams a range through the SDK's default handler", function (): void {
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2) . '/Support/ChunkedRangeServer.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    expect($process)->toBeResource();

    try {
        stream_set_timeout($pipes[1], 45);
        $port = (int) substr((string) fgets($pipes[1]), strlen('PORT '));

        expect($port)->toBeGreaterThan(0);

        $client = new S3Client([
            'version' => 'latest',
            'region' => 'us-east-1',
            'endpoint' => "http://127.0.0.1:$port",
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'http' => ['connect_timeout' => 30, 'timeout' => 45],
            'retries' => 0,
        ]);
        $disk = new S3Filesystem($client, MockS3Client::createConfig());

        $chunks = $disk->readRange('data/blocks.bin', 100, 50);
        $first = $chunks->current();

        // The server holds the last chunk back until it is told to go on
        fwrite($pipes[0], "go\n");
        fflush($pipes[0]);
        $chunks->next();
        $rest = '';

        while ($chunks->valid()) {
            $rest .= $chunks->current();
            $chunks->next();
        }

        $status = trim((string) fgets($pipes[1]));

        expect($first)->toBe('abcdefghijklmnopqrst')
            ->and($rest)->toBe('012345678901234567890123456789')
            ->and($status)->toBe('STATUS released');
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($process);
        proc_close($process);
    }
});

it('hands out temporary URLs through TemporaryUrlInterface', function (): void {
    $client = new S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
    ]);
    $disk = new S3Filesystem($client, MockS3Client::createConfig('uploads'));
    $asContract = fn (TemporaryUrlInterface $temporary): string => $temporary->temporaryUrl(
        'reports/2026 q1.pdf',
        Duration::fromSeconds(300),
    );

    $url = parse_url($asContract($disk));
    parse_str($url['query'], $query);

    expect($url['host'])->toBe('test-bucket.s3.amazonaws.com')
        ->and($url['path'])->toBe('/uploads/reports/2026%20q1.pdf')
        ->and($query['X-Amz-Expires'])->toBe('300')
        ->and($query)->toHaveKey('X-Amz-Signature');
});

it('wraps any other S3 error of a ranged read in a FilesystemException', function (): void {
    $client = MockS3Client::create([
        'getObject' => MockS3Client::createException('AccessDenied', 403),
    ]);
    $disk = new S3Filesystem($client, MockS3Client::createConfig());

    expect(fn () => $disk->readRange('data/blocks.bin', 0, 10))
        ->toThrow(FilesystemException::class, "Failed to read byte range of file: 'data/blocks.bin'");
});

it('throws when the answer to a ranged read has no stream', function (): void {
    $body = Utils::streamFor('0123456789');
    $body->detach();
    $client = MockS3Client::create([
        'getObject' => fn (): Result => new Result([
            'Body' => $body,
            'ContentLength' => 10,
            'ContentRange' => 'bytes 0-9/100',
        ]),
    ]);
    $disk = new S3Filesystem($client, MockS3Client::createConfig());

    expect(fn () => $disk->readRange('data/blocks.bin', 0, 10))
        ->toThrow(FilesystemException::class, 'data/blocks.bin');
});
