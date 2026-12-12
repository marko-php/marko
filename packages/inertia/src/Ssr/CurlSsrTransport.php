<?php

declare(strict_types=1);

namespace Marko\Inertia\Ssr;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

readonly class CurlSsrTransport implements SsrTransportInterface
{
    private const int DEFAULT_TIMEOUT_SECONDS = 5;

    private const int DEFAULT_CONNECT_TIMEOUT_SECONDS = 1;

    private Duration $timeout;

    private Duration $connectTimeout;

    public function __construct(
        ?Duration $timeout = null,
        ?Duration $connectTimeout = null,
    ) {
        $this->timeout = $timeout ?? Duration::fromSeconds(self::DEFAULT_TIMEOUT_SECONDS);
        $this->connectTimeout = $connectTimeout ?? Duration::fromSeconds(self::DEFAULT_CONNECT_TIMEOUT_SECONDS);
    }

    /**
     * @throws InvalidDurationException
     */
    public function post(
        string $url,
        string $body,
    ): ?string {
        if (! function_exists('curl_init')) {
            return null;
        }

        $handle = curl_init($url);

        if ($handle === false) {
            return null;
        }

        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        curl_setopt($handle, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
        curl_setopt_array($handle, $this->timeoutOptions());

        $response = curl_exec($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);

        if (
            $response === false
            || $httpCode !== 200
        ) {
            return null;
        }

        return (string) $response;
    }

    /**
     * Milliseconds that round up keep a sub-millisecond timeout positive: curl reads 0 as "no limit" for the total
     * timeout and as its 300 second default for the connect timeout.
     *
     * @return array<int, int>
     *
     * @throws InvalidDurationException
     */
    protected function timeoutOptions(): array
    {
        return [
            CURLOPT_TIMEOUT_MS => Durations::toMilliseconds($this->timeout),
            CURLOPT_CONNECTTIMEOUT_MS => Durations::toMilliseconds($this->connectTimeout),
        ];
    }
}
