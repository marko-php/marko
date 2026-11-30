<?php

declare(strict_types=1);

namespace Marko\Debugbar\Collectors;

use Marko\Debugbar\Support\Redactor;

class ResponseCollector
{
    public function __construct(
        private readonly Redactor $redactor = new Redactor(),
    ) {}

    /**
     * @param list<string>|null $headers Raw header lines; defaults to headers_list()
     * @return array<string, mixed>
     */
    public function collect(
        string $body,
        ?array $headers = null,
        bool $withPreview = false,
    ): array {
        $headers = array_map($this->redactor->headerLine(...), $headers ?? headers_list());
        $statusCode = http_response_code();
        $bodyType = $this->bodyType($body);

        $collected = [
            'label' => 'Response',
            'badge' => $bodyType,
            'status' => is_int($statusCode) ? $statusCode : null,
            'body_type' => $bodyType,
            'body_size' => strlen($body),
            'headers' => $headers,
        ];

        if (
            $withPreview
            && $bodyType === 'html'
        ) {
            $collected['preview'] = $this->preview($body);
        }

        return $collected;
    }

    private function bodyType(
        string $body,
    ): string {
        $trimmed = ltrim($body);

        if ($trimmed === '') {
            return 'empty';
        }

        if (
            str_starts_with($trimmed, '{')
            || str_starts_with($trimmed, '[')
        ) {
            return 'json';
        }

        if (
            stripos($body, '<html') !== false
            || stripos($body, '<body') !== false
            || stripos(
                $body,
                '<!doctype html',
            ) !== false
        ) {
            return 'html';
        }

        return 'text';
    }

    private function preview(
        string $body,
    ): string {
        $body = trim($body);

        if (strlen($body) <= 4000) {
            return $body;
        }

        return substr($body, 0, 4000)."\n...";
    }
}
