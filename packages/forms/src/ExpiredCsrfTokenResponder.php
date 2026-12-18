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
use Marko\Security\Exceptions\CsrfTokenMismatchException;
use Marko\Security\Middleware\CsrfMiddleware;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Exceptions\InvalidFlashDataException;
use Marko\Validation\Validation\ValidationErrors;

/**
 * Turns a CsrfTokenMismatchException into the server-rendered round trip: flash
 * a message and, for a same-origin post only, the submitted input, then
 * redirect back (303) so the form shows them.
 *
 * It is opt-in (forms.csrf_expired.redirect) and passes (returns null, so the
 * routing pipeline renders its 419 response) when it is off, for requests that
 * want JSON or send a JSON body, and for routes without a session. A failed
 * CSRF check may be a forged cross-site post, so the input is flashed only when
 * the Referer has the request's origin; otherwise the user lands on
 * forms.fallback_redirect with the message alone.
 */
#[HttpExceptionResponder(exception: CsrfTokenMismatchException::class)]
readonly class ExpiredCsrfTokenResponder implements HttpExceptionResponderInterface
{
    // No user field can be named like the token field, so the message cannot clash with a field error.
    public const string ERROR_KEY = CsrfMiddleware::TOKEN_FIELD;

    public function __construct(
        private SessionInterface $session,
        private FlashedFormStateWriter $writer,
        private FormsConfig $config,
        private SameOriginReferer $sameOriginReferer = new SameOriginReferer(),
    ) {}

    /**
     * @throws FormsException|InvalidFlashDataException|RequestBodyTooLargeException
     */
    public function respond(
        HttpExceptionInterface $exception,
        Request $request,
    ): ?Response {
        if (
            !$exception instanceof CsrfTokenMismatchException
            || !$this->config->redirectsExpiredCsrfToken
            || $request->wantsJson()
            || $request->isJson()
            || !$this->session->isAvailable()
        ) {
            return null;
        }

        $path = $this->sameOriginReferer->path($request);

        $this->writer->flash(
            new ValidationErrors([self::ERROR_KEY => [$this->message()]]),
            // A failed CSRF check may be a forged cross-site post: only a same-origin post's input is flashed.
            $path === null ? [] : $request->post(),
        );

        return Response::redirect($path ?? $this->config->fallbackRedirect, 303);
    }

    /**
     * The text shown to the user. Override it in a Preference to translate it.
     *
     * @throws FormsException When the message is empty or blank
     */
    protected function message(): string
    {
        if (trim($this->config->expiredCsrfTokenMessage) === '') {
            throw FormsException::blankExpiredCsrfTokenMessage();
        }

        return $this->config->expiredCsrfTokenMessage;
    }
}
