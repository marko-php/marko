<?php

declare(strict_types=1);

namespace Marko\Forms;

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Forms\Config\FormsConfig;
use Marko\Forms\Exceptions\FormsException;
use Marko\Routing\Attributes\HttpExceptionResponder;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Http\HttpExceptionResponderInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Exceptions\InvalidFlashDataException;
use Marko\Validation\Exceptions\ValidationException;
use Uri\WhatWg\Url;

/**
 * Turns a ValidationException into the server-rendered form round trip: flash
 * the errors and the submitted input, then redirect back (303) so the form
 * shows them.
 *
 * It is registered for ValidationException only and answers every route once
 * marko/forms is installed. It passes (returns null, so the routing pipeline
 * renders its 422 response) for requests that want JSON or send a JSON body,
 * and for routes without a session; the instanceof check in respond() keeps
 * direct callers safe with any other exception. The redirect goes to the
 * Referer only when it has the request's origin; otherwise to
 * forms.fallback_redirect.
 */
#[HttpExceptionResponder(exception: ValidationException::class)]
readonly class ValidationErrorResponder implements HttpExceptionResponderInterface
{
    private const array DEFAULT_PORTS = [80, 443];

    public function __construct(
        private SessionInterface $session,
        private FlashedFormStateWriter $writer,
        private FormsConfig $config,
    ) {}

    /**
     * @throws FormsException|InvalidFlashDataException|RequestBodyTooLargeException
     */
    public function respond(
        HttpExceptionInterface $exception,
        Request $request,
    ): ?Response {
        if (
            !$exception instanceof ValidationException
            || $request->wantsJson()
            || $request->isJson()
            || !$this->session->isAvailable()
        ) {
            return null;
        }

        $this->writer->flash($exception->errors(), $request->post());

        return Response::redirect($this->redirectTarget($request), 303);
    }

    /**
     * The path and query of a same-origin Referer, else the configured fallback.
     *
     * @throws FormsException
     */
    private function redirectTarget(
        Request $request,
    ): string {
        $referer = Url::parse($request->header('Referer') ?? '');
        // host() falls back to SERVER_NAME, which this check never did: no Host header means no match.
        $requestAuthority = $this->requestAuthority(
            $request->header('Host') === null ? null : $request->host(),
        );

        if (
            $referer === null
            || $requestAuthority === null
            || !in_array($referer->getScheme(), ['http', 'https'], true)
            || $this->authority($referer) !== $requestAuthority
        ) {
            return $this->config->fallbackRedirect();
        }

        // Collapse leading slashes: '//evil.example' in the path would be a protocol-relative URL
        $path = '/' . ltrim($referer->getPath(), '/\\');
        $query = $referer->getQuery();

        return $query === null ? $path : "$path?$query";
    }

    /**
     * The authority of the request's host (the visitor's, behind a trusted proxy),
     * or null when it is missing or holds more than a host and an optional port.
     */
    private function requestAuthority(
        ?string $host,
    ): ?string {
        $parsed = $host === null ? null : Url::parse("http://$host");

        if (
            $parsed === null
            || $parsed->getUsername() !== null
            || $parsed->getPassword() !== null
            || $parsed->getPath() !== '/'
            || $parsed->getQuery() !== null
            || $parsed->getFragment() !== null
        ) {
            return null;
        }

        return $this->authority($parsed);
    }

    /**
     * Host and port, with the default HTTP/HTTPS ports left out. The scheme is
     * not compared: behind a TLS-terminating proxy the application often sees
     * http while the browser's Referer says https.
     */
    private function authority(
        Url $url,
    ): ?string {
        $host = $url->getAsciiHost();
        $port = $url->getPort();

        if (
            $host === null
            || $host === ''
        ) {
            return null;
        }

        return ($port === null || in_array($port, self::DEFAULT_PORTS, true))
            ? $host
            : "$host:$port";
    }
}
