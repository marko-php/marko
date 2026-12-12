<?php

declare(strict_types=1);

namespace Marko\Authentication\Http;

use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Routing\Http\Request;
use Marko\Session\Contracts\SessionInterface;

/**
 * Keeps the intended URL in the session under `auth.intended_url`.
 *
 * Only the request's path and query string are stored, never a scheme or host.
 * Control characters are removed first, because browsers drop tabs and line
 * breaks from a URL and would read `/<tab>/evil.example` as another host. Leading
 * slashes and backslashes then collapse to one slash, so a request to
 * `//evil.example/` cannot turn the redirect back into an open redirect. A raw
 * control character is removed; its encoded form (`%09`) stays as it is.
 */
readonly class IntendedUrl implements IntendedUrlInterface
{
    public const string SESSION_KEY = 'auth.intended_url';

    public function __construct(
        private SessionInterface $session,
    ) {}

    public function remember(
        Request $request,
    ): void {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            $this->session->remove(static::SESSION_KEY);

            return;
        }

        $uri = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $request->server('REQUEST_URI') ?? '/');

        $this->session->set(static::SESSION_KEY, '/' . ltrim($uri, '/\\'));
    }

    public function pull(
        string $default,
    ): string {
        $url = $this->session->get(static::SESSION_KEY);
        $this->session->remove(static::SESSION_KEY);

        return is_string($url) ? $url : $default;
    }
}
