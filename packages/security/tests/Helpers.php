<?php

declare(strict_types=1);

namespace Marko\Security\Tests;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Routing\Http\Cookie;
use Marko\Routing\Http\Response;
use Marko\Security\Config\SecurityConfig;
use Marko\Security\Contracts\CsrfTokenManagerInterface;
use Marko\Security\Middleware\CsrfMiddleware;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionInterface;
use Marko\Testing\Fake\FakeSession;

/**
 * A `Response` subclass carrying extra state, used to prove that middleware
 * decorates the response returned by `$next()` instead of rebuilding a base
 * `Response` and discarding subclass identity (loaded via composer
 * autoload-dev.files).
 */
class TaggedResponse extends Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $tag,
        string $body = '',
        int $statusCode = 200,
        array $headers = [],
    ) {
        parent::__construct($body, $statusCode, $headers);
    }
}

/**
 * A `Response` subclass carrying a simulated streamed payload, used to prove
 * that streaming state survives middleware that used to rebuild a base
 * `Response`.
 */
class StreamingLikeResponse extends Response
{
    /**
     * @param list<string> $chunks
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly array $chunks,
        int $statusCode = 200,
        array $headers = [],
    ) {
        parent::__construct('', $statusCode, $headers);
    }

    /**
     * @return list<string>
     */
    public function chunks(): array
    {
        return $this->chunks;
    }
}

final class Helpers
{
    /**
     * @param array<string, string> $headers
     */
    public static function createTaggedResponse(
        string $tag = 'tagged',
        string $body = '',
        int $statusCode = 200,
        array $headers = [],
    ): TaggedResponse {
        return new TaggedResponse($tag, $body, $statusCode, $headers);
    }

    /**
     * @param list<string> $chunks
     * @param array<string, string> $headers
     */
    public static function createStreamingLikeResponse(
        array $chunks = ['event: message', 'data: hello'],
        int $statusCode = 200,
        array $headers = [],
    ): StreamingLikeResponse {
        return new StreamingLikeResponse($chunks, $statusCode, $headers);
    }

    public const string SESSION_COOKIE = 'marko_session';

    public const string SESSION_ID = 'resumed-session-id';

    /**
     * A started session with id SESSION_ID, as SessionMiddleware leaves it
     * for a request carrying that session cookie.
     */
    public static function createResumedSession(): FakeSession
    {
        $session = new FakeSession();
        $session->setId(self::SESSION_ID);
        $session->start();

        return $session;
    }

    /**
     * Cookies of a request that resumes createResumedSession().
     *
     * @return array<string, string>
     */
    public static function resumedSessionCookies(): array
    {
        return [self::SESSION_COOKIE => self::SESSION_ID];
    }

    /**
     * A CsrfMiddleware over a started FakeSession (or the given session) and
     * session cookie config that defaults to the shipped session.php values.
     *
     * @param class-string<CsrfMiddleware> $middlewareClass
     *
     * @throws InvalidDurationException
     */
    public static function createCsrfMiddleware(
        CsrfTokenManagerInterface $tokenManager,
        ?SessionInterface $session = null,
        bool $sessionCookieSecure = true,
        string $middlewareClass = CsrfMiddleware::class,
    ): CsrfMiddleware {
        return new $middlewareClass(
            tokenManager: $tokenManager,
            session: $session ?? self::createResumedSession(),
            sessionConfig: new SessionConfig(
                driver: 'file',
                lifetime: Durations::ofMinutes(120, 'session.lifetime'),
                expireOnClose: false,
                path: 'storage/sessions',
                cookieName: self::SESSION_COOKIE,
                cookiePath: '/',
                cookieDomain: '',
                cookieSecure: $sessionCookieSecure,
                cookieHttpOnly: true,
                cookieSameSite: 'lax',
                gcProbability: 2,
                gcDivisor: 100,
            ),
        );
    }

    public static function findXsrfCookie(
        Response $response,
    ): ?Cookie {
        foreach ($response->cookies() as $cookie) {
            if ($cookie->name() === CsrfMiddleware::COOKIE_NAME) {
                return $cookie;
            }
        }

        return null;
    }

    public static function createSecurityConfig(
        string $csrfSessionKey = '_csrf_token',
        string $headerXContentTypeOptions = 'nosniff',
        string $headerXFrameOptions = 'SAMEORIGIN',
        string $headerXXssProtection = '0',
        string $headerStrictTransportSecurity = 'max-age=31536000; includeSubDomains',
        string $headerReferrerPolicy = 'strict-origin-when-cross-origin',
        string $headerContentSecurityPolicy = "default-src 'self'",
    ): SecurityConfig {
        return new SecurityConfig(
            csrfSessionKey: $csrfSessionKey,
            headerXContentTypeOptions: $headerXContentTypeOptions,
            headerXFrameOptions: $headerXFrameOptions,
            headerXXssProtection: $headerXXssProtection,
            headerStrictTransportSecurity: $headerStrictTransportSecurity,
            headerReferrerPolicy: $headerReferrerPolicy,
            headerContentSecurityPolicy: $headerContentSecurityPolicy,
        );
    }
}
