<?php

declare(strict_types=1);

namespace Marko\Session\Middleware;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Routing\Exceptions\CookieException;
use Marko\Routing\Http\Cookie;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Exceptions\InvalidSessionIdException;
use Psr\Clock\ClockInterface;

readonly class SessionMiddleware implements MiddlewareInterface
{
    /**
     * Session data key holding the Unix time the session cookie was last sent.
     */
    public const string COOKIE_SENT_AT_KEY = '_cookie_sent_at';

    private const int EXPIRED_COOKIE_OFFSET_SECONDS = 42000;

    public function __construct(
        private SessionInterface $session,
        private SessionConfig $sessionConfig,
        private ClockInterface $clock,
    ) {}

    /**
     * Starting is lazy for requests without a usable session cookie: the
     * session is armed and starts on first access, so cookieless traffic
     * that never touches it makes no handler call (no read, no GC).
     *
     * Persistence is lazy: the session is saved (and its cookie sent) only
     * when the request resumed an existing session from its cookie or
     * modified the session. A session nobody wrote to is discarded, so
     * cookieless traffic that never touches the session (bots, health
     * checks, static pages) creates no stored session and gets no cookie.
     *
     * A session is resumed only when the store knows the inbound id: under
     * strict mode PHP asks the handler's validateId() and replaces an unknown
     * or expired id with a fresh one. A cookie that resumed nothing (unknown,
     * expired or malformed) is expired on the response unless a new session
     * was persisted in its place, so the client stops replaying it.
     *
     * The cookie's expiry is fixed when it is sent, while the stored session's
     * expiry slides on every request. To keep an active user signed in, the
     * cookie is sent again once more than half of the lifetime has passed since
     * it was last sent. A new session and a regenerated id always send it.
     * With expire_on_close the cookie has no expiry and is never renewed.
     *
     * When another request destroyed the session while this one ran, save()
     * returns false and no session cookie is sent: the browser may already
     * hold the cookie that other request sent (a login in another tab), and
     * the old id or an expired cookie would replace it.
     *
     * @throws CookieException|InvalidDurationException
     */
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $inboundId = $this->inboundSessionId($request);

        if (!$this->session->isAvailable()) {
            $this->prepare($inboundId);
        }

        $resumed = $inboundId !== null
            && $this->session->getId() === $inboundId;
        $saved = false;
        $cookieDue = false;

        try {
            $response = $next($request);
            $cookieDue = $this->storeCookieTime($resumed, $inboundId);
        } finally {
            $saved = $this->close($resumed);
        }

        if (!$saved) {
            return ($inboundId !== null && !$resumed)
                ? $response->withCookie($this->expiredCookie())
                : $response;
        }

        return $this->attachSessionCookie($response, $inboundId, $cookieDue);
    }

    /**
     * Store the time the session cookie is about to be sent and return whether
     * it is due. Runs before close() saves the session, and only after the
     * controller returned: when it throws, the response is lost and the browser
     * never gets the cookie, so no time may be stored.
     *
     * Does nothing when the session is closed (destroyed, or saved by the
     * controller), when the cookie has no expiry, or when the session will be
     * discarded (storing the time would make it modified).
     *
     * @throws InvalidDurationException
     */
    private function storeCookieTime(
        bool $resumed,
        ?string $inboundId,
    ): bool {
        if (
            !$this->session->started
            || $this->sessionConfig->expireOnClose()
            || (
                !$resumed
                && !$this->session->isModified()
            )
        ) {
            return false;
        }

        $now = $this->clock->now()->getTimestamp();

        if (
            $this->session->getId() === $inboundId
            && !$this->isPastHalfLifetime($now)
        ) {
            return false;
        }

        $this->session->set(self::COOKIE_SENT_AT_KEY, $now);

        return true;
    }

    /**
     * @throws InvalidDurationException
     */
    private function isPastHalfLifetime(
        int $now,
    ): bool {
        $sentAt = $this->session->get(self::COOKIE_SENT_AT_KEY);

        return !is_int($sentAt)
            || ($now - $sentAt) * 2 > Durations::toSeconds($this->sessionConfig->lifetime());
    }

    /**
     * Save the session when it was resumed or modified, otherwise discard it.
     * Returns whether a cookie may follow: false when the session was discarded
     * or when its changes were dropped because another request destroyed it.
     */
    private function close(
        bool $resumed,
    ): bool {
        if (
            !$resumed
            && !$this->session->isModified()
        ) {
            $this->session->discard();

            return false;
        }

        return $this->session->save();
    }

    private function inboundSessionId(
        Request $request,
    ): ?string {
        $value = $request->cookie($this->sessionConfig->cookieName());

        return (is_string($value) && $value !== '')
            ? $value
            : null;
    }

    /**
     * Start the session eagerly when the request carries a well-formed
     * session cookie, so a resumed session is read before the controller runs
     * and its expiry slides on every request. Without one there is nothing to
     * resume: the session is only armed, and starts on first access. A
     * request that never touches it makes no handler call at all.
     */
    private function prepare(
        ?string $inboundId,
    ): void {
        if (
            $inboundId === null
            || !$this->seedSessionId($inboundId)
        ) {
            $this->session->arm();

            return;
        }

        $this->session->start();
    }

    /**
     * Returns whether the inbound id was accepted.
     */
    private function seedSessionId(
        string $inboundId,
    ): bool {
        try {
            $this->session->setId($inboundId);
        } catch (InvalidSessionIdException) {
            // Attacker-controlled cookie value — ignore and fall through to a fresh session
            // rather than surfacing a 500 for a tampered or malformed inbound cookie.
            return false;
        }

        return true;
    }

    /**
     * @throws CookieException|InvalidDurationException
     */
    private function attachSessionCookie(
        Response $response,
        ?string $inboundId,
        bool $cookieDue,
    ): Response {
        $outgoingId = $this->session->getId();

        if ($outgoingId === '') {
            return $response->withCookie($this->expiredCookie());
        }

        if (
            $outgoingId === $inboundId
            && !$cookieDue
        ) {
            return $response;
        }

        return $response->withCookie($this->freshCookie($outgoingId));
    }

    /**
     * @throws CookieException|InvalidDurationException
     */
    private function freshCookie(
        string $id,
    ): Cookie {
        return new Cookie(
            name: $this->sessionConfig->cookieName(),
            value: $id,
            expires: $this->sessionConfig->expireOnClose()
                ? null
                : $this->clock->now()->getTimestamp() + Durations::toSeconds($this->sessionConfig->lifetime()),
            path: $this->sessionConfig->cookiePath(),
            domain: $this->sessionConfig->cookieDomain(),
            secure: $this->sessionConfig->cookieSecure(),
            httpOnly: $this->sessionConfig->cookieHttpOnly(),
            sameSite: ucfirst($this->sessionConfig->cookieSameSite()),
        );
    }

    /**
     * @throws CookieException
     */
    private function expiredCookie(): Cookie
    {
        return new Cookie(
            name: $this->sessionConfig->cookieName(),
            value: '',
            expires: $this->clock->now()->getTimestamp() - self::EXPIRED_COOKIE_OFFSET_SECONDS,
            path: $this->sessionConfig->cookiePath(),
            domain: $this->sessionConfig->cookieDomain(),
            secure: $this->sessionConfig->cookieSecure(),
            httpOnly: $this->sessionConfig->cookieHttpOnly(),
        );
    }
}
