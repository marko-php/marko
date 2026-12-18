<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use JsonException;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Turns an HttpExceptionInterface into a Response.
 *
 * Renders JSON when the client asks for it ({@see Request::wantsJson()}), and
 * a minimal HTML page otherwise. Only the exception's
 * getResponseData() is shown — never its message or trace — in every
 * environment.
 *
 * Before rendering it asks the #[HttpExceptionResponder] classes in priority
 * order; the first one that returns a Response handles the exception (for
 * example marko/forms redirecting a failed HTML form back). With no
 * responders, or when every responder passes, the default rendering runs.
 *
 * Replace it with a #[Preference] to render branded pages; override
 * renderHtml() or renderJson() to change one format only.
 */
class ExceptionRenderer
{
    public function __construct(
        private readonly ?HttpExceptionResponderRegistry $responders = null,
    ) {}

    /**
     * @throws JsonException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function render(
        HttpExceptionInterface $exception,
        Request $request,
    ): Response {
        $response = $this->responders?->respond($exception, $request);

        if ($response !== null) {
            return $response;
        }

        $statusCode = $exception->getStatusCode();
        $data = $exception->getResponseData();
        $message = $data['message'] ?? null;
        $data = [
            'message' => (is_string($message) && $message !== '')
                ? $message
                : HttpStatus::reasonPhrase($statusCode),
            ...$data,
        ];

        if ($request->wantsJson()) {
            try {
                $response = $this->renderJson($statusCode, $data);
            } catch (JsonException $failure) {
                $this->logUnencodable($exception, $failure);
                $response = $this->renderJson(
                    $statusCode,
                    ['message' => $this->encodableMessage($data['message'], $statusCode)],
                );
            }
        } else {
            $response = $this->renderHtml($statusCode, $data);
        }

        return $response->withHeaders($exception->getHeaders());
    }

    /**
     * @param array<string, mixed> $data Always contains a string `message`
     * @throws JsonException
     */
    protected function renderJson(
        int $statusCode,
        array $data,
    ): Response {
        return Response::json($data, $statusCode);
    }

    /**
     * @param array<string, mixed> $data Always contains a string `message`
     */
    protected function renderHtml(
        int $statusCode,
        array $data,
    ): Response {
        $title = $this->escape($statusCode . ' ' . HttpStatus::reasonPhrase($statusCode));
        $message = $this->escape((string) $data['message']);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$title</title>
<style>body{font-family:system-ui,sans-serif;margin:0;padding:15vh 24px;text-align:center;color:#222;background:#fafafa}h1{font-size:1.5rem;margin:0 0 .5rem}p{margin:0;color:#555}</style>
</head>
<body>
<h1>$title</h1>
<p>$message</p>
</body>
</html>
HTML;

        return Response::html($html, $statusCode);
    }

    private function logUnencodable(
        HttpExceptionInterface $exception,
        JsonException $failure,
    ): void {
        $line = 'The response data of ' . $exception::class . ' could not be written as JSON: ' . $failure->getMessage();

        if ($failure instanceof DetailedExceptionInterface) {
            $line .= '. Context: ' . $failure->getContext() . '. Suggestion: ' . $failure->getSuggestion();
        }

        error_log($line);
    }

    private function encodableMessage(
        mixed $message,
        int $statusCode,
    ): string {
        return (is_string($message) && $message !== '' && preg_match('//u', $message) === 1)
            ? $message
            : HttpStatus::reasonPhrase($statusCode);
    }

    private function escape(
        string $value,
    ): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
