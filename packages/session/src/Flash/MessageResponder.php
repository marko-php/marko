<?php

declare(strict_types=1);

namespace Marko\Session\Flash;

use JsonException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\ActiveRequest;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;
use Marko\Session\Contracts\MessageResponderInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Exceptions\NoActiveRequestException;
use Override;

readonly class MessageResponder implements MessageResponderInterface
{
    public function __construct(
        private RedirectorInterface $redirector,
        private SessionInterface $session,
        private ActiveRequest $activeRequest,
    ) {}

    /**
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    #[Override]
    public function success(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response {
        return $this->message('success', $message, $redirectTo, $parameters, $jsonStatus);
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    #[Override]
    public function info(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response {
        return $this->message('info', $message, $redirectTo, $parameters, $jsonStatus);
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    #[Override]
    public function error(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 422,
    ): Response {
        return $this->message('error', $message, $redirectTo, $parameters, $jsonStatus);
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    #[Override]
    public function message(
        string $type,
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response {
        $request = $this->activeRequest->get()
            ?? throw NoActiveRequestException::forMessageResponse($type);

        $redirect = $this->redirector->toRoute($redirectTo, $parameters);

        if ($request->wantsJson()) {
            return Response::json(['message' => $message], $jsonStatus);
        }

        $this->session->flash()->add($type, $message);

        return $redirect;
    }
}
