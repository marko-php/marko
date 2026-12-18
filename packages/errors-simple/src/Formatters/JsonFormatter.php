<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple\Formatters;

use JsonException;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Support\JsonEncoder;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;
use Marko\ErrorsSimple\Environment;

/**
 * JSON error body for API clients.
 *
 * Production: `{"message": "Server Error"}` (or an HTTP exception's own
 * client-safe response data). Development: the message, exception class,
 * location and a trimmed trace.
 */
class JsonFormatter implements FormatterInterface
{
    public const string CONTENT_TYPE = 'application/json';

    public const int MAX_TRACE_FRAMES = 20;

    public function __construct(
        private readonly Environment $environment,
    ) {}

    /**
     * @throws JsonException
     */
    public function format(
        ErrorReport $report,
    ): string {
        $data = $this->environment->isProduction()
            ? $this->productionData($report)
            : $this->developmentData($report);

        try {
            return $this->encode($data);
        } catch (JsonException $exception) {
            $this->logUnencodable($report, $exception);

            $message = $data['message'] ?? null;

            return $this->encode(['message' => is_string($message) ? $message : 'Error']);
        }
    }

    private function logUnencodable(
        ErrorReport $report,
        JsonException $failure,
    ): void {
        $line = 'The response data of ' . $report->throwable::class . ' could not be written as JSON: ' . $failure->getMessage();

        if ($failure instanceof DetailedExceptionInterface) {
            $line .= '. Context: ' . $failure->getContext() . '. Suggestion: ' . $failure->getSuggestion();
        }

        error_log($line);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws JsonException
     */
    private function encode(
        array $data,
    ): string {
        return JsonEncoder::encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function productionData(
        ErrorReport $report,
    ): array {
        if ($report->throwable instanceof HttpExceptionInterface) {
            return ['message' => 'Error', ...$report->throwable->getResponseData()];
        }

        return ['message' => 'Server Error'];
    }

    /**
     * @return array<string, mixed>
     */
    private function developmentData(
        ErrorReport $report,
    ): array {
        $trace = array_map(
            static function (array $frame): string {
                $location = isset($frame['file']) ? $frame['file'] . ':' . ($frame['line'] ?? 0) : '[internal]';
                $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');

                return "$location $call()";
            },
            array_slice($report->trace, 0, self::MAX_TRACE_FRAMES),
        );

        return [
            'message' => $report->message,
            'exception' => $report->throwable::class,
            'file' => $report->file,
            'line' => $report->line,
            'trace' => $trace,
        ];
    }
}
