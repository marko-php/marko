<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Filesystem;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Builds the URLs a FakeFilesystem hands out. They have no random parts and no signature: the
 * expiration comes from the injected clock, so a test can compare a URL with a string.
 */
readonly class FakeSignedUrls
{
    private const string BASE_URL = 'https://fake-disk.test';

    private const int MAX_EXPIRATION = 604800;

    public function __construct(
        private ClockInterface $clock,
    ) {}

    /**
     * @throws FilesystemException|PathException|InvalidDurationException
     */
    public function fileUrl(
        string $path,
        Duration $expiration,
    ): string {
        $expires = $this->expiresAt($expiration);
        $normalized = new PathNormalizer(BackslashPolicy::Reject)->normalize($path);

        if ($normalized === '') {
            throw PathException::invalidPath(path: $path, reason: 'A temporary URL needs a file, not the disk root');
        }

        return self::BASE_URL . '/' . implode(
            '/',
            array_map(rawurlencode(?), explode('/', $normalized)),
        ) . "?expires=$expires";
    }

    /**
     * @throws FilesystemException|InvalidDurationException
     */
    public function partUrl(
        string $uploadId,
        int $partNumber,
        Duration $expiration,
    ): string {
        $expires = $this->expiresAt($expiration);

        return self::BASE_URL . "/uploads/$uploadId/$partNumber?expires=$expires";
    }

    /**
     * From the expiration second on, as the local signer refuses.
     */
    public function hasExpired(
        string $url,
    ): bool {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $this->clock->now()->getTimestamp() >= (int) $query['expires'];
    }

    /**
     * @throws FilesystemException|InvalidDurationException
     */
    private function expiresAt(
        Duration $expiration,
    ): int {
        $this->assertExpirationInRange($expiration);

        return $this->clock->now()->getTimestamp() + Durations::toSeconds($expiration);
    }

    /**
     * The same limits as both real drivers: 1 second to 7 days.
     *
     * @throws FilesystemException
     */
    private function assertExpirationInRange(
        Duration $expiration,
    ): void {
        if (
            $expiration < Duration::fromSeconds(1)
            || $expiration > Duration::fromSeconds(self::MAX_EXPIRATION)
        ) {
            throw new FilesystemException(
                message: 'Invalid temporary URL expiration: ' . Durations::describe($expiration),
                context: 'Signed URLs must expire between 1 and ' . self::MAX_EXPIRATION . ' seconds (7 days)',
                suggestion: 'Pass an expiration of at least 1 second and no more than ' . self::MAX_EXPIRATION . ' seconds',
            );
        }
    }
}
