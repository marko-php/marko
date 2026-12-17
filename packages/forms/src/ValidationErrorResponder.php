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
     * @throws FormsException
     */
    private function redirectTarget(
        Request $request,
    ): string {
        return $this->sameOriginReferer->path($request) ?? $this->config->fallbackRedirect();
    }
}
