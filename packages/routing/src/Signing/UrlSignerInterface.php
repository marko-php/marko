<?php

declare(strict_types=1);

namespace Marko\Routing\Signing;

use DateTimeImmutable;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\InvalidBaseUrlException;
use Marko\Routing\Exceptions\InvalidSignatureException;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\Http\Request;

/**
 * Signs URLs so they cannot be tampered with, optionally until an expiry time.
 *
 * A signed URL carries a `signature` query parameter (and `expires`, a Unix
 * timestamp, when it expires). The signature covers the scheme, host, path
 * and the canonicalised query string, so changing any of them, or moving the
 * link to another host, invalidates it.
 */
interface UrlSignerInterface
{
    /**
     * Build the URL for a named route and sign it.
     *
     * A relative URL ($absolute = false) is signed for the host of the
     * configured base URL (`routing.url`), so it only validates there.
     *
     * @param array<string, mixed> $parameters Same as UrlGeneratorInterface::route()
     * @throws UrlGenerationException|UrlSigningException|ConfigNotFoundException
     */
    public function signedRoute(
        string $name,
        array $parameters = [],
        ?DateTimeImmutable $expiresAt = null,
        bool $absolute = true,
    ): string;

    /**
     * Sign an existing URL. A relative URL is signed for the host of `routing.url`.
     *
     * @throws UrlSigningException|InvalidBaseUrlException|ConfigNotFoundException UrlSigningException when the key is not configured, or the URL already carries `signature`/`expires` or a fragment; InvalidBaseUrlException when a relative URL is signed and `routing.url` is malformed
     */
    public function sign(
        string $url,
        ?DateTimeImmutable $expiresAt = null,
    ): string;

    /**
     * Whether the request URL carries a valid, unexpired signature and the request body
     * does not repeat a signed query parameter.
     *
     * @throws UrlSigningException|ConfigNotFoundException|MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException When the signing keys are not configured, or the body cannot be read
     */
    public function hasValidSignature(
        Request $request,
    ): bool;

    /**
     * Throw unless the request URL carries a valid, unexpired signature and the request body
     * does not repeat a signed query parameter.
     *
     * @throws InvalidSignatureException|UrlSigningException|ConfigNotFoundException|MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function assertValidSignature(
        Request $request,
    ): void;
}
