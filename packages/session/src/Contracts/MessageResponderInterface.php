<?php

declare(strict_types=1);

namespace Marko\Session\Contracts;

use JsonException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;
use Marko\Session\Exceptions\NoActiveRequestException;

/**
 * Answers an action with a message for the user.
 *
 * A browser gets a flash message and a 303 redirect to a named route. A client
 * that wants JSON (Request::wantsJson()) gets `{"message": "..."}`, and the
 * session is not touched. The route is resolved for both, so a wrong name or a
 * missing parameter throws whatever the client wants.
 */
interface MessageResponderInterface
{
    /**
     * Answer with a message of type `success`.
     *
     * @param string $redirectTo Name of the route a browser goes to
     * @param array<string, mixed> $parameters Parameters of that route, as in UrlGeneratorInterface::route()
     * @param int $jsonStatus Status of the JSON answer; a browser always gets the redirect
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    public function success(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response;

    /**
     * Answer with a message of type `info`. The parameters are those of success().
     *
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    public function info(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response;

    /**
     * Answer with a message of type `error`. The JSON status is 422 unless another is given, so an
     * API client does not take a failed action for a success. The parameters are those of success().
     *
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    public function error(
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 422,
    ): Response;

    /**
     * Answer with a message of a type of your own, e.g. `warning`. The other parameters are those of success().
     *
     * @param array<string, mixed> $parameters
     * @throws NoActiveRequestException|UrlGenerationException|ConfigNotFoundException|JsonException
     */
    public function message(
        string $type,
        string $message,
        string $redirectTo,
        array $parameters = [],
        int $jsonStatus = 200,
    ): Response;
}
