<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\SignedUrl;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Local\Upload\UploadsLocation;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Exceptions\InvalidSignatureException;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\Http\Request;
use Marko\Routing\RoutingConfig;
use Marko\Routing\Signing\UrlSignerInterface;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Builds and checks the signed URLs a local disk hands out.
 *
 * It uses routing only through type hints, so it loads without marko/routing.
 */
readonly class LocalSignedUrls
{
    public const string FILE_ROUTE = 'filesystem.local.file';

    public const string PART_ROUTE = 'filesystem.local.part';

    private const int MAX_EXPIRATION = 604800;

    /**
     * Every parameter of a signed URL of a local disk that the signature must cover.
     */
    private const array SIGNED_PARAMETERS = ['disk', 'path', 'upload', 'part', 'expires'];

    public function __construct(
        private UrlSignerInterface $urlSigner,
        private RoutingConfig $routingConfig,
        private FilesystemConfig $filesystemConfig,
        private ClockInterface $clock,
        private UploadsLocation $uploadsLocation,
    ) {}

    /**
     * Check a signed request and return the values of the named query parameters.
     *
     * @return array<string, string>
     * @throws HttpException|InvalidSignatureException|FilesystemException|UrlSigningException|ConfigNotFoundException|MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function verify(
        Request $request,
        string ...$names,
    ): array {
        $this->assertDiskAllowsSignedUrls($request->query('disk'));
        $this->assertSignedParametersCovered();

        if ($request->query('expires') === null) {
            throw InvalidSignatureException::invalid();
        }

        $this->urlSigner->assertValidSignature($request);

        $values = [];

        foreach ($names as $name) {
            $value = $request->query($name);

            if (!is_string($value)) {
                throw HttpException::notFound();
            }

            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * A parameter on routing.signing.ignored_parameters is left out of the signature, so anyone
     * could change it. An ignored expires could be raised by anyone.
     *
     * @throws FilesystemException|ConfigNotFoundException
     */
    private function assertSignedParametersCovered(): void
    {
        $ignored = array_intersect(self::SIGNED_PARAMETERS, $this->routingConfig->signingIgnoredParameters());

        if ($ignored !== []) {
            $name = array_first($ignored);

            throw new FilesystemException(
                message: "The URL parameter '$name' is on routing.signing.ignored_parameters",
                context: "A parameter on that list is left out of the signature, so anyone could change '$name' in a signed URL of a local disk",
                suggestion: "Remove '$name' from signing.ignored_parameters in config/routing.php",
            );
        }
    }

    /**
     * The same limits as an S3 pre-signed URL: 1 second to 7 days.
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

    /**
     * Anything but a configured local disk with signed_urls switched on is a 404, so a scan of
     * an app that has no signing key gets the same answer as any other app.
     *
     * @throws HttpException
     */
    private function assertDiskAllowsSignedUrls(
        mixed $disk,
    ): void {
        if (!is_string($disk)) {
            throw HttpException::notFound();
        }

        try {
            $config = $this->filesystemConfig->getDisk($disk);
        } catch (FilesystemException) {
            throw HttpException::notFound();
        }

        if (
            ($config['driver'] ?? null) !== 'local'
            || ($config['signed_urls'] ?? null) !== true
        ) {
            throw HttpException::notFound();
        }
    }

    /**
     * @throws FilesystemException|UrlGenerationException|UrlSigningException|ConfigNotFoundException|InvalidDurationException
     */
    public function fileUrl(
        string $disk,
        string $path,
        Duration $expiration,
    ): string {
        $this->assertSignedParametersCovered();
        $this->assertExpirationInRange($expiration);

        return $this->urlSigner->signedRoute(
            self::FILE_ROUTE,
            ['disk' => $disk, 'path' => $this->uploadsLocation->filePath($disk, $path, 'A temporary URL')],
            $this->clock->now()->modify('+' . Durations::toSeconds($expiration) . ' seconds'),
        );
    }

    /**
     * @throws FilesystemException|UrlGenerationException|UrlSigningException|ConfigNotFoundException|InvalidDurationException
     */
    public function partUrl(
        string $disk,
        string $uploadId,
        int $partNumber,
        Duration $expiration,
    ): string {
        $this->assertSignedParametersCovered();
        $this->assertExpirationInRange($expiration);

        return $this->urlSigner->signedRoute(
            self::PART_ROUTE,
            ['disk' => $disk, 'upload' => $uploadId, 'part' => $partNumber],
            $this->clock->now()->modify('+' . Durations::toSeconds($expiration) . ' seconds'),
        );
    }
}
