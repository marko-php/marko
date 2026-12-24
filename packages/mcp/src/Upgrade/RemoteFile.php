<?php

declare(strict_types=1);

namespace Marko\Mcp\Upgrade;

use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Mcp\Exceptions\UpgradeException;
use StreamException;

class RemoteFile
{
    /** 2 MB, far above the size of the upgrade guide and of the Packagist file */
    private const int MAX_BYTES = 2 * 1024 * 1024;

    private const int TIMEOUT_SECONDS = 15;

    /**
     * @throws UpgradeException
     */
    public function get(
        string $url,
    ): string {
        if (!str_starts_with($url, 'https://')) {
            throw UpgradeException::notHttps($url);
        }

        return $this->fetch($url);
    }

    /**
     * @throws UpgradeException
     */
    protected function fetch(
        string $url,
    ): string {
        $context = StreamContext::throwing();
        stream_context_set_options($context, [
            'http' => [
                'timeout' => self::TIMEOUT_SECONDS,
                'user_agent' => 'marko-mcp',
                'follow_location' => 0,
                // The body of an error comes back too, so the status is read and named below
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        // One byte more than the limit, so that a larger file is refused and not cut
        try {
            // A host that cannot be looked up, or https without openssl, also raises a warning that
            // no stream context stops. It would end up in the output of the MCP server.
            $body = (string) ErrorCapture::run(
                $warning,
                fn (): string|false => file_get_contents($url, context: $context, length: self::MAX_BYTES + 1),
            );
        } catch (StreamException $e) {
            throw UpgradeException::downloadFailed(
                url: $url,
                reason: $this->failureReason($e, $warning),
                previous: $e,
            );
        }

        $headers = http_get_last_response_headers() ?? [];
        $status = explode(' ', $headers[0] ?? '')[1] ?? 'unknown';

        if ($status !== '200') {
            throw UpgradeException::unexpectedStatus(url: $url, status: $status);
        }

        if (strlen($body) > self::MAX_BYTES) {
            throw UpgradeException::fileTooLarge(url: $url, limit: self::MAX_BYTES);
        }

        // PHP returns what it has when a connection breaks or times out, without an error
        $announced = $this->contentLength($headers);

        if (
            $announced !== null
            && strlen($body) !== $announced
        ) {
            throw UpgradeException::incompleteDownload(url: $url, received: strlen($body), announced: $announced);
        }

        return $body;
    }

    /**
     * Some causes, such as a missing openssl extension, are only named by the warning.
     */
    private function failureReason(
        StreamException $exception,
        ?string $warning,
    ): string {
        $reason = StreamContext::reason($exception);
        $detail = str_replace('file_get_contents(): ', '', $warning ?? '');

        return ($detail === '' || str_contains($reason, $detail))
            ? $reason
            : "$reason ($detail)";
    }

    /**
     * @param array<string> $headers
     */
    private function contentLength(
        array $headers,
    ): ?int {
        foreach ($headers as $header) {
            if (preg_match('/\AContent-Length:\s*(\d+)\s*\z/i', $header, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }
}
