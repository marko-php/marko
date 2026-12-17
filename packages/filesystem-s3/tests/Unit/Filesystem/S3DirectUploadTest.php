<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Exceptions\UploadStoredException;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Filesystem\S3\Tests\Support\MockS3Client;
use Marko\Filesystem\Values\UploadSession;
use Time\Duration;

it('begins an upload with the prefixed key and the content type of the file name', function (): void {
    $client = MockS3Client::create([
        'createMultipartUpload' => fn (array $args): array => ['UploadId' => 'upload-1'],
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));

    $session = $filesystem->beginUpload('docs/report.pdf', 12582912, 6291456);

    expect($session->path)->toBe('docs/report.pdf')
        ->and($session->id)->toBe('upload-1')
        ->and($session->size)->toBe(12582912)
        ->and($session->partSize)->toBe(6291456)
        ->and($client->calls)->toHaveCount(1)
        ->and($client->calls[0]['method'])->toBe('createMultipartUpload')
        ->and($client->calls[0]['args'])->toBe([
            'Bucket' => 'test-bucket',
            'Key' => 'uploads/docs/report.pdf',
            'ContentType' => 'application/pdf',
        ]);
});

it('refuses the disk root and paths that leave it as the path of an upload', function (string $path): void {
    $client = MockS3Client::create();
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));

    expect(fn () => $filesystem->beginUpload($path, 12582912, 6291456))->toThrow(PathException::class)
        ->and($client->calls)->toBeEmpty();
})->with(['', '/', '../outside.bin']);

it('refuses an upload path that ends in a slash', function (): void {
    $client = MockS3Client::create([
        'createMultipartUpload' => fn (array $args): array => ['UploadId' => 'upload-1'],
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));

    expect(fn () => $filesystem->beginUpload('videos/', 12582912, 6291456))->toThrow(PathException::class)
        ->and($client->calls)->toBeEmpty();
});

it('throws when S3 begins an upload without an id', function (mixed $answer): void {
    $client = MockS3Client::create([
        'createMultipartUpload' => fn (array $args): array => $answer,
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));

    try {
        $filesystem->beginUpload('docs/report.pdf', 12582912, 6291456);
    } catch (FilesystemException $exception) {
        expect($exception->getMessage())->toContain('docs/report.pdf')
            ->and($exception->getContext())->not->toBe('')
            ->and($exception->getSuggestion())->not->toBe('');

        return;
    }

    throw new LogicException('An upload without an id was accepted');
})->with([
    'no id' => [[]],
    'empty id' => [['UploadId' => '']],
]);

it('refuses part sizes and part counts S3 does not accept', function (): void {
    $client = MockS3Client::create([
        'createMultipartUpload' => fn (array $args): array => ['UploadId' => 'upload-1'],
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig());
    $mebibyte = 1024 * 1024;
    $refusal = static function (int $size, int $partSize) use ($filesystem): UploadException {
        try {
            $filesystem->beginUpload('big.bin', $size, $partSize);
        } catch (UploadException $exception) {
            return $exception;
        }

        throw new LogicException("Upload of $size bytes in parts of $partSize bytes was not refused");
    };

    $tooSmall = $refusal(8 * $mebibyte, 4 * $mebibyte);
    $tooLarge = $refusal(6 * 1024 * $mebibyte, 5 * 1024 * $mebibyte + 1);

    $tooMany = $refusal(10001 * 5 * $mebibyte, 5 * $mebibyte);

    expect($tooMany->getMessage())->toContain('10001 parts')
        ->and($tooMany->getSuggestion())->toContain((string) (int) ceil(10001 * 5 * $mebibyte / 10000))
        ->and($tooSmall->getMessage())->toContain((string) (4 * $mebibyte))
        ->and($tooSmall->getSuggestion())->toContain((string) (5 * $mebibyte))
        ->and($tooLarge->getMessage())->toContain((string) (5 * 1024 * $mebibyte + 1))
        ->and($tooLarge->getSuggestion())->toContain((string) (5 * 1024 * $mebibyte))
        ->and($client->calls)->toBeEmpty()
        ->and($filesystem->beginUpload('small.bin', 4 * $mebibyte, 4 * $mebibyte)->partCount())->toBe(1);
});

it('signs a URL for one part of one upload', function (): void {
    $config = MockS3Client::createConfig('uploads');
    $filesystem = new S3Filesystem(new S3Client($config->toClientOptions()), $config);
    $session = new UploadSession('docs/report.pdf', 'upload-1', 12 * 1024 * 1024, 6 * 1024 * 1024);

    $url = $filesystem->partUrl($session, 2, Duration::fromSeconds(600));

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(parse_url($url, PHP_URL_HOST))->toBe('test-bucket.s3.amazonaws.com')
        ->and(parse_url($url, PHP_URL_PATH))->toBe('/uploads/docs/report.pdf')
        ->and($query['partNumber'])->toBe('2')
        ->and($query['uploadId'])->toBe('upload-1')
        ->and($query['X-Amz-Expires'])->toBe('600')
        ->and($query['X-Amz-SignedHeaders'])->toBe('host')
        ->and(
            array_filter(array_keys($query), static fn (string $name): bool => stripos($name, 'checksum') !== false),
        )->toBeEmpty();
});

it('refuses a part URL for a part the upload does not have or an expiry S3 does not accept', function (): void {
    $client = MockS3Client::create();
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig());
    $session = new UploadSession('big.bin', 'upload-1', 12 * 1024 * 1024, 6 * 1024 * 1024);

    expect(fn () => $filesystem->partUrl($session, 3, Duration::fromSeconds(600)))->toThrow(UploadException::class)
        ->and(fn () => $filesystem->partUrl($session, 1, Duration::fromSeconds(604801)))->toThrow(
            FilesystemException::class,
        )
        ->and($client->calls)->toBeEmpty();
});

it('completes an upload with the parts S3 lists', function (): void {
    $mebibyte = 1024 * 1024;
    $client = MockS3Client::create([
        'listParts' => fn (array $args): array => isset($args['PartNumberMarker'])
            ? [
                'IsTruncated' => false,
                'Parts' => [
                    ['PartNumber' => 3, 'Size' => 3 * $mebibyte, 'ETag' => '"etag-3"'],
                ],
            ]
            : [
                'IsTruncated' => true,
                'NextPartNumberMarker' => 2,
                'Parts' => [
                    ['PartNumber' => 1, 'Size' => 6 * $mebibyte, 'ETag' => '"etag-1"'],
                    ['PartNumber' => 2, 'Size' => 6 * $mebibyte, 'ETag' => '"etag-2"'],
                ],
            ],
        'headObject' => fn (array $args): array => [
            'ContentLength' => 15 * $mebibyte,
            'LastModified' => new DateTimeImmutable('@1700000000'),
            'ContentType' => 'application/pdf',
        ],
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));
    $session = new UploadSession('docs/report.pdf', 'upload-1', 15 * $mebibyte, 6 * $mebibyte);

    $info = $filesystem->completeUpload($session);

    $methods = array_column($client->calls, 'method');

    expect($methods)->toBe(['listParts', 'listParts', 'completeMultipartUpload', 'headObject'])
        ->and($client->calls[0]['args'])->toBe([
            'Bucket' => 'test-bucket',
            'Key' => 'uploads/docs/report.pdf',
            'UploadId' => 'upload-1',
        ])
        ->and($client->calls[1]['args']['PartNumberMarker'])->toBe(2)
        ->and($client->calls[2]['args'])->toBe([
            'Bucket' => 'test-bucket',
            'Key' => 'uploads/docs/report.pdf',
            'UploadId' => 'upload-1',
            'MultipartUpload' => [
                'Parts' => [
                    ['PartNumber' => 1, 'ETag' => '"etag-1"'],
                    ['PartNumber' => 2, 'ETag' => '"etag-2"'],
                    ['PartNumber' => 3, 'ETag' => '"etag-3"'],
                ],
            ],
        ])
        ->and($info->path)->toBe('docs/report.pdf')
        ->and($info->size)->toBe(15 * $mebibyte)
        ->and($info->lastModified)->toBe(1700000000)
        ->and($info->mimeType)->toBe('application/pdf')
        ->and($info->isDirectory)->toBeFalse()
        ->and($info->visibility)->toBeNull();
});

it('throws instead of looping when a truncated listing of parts has no higher marker', function (): void {
    $client = MockS3Client::create([
        'listParts' => fn (array $args): array => [
            'IsTruncated' => true,
            'NextPartNumberMarker' => $args['PartNumberMarker'] ?? 0,
            'Parts' => [],
        ],
    ]);
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig());
    $session = new UploadSession('big.bin', 'upload-1', 12 * 1024 * 1024, 6 * 1024 * 1024);

    expect(fn () => $filesystem->completeUpload($session))->toThrow(FilesystemException::class)
        ->and(array_column($client->calls, 'method'))->not->toContain('completeMultipartUpload')
        ->and(count($client->calls))->toBeLessThan(5);
});

it('refuses to complete an upload with a missing, extra or wrongly sized part', function (): void {
    $mebibyte = 1024 * 1024;
    $session = new UploadSession('big.bin', 'upload-1', 15 * $mebibyte, 6 * $mebibyte);
    $attempt = static function (array $sizes) use ($session, $mebibyte): array {
        $parts = [];

        foreach ($sizes as $number => $size) {
            $parts[] = ['PartNumber' => $number, 'Size' => $size * $mebibyte, 'ETag' => "\"etag-$number\""];
        }

        $client = MockS3Client::create(['listParts' => fn (array $args): array => ['Parts' => $parts]]);
        $filesystem = new S3Filesystem($client, MockS3Client::createConfig());

        try {
            $filesystem->completeUpload($session);
        } catch (UploadException $exception) {
            return [$exception, $client];
        }

        throw new LogicException('The upload was completed');
    };

    [$missing, $missingClient] = $attempt([1 => 6, 3 => 3]);
    [$extra, $extraClient] = $attempt([1 => 6, 2 => 6, 3 => 3, 4 => 6]);
    [$wrongSize, $wrongSizeClient] = $attempt([1 => 6, 2 => 5, 3 => 3]);

    expect($missing->getMessage())->toContain('parts missing: 2')
        ->and($extra->getMessage())->toContain('Invalid part number 4')
        ->and($wrongSize->getMessage())->toContain('part 2')
        ->toContain((string) (5 * $mebibyte))
        ->toContain((string) (6 * $mebibyte))
        ->and(array_column($missingClient->calls, 'method'))->toBe(['listParts'])
        ->and(array_column($extraClient->calls, 'method'))->toBe(['listParts'])
        ->and(array_column($wrongSizeClient->calls, 'method'))->toBe(['listParts']);
});

it('aborts an upload, also one that is already gone', function (): void {
    $session = new UploadSession('docs/report.pdf', 'upload-1', 12 * 1024 * 1024, 6 * 1024 * 1024);
    $client = MockS3Client::create();
    $filesystem = new S3Filesystem($client, MockS3Client::createConfig('uploads'));

    $filesystem->abortUpload($session);

    expect($filesystem)->toBeInstanceOf(DirectUploadInterface::class)
        ->and($client->calls)->toHaveCount(1)
        ->and($client->calls[0]['method'])->toBe('abortMultipartUpload')
        ->and($client->calls[0]['args'])->toBe([
            'Bucket' => 'test-bucket',
            'Key' => 'uploads/docs/report.pdf',
            'UploadId' => 'upload-1',
        ]);

    $goneClient = MockS3Client::create([
        'abortMultipartUpload' => MockS3Client::createException('NoSuchUpload'),
    ]);

    $noBucketClient = MockS3Client::create([
        'abortMultipartUpload' => MockS3Client::createException('NoSuchBucket'),
    ]);
    $noBucket = new S3Filesystem($noBucketClient, MockS3Client::createConfig());

    expect((new S3Filesystem($goneClient, MockS3Client::createConfig()))->abortUpload($session))->toBeNull()
        ->and($goneClient->calls)->toHaveCount(1)
        ->and(fn () => $noBucket->abortUpload($session))->toThrow(FilesystemException::class);
});

it('tells a stored upload apart when its information cannot be read', function (): void {
    $mebibyte = 1024 * 1024;
    $session = new UploadSession('big.bin', 'upload-1', 6 * $mebibyte, 6 * $mebibyte);
    $attempt = static function (string $code, int $status) use ($session, $mebibyte): array {
        $client = MockS3Client::create([
            'listParts' => fn (array $args): array => [
                'Parts' => [['PartNumber' => 1, 'Size' => 6 * $mebibyte, 'ETag' => '"etag-1"']],
            ],
            'headObject' => MockS3Client::createException($code, $status),
        ]);

        try {
            new S3Filesystem($client, MockS3Client::createConfig())->completeUpload($session);
        } catch (UploadStoredException $exception) {
            return [$exception, $client];
        }

        throw new LogicException("A refused headObject ($code) was not reported as a stored upload");
    };

    [$denied, $deniedClient] = $attempt('AccessDenied', 403);
    [$missing] = $attempt('NoSuchKey', 404);

    expect($denied)->toBeInstanceOf(FilesystemException::class)
        ->and($denied)->not->toBeInstanceOf(UploadException::class)
        ->and($denied->getMessage())->toContain('big.bin')
        ->toContain('stored')
        ->and($denied->getContext())->toContain('upload-1')
        ->and($denied->getSuggestion())->toContain('info()')
        ->toContain('s3:GetObject')
        ->and($denied->getPrevious())->not->toBeNull()
        ->and($missing)->toBeInstanceOf(UploadStoredException::class)
        ->and(array_column($deniedClient->calls, 'method'))->toBe([
            'listParts',
            'completeMultipartUpload',
            'headObject',
        ]);
});

it('reports an unknown upload when completing', function (): void {
    $mebibyte = 1024 * 1024;
    $session = new UploadSession('big.bin', 'upload-1', 6 * $mebibyte, 6 * $mebibyte);
    $listParts = fn (array $args): array => [
        'Parts' => [['PartNumber' => 1, 'Size' => 6 * $mebibyte, 'ETag' => '"etag-1"']],
    ];
    $whileListing = new S3Filesystem(
        MockS3Client::create(['listParts' => MockS3Client::createException('NoSuchUpload')]),
        MockS3Client::createConfig(),
    );
    $whileCompleting = new S3Filesystem(
        MockS3Client::create([
            'listParts' => $listParts,
            'completeMultipartUpload' => MockS3Client::createException('NoSuchUpload'),
        ]),
        MockS3Client::createConfig(),
    );
    $noBucket = new S3Filesystem(
        MockS3Client::create(['listParts' => MockS3Client::createException('NoSuchBucket')]),
        MockS3Client::createConfig(),
    );

    expect(fn () => $whileListing->completeUpload($session))->toThrow(UploadNotFoundException::class)
        ->and(fn () => $whileCompleting->completeUpload($session))->toThrow(UploadNotFoundException::class)
        ->and(fn () => $noBucket->completeUpload($session))->toThrow(FilesystemException::class);
});
