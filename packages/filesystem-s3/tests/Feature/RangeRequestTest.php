<?php

declare(strict_types=1);

use Aws\Result;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Filesystem\S3\Tests\Support\MockS3Client;
use Marko\Filesystem\S3\Tests\Support\RangeAnsweringObject;
use Marko\Routing\File\FilesystemFileSource;
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\Request;

it('fetches only the range of an S3 object for an HTTP range request', function (): void {
    $contents = str_repeat('0123456789', 1_000);
    $client = MockS3Client::create([
        'headObject' => fn (): Result => new Result([
            'ContentLength' => strlen($contents),
            'LastModified' => new DateTimeImmutable('@1700000000'),
            'ContentType' => 'application/octet-stream',
        ]),
        'getObject' => RangeAnsweringObject::handler('media/clip.bin', $contents),
    ]);
    $source = new FilesystemFileSource(new S3Filesystem($client, MockS3Client::createConfig()), 'media/clip.bin');
    $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=100-149']);

    $response = FileResponse::fromSource($request, $source);
    $range = $response->byteRange();
    $body = implode('', [...$response->fileSource()->stream($range->start(), $range->length())]);
    $objectRequests = array_values(array_filter(
        $client->calls,
        fn (array $call): bool => $call['method'] === 'getObject',
    ));

    expect($response->statusCode())->toBe(206)
        ->and($body)->toBe(substr($contents, 100, 50))
        ->and($objectRequests)->toHaveCount(1)
        ->and($objectRequests[0]['args']['Range'])->toBe('bytes=100-149');
});
