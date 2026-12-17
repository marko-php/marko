<?php

declare(strict_types=1);

namespace Marko\Filesystem\S3\Tests\Support;

use Aws\Result;
use Closure;
use GuzzleHttp\Psr7\Utils;

/**
 * A getObject handler for MockS3Client that answers a Range the way S3 does:
 * 206 values with a ContentRange, a 416 for a start past the end and a 404
 * for another key.
 */
class RangeAnsweringObject
{
    /**
     * @return Closure(array<string, mixed>): Result
     */
    public static function handler(
        string $key,
        string $contents,
    ): Closure {
        return static function (array $arguments) use ($key, $contents): Result {
            if ($arguments['Key'] !== $key) {
                throw MockS3Client::createException('NoSuchKey', 404);
            }

            $size = strlen($contents);

            if (!isset($arguments['Range'])) {
                return new Result(['Body' => Utils::streamFor($contents), 'ContentLength' => $size]);
            }

            preg_match('/^bytes=(\d+)-(\d*)$/', (string) $arguments['Range'], $matches);

            $first = (int) $matches[1];

            if ($first >= $size) {
                throw MockS3Client::createException('InvalidRange', 416);
            }

            $last = $matches[2] === ''
                ? $size - 1
                : min((int) $matches[2], $size - 1);
            $slice = substr($contents, $first, $last - $first + 1);

            return new Result([
                'Body' => Utils::streamFor($slice),
                'ContentLength' => strlen($slice),
                'ContentRange' => "bytes $first-$last/$size",
            ]);
        };
    }
}
