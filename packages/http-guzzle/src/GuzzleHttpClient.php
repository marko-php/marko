<?php

declare(strict_types=1);

namespace Marko\Http\Guzzle;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\InvalidArgumentException as GuzzleInvalidArgumentException;
use GuzzleHttp\Exception\NetworkException as GuzzleNetworkException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Exception\ResponseException as GuzzleResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException as GuzzleResponseTimeoutException;
use GuzzleHttp\Exception\TransferException as GuzzleTransferException;
use JsonException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Support\JsonEncoder;
use Marko\Core\Support\UriReader;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\Exceptions\ConnectionException;
use Marko\Http\Exceptions\HttpException;
use Marko\Http\Exceptions\InvalidRequestOptionException;
use Marko\Http\Exceptions\ResponseTooLargeException;
use Marko\Http\HttpResponse;
use Marko\Http\RequestOptions;
use RuntimeException;
use Throwable;
use Uri\Rfc3986\UriHostType;
use Uri\WhatWg\Url as WhatWgUrl;
use Uri\WhatWg\UrlHostType;

class GuzzleHttpClient implements HttpClientInterface
{
    /**
     * Driver-specific escape hatch: an array merged verbatim into the Guzzle
     * request options. Not portable across HttpClientInterface drivers.
     */
    public const string GUZZLE_OPTIONS = 'guzzle';

    private const string PINNABLE_NAME_PATTERN = '/\A(?!-)[a-z0-9_-]+(?:\.(?!-)[a-z0-9_-]+)*\.?\z/i';

    /**
     * Matches absolute URLs in an exception message, capturing the scheme,
     * the optional userinfo, the host and path, and the optional query and
     * fragment, so the secrets in userinfo and the query can be redacted.
     */
    private const string URL_PATTERN = '~\b([a-z][a-z0-9+.\-]*://)([^\s/?#@`\'"<>]*@)?([^\s?#`\'"<>]*)([?#][^\s`\'"<>]*)?~i';

    private ?GuzzleClientInterface $client = null;

    public function __construct(
        private readonly ConfigRepositoryInterface $config,
    ) {}

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function request(
        string $method,
        string $url,
        array $options = [],
    ): HttpResponse {
        $sink = isset($options[RequestOptions::MAX_RESPONSE_BYTES])
            ? new SizeLimitedSink((int) $options[RequestOptions::MAX_RESPONSE_BYTES])
            : null;

        try {
            $guzzleOptions = $this->buildOptions($url, $options, $sink);
            $response = $this->client()->request(strtoupper($method), $url, $guzzleOptions);
            $sink?->throwIfExceeded($response->getStatusCode());

            return $this->toHttpResponse(
                $response->getStatusCode(),
                (string) $response->getBody(),
                $response->getHeaders(),
            );
        } catch (GuzzleNetworkException $e) {
            throw new ConnectionException($this->redactUrls($e->getMessage()), previous: $e);
        } catch (GuzzleResponseTimeoutException $e) {
            $sink?->throwIfExceeded($e->getResponse()->getStatusCode());

            throw new ConnectionException($this->redactUrls($e->getMessage()), previous: $e);
        } catch (GuzzleRequestException $e) {
            if ($e->getPrevious() instanceof ResponseTooLargeException) {
                throw $e->getPrevious();
            }

            $response = $e instanceof GuzzleResponseException
                ? $e->getResponse()
                : null;
            $sink?->throwIfExceeded($response?->getStatusCode());

            $httpResponse = $response !== null
                ? $this->toHttpResponse(
                    $response->getStatusCode(),
                    (string) $response->getBody(),
                    $response->getHeaders(),
                )
                : null;

            throw new HttpException($this->redactUrls($e->getMessage()), $httpResponse, previous: $e);
        } catch (GuzzleTransferException $e) {
            throw new HttpException($this->redactUrls($e->getMessage()), previous: $e);
        } catch (GuzzleInvalidArgumentException $e) {
            throw $this->rejectedOption($e->getMessage(), $e);
        } finally {
            $sink?->close();
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function get(
        string $url,
        array $options = [],
    ): HttpResponse {
        return $this->request('GET', $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function post(
        string $url,
        array $options = [],
    ): HttpResponse {
        return $this->request('POST', $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function put(
        string $url,
        array $options = [],
    ): HttpResponse {
        return $this->request('PUT', $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function patch(
        string $url,
        array $options = [],
    ): HttpResponse {
        return $this->request('PATCH', $url, $options);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws HttpException|ConnectionException|InvalidRequestOptionException|ResponseTooLargeException|RuntimeException|ConfigException
     */
    public function delete(
        string $url,
        array $options = [],
    ): HttpResponse {
        return $this->request('DELETE', $url, $options);
    }

    private function rejectedOption(
        string $message,
        Throwable $previous,
    ): InvalidRequestOptionException {
        return new InvalidRequestOptionException(
            message: $this->redactUrls($message),
            context: 'Guzzle rejected a request option value before sending the request',
            suggestion: 'Check the option types documented on RequestOptions',
            previous: $previous,
        );
    }

    protected function createClient(): GuzzleClientInterface
    {
        return new Client();
    }

    private function client(): GuzzleClientInterface
    {
        return $this->client ??= $this->createClient();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     *
     * @throws InvalidRequestOptionException|ConfigException
     */
    private function buildOptions(
        string $url,
        array $options,
        ?SizeLimitedSink $sink,
    ): array {
        RequestOptions::validate($options, [self::GUZZLE_OPTIONS]);

        $escapeHatch = $options[self::GUZZLE_OPTIONS] ?? [];

        if (!is_array($escapeHatch)) {
            throw InvalidRequestOptionException::invalidType(
                key: self::GUZZLE_OPTIONS,
                expected: 'array',
                value: $escapeHatch,
            );
        }

        unset($options[self::GUZZLE_OPTIONS]);

        if ($sink !== null) {
            $this->assertEscapeHatchKeepsLimit($escapeHatch);
        }

        $guzzleOptions = $options;
        unset($guzzleOptions[RequestOptions::RESOLVE_TO], $guzzleOptions[RequestOptions::MAX_RESPONSE_BYTES]);

        if (isset($options[RequestOptions::RESOLVE_TO])) {
            $guzzleOptions['curl'] = $this->pinnedCurlOptions(
                $url,
                (string) $options[RequestOptions::RESOLVE_TO],
                $escapeHatch,
            );
            unset($escapeHatch['curl']);
            // An empty proxy keeps Guzzle and cURL from using a proxy set in the environment (HTTP_PROXY...).
            $guzzleOptions[RequestOptions::PROXY] = '';
        }

        if ($sink !== null) {
            $guzzleOptions['sink'] = $sink->stream();
            // Guzzle hands this callback its PSR-7 response; it is used duck-typed to keep PSR-7 out of this package.
            $guzzleOptions['on_headers'] = static function (object $response) use ($sink): void {
                $sink->reset();
                $declared = (int) $response->getHeaderLine('Content-Length');

                if ($declared > $sink->maxBytes) {
                    throw ResponseTooLargeException::exceeded($sink->maxBytes, $response->getStatusCode(), $declared);
                }
            };
        }

        if (array_key_exists(RequestOptions::JSON, $options)) {
            try {
                $guzzleOptions[RequestOptions::JSON] = JsonEncoder::normalize($options[RequestOptions::JSON]);
            } catch (JsonException $e) {
                throw $this->rejectedOption('json_encode error: ' . $e->getMessage(), $e);
            }
        }

        $guzzleOptions[RequestOptions::HTTP_ERRORS] = RequestOptions::throwsOnHttpError($options);
        $guzzleOptions[RequestOptions::TIMEOUT] ??= $this->timeoutFromConfig('timeout');
        $guzzleOptions[RequestOptions::CONNECT_TIMEOUT] ??= $this->timeoutFromConfig('connect_timeout');

        $bearerToken = RequestOptions::bearerToken($options);

        if ($bearerToken !== null) {
            unset($guzzleOptions[RequestOptions::AUTH]);
            $headers = $options[RequestOptions::HEADERS] ?? [];
            $headers['Authorization'] = "Bearer $bearerToken";
            $guzzleOptions[RequestOptions::HEADERS] = $headers;
        }

        if (is_int($options[RequestOptions::ALLOW_REDIRECTS] ?? null)) {
            $guzzleOptions[RequestOptions::ALLOW_REDIRECTS] = ['max' => $options[RequestOptions::ALLOW_REDIRECTS]];
        }

        return array_replace($guzzleOptions, $escapeHatch);
    }

    /**
     * The escape hatch is merged over the portable options, so it could silently switch the
     * response limit off. Each option that replaces the limiting sink, the header check or
     * the decoding is rejected instead.
     *
     * @param array<mixed> $escapeHatch
     *
     * @throws InvalidRequestOptionException
     */
    private function assertEscapeHatchKeepsLimit(
        array $escapeHatch,
    ): void {
        $option = RequestOptions::MAX_RESPONSE_BYTES;
        $bypasses = [
            'sink' => 'It replaces the sink that counts the response bytes.',
            'on_headers' => 'It replaces the check of the declared Content-Length.',
            RequestOptions::DECODE_CONTENT => "Set the portable '" . RequestOptions::DECODE_CONTENT . "' option instead.",
        ];

        foreach ($bypasses as $key => $reason) {
            if (array_key_exists($key, $escapeHatch)) {
                throw InvalidRequestOptionException::conflictingOptions(
                    key: $option,
                    otherKey: self::GUZZLE_OPTIONS . ".$key",
                    reason: $reason,
                );
            }
        }

        if (!empty($escapeHatch['stream'])) {
            throw InvalidRequestOptionException::conflictingOptions(
                key: $option,
                otherKey: self::GUZZLE_OPTIONS . '.stream',
                reason: 'A streamed response is read lazily, outside the limiting sink.',
            );
        }

        $curl = $escapeHatch['curl'] ?? [];

        if (!is_array($curl)) {
            return;
        }

        foreach ([CURLOPT_WRITEFUNCTION => 'CURLOPT_WRITEFUNCTION', CURLOPT_HEADERFUNCTION => 'CURLOPT_HEADERFUNCTION'] as $curlOption => $name) {
            if (array_key_exists($curlOption, $curl)) {
                throw InvalidRequestOptionException::conflictingOptions(
                    key: $option,
                    otherKey: self::GUZZLE_OPTIONS . ".curl[$name]",
                    reason: "$name replaces the callback that Guzzle uses to count the response bytes.",
                );
            }
        }
    }

    /**
     * The cURL options that pin the connection to $address: CURLOPT_RESOLVE maps the URL's
     * host and port to the address, so the Host header, TLS SNI and certificate check still
     * use the hostname. CURLOPT_FRESH_CONNECT stops cURL from reusing a pooled connection
     * that was opened to whatever address the host resolved to earlier.
     *
     * Only Guzzle's cURL handlers honour these options; its stream handler would silently
     * ignore them, so anything that routes the request there is rejected.
     *
     * @param array<mixed> $escapeHatch
     *
     * @return array<int, mixed>
     *
     * @throws InvalidRequestOptionException
     */
    private function pinnedCurlOptions(
        string $url,
        string $address,
        array $escapeHatch,
    ): array {
        $option = RequestOptions::RESOLVE_TO;

        if (!extension_loaded('curl')) {
            throw InvalidRequestOptionException::unsupportedByDriver(
                key: $option,
                driver: self::class,
                reason: 'Pinning the connection needs the PHP curl extension; without it Guzzle falls back to its'
                . ' stream handler, which cannot pin a connection to an IP address.',
            );
        }

        if (!empty($escapeHatch['stream'])) {
            throw InvalidRequestOptionException::unsupportedByDriver(
                key: $option,
                driver: self::class . " with the 'stream' Guzzle option",
                reason: 'Guzzle sends streamed requests through its stream handler, which cannot pin a connection'
                . ' to an IP address.',
            );
        }

        if (array_key_exists('proxy', $escapeHatch)) {
            throw InvalidRequestOptionException::conflictingOptions(
                key: $option,
                otherKey: self::GUZZLE_OPTIONS . '.proxy',
                reason: 'A proxy resolves the destination host itself, so the connection cannot be pinned to an IP.',
            );
        }

        if (($escapeHatch[RequestOptions::ALLOW_REDIRECTS] ?? false) !== false) {
            throw InvalidRequestOptionException::pinnedRequestFollowsRedirects();
        }

        $curl = $escapeHatch['curl'] ?? [];

        if (!is_array($curl)) {
            throw InvalidRequestOptionException::invalidType(
                key: self::GUZZLE_OPTIONS . '.curl',
                expected: 'array',
                value: $curl,
            );
        }

        $addressOptions = [
            CURLOPT_RESOLVE => 'CURLOPT_RESOLVE',
            CURLOPT_CONNECT_TO => 'CURLOPT_CONNECT_TO',
            CURLOPT_PROXY => 'CURLOPT_PROXY',
            CURLOPT_NOPROXY => 'CURLOPT_NOPROXY',
        ];

        if (defined('CURLOPT_PRE_PROXY')) {
            $addressOptions[CURLOPT_PRE_PROXY] = 'CURLOPT_PRE_PROXY';
        }

        foreach ($addressOptions as $curlOption => $name) {
            if (array_key_exists($curlOption, $curl)) {
                throw InvalidRequestOptionException::conflictingOptions(
                    key: $option,
                    otherKey: self::GUZZLE_OPTIONS . ".curl[$name]",
                    reason: "$name decides which address cURL connects to, which is what '$option' sets.",
                );
            }
        }

        $uri = UriReader::read($url);
        $scheme = strtolower($uri?->getScheme() ?? '');
        $host = $uri?->getRawHost() ?? '';

        if (
            !in_array($scheme, ['http', 'https'], true)
            || $host === ''
        ) {
            throw InvalidRequestOptionException::unpinnableUrl();
        }

        $hostType = $uri->getHostType();

        if (!$this->curlReadsHostTheSameWay($url, $host, $hostType)) {
            throw InvalidRequestOptionException::unpinnableHost($host);
        }

        $pinned = [CURLOPT_FRESH_CONNECT => true];

        if ($hostType !== UriHostType::RegisteredName) {
            // cURL never resolves an IP literal, so the URL itself must already name the pinned address.
            $literal = trim($host, '[]');

            if (inet_pton($literal) !== inet_pton($address)) {
                throw InvalidRequestOptionException::conflictingOptions(
                    key: $option,
                    otherKey: 'the URL host',
                    reason: "The URL names the IP address $literal, which cURL connects to directly instead of $address.",
                );
            }

            return array_replace($curl, $pinned);
        }

        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $target = str_contains($address, ':') ? "[$address]" : $address;
        $pinned[CURLOPT_RESOLVE] = ["$host:$port:$target"];

        return array_replace($curl, $pinned);
    }

    /**
     * Whether cURL, which reads the URL its own way, ends up with the host the RFC 3986 parser read:
     * a plain DNS name that the WHATWG parser reads as the same domain, or an IP address both agree on.
     * Anything else (a numeric IPv4 notation, a percent-encoded name, a character that CURLOPT_RESOLVE
     * treats specially) would make cURL ignore the pin.
     */
    private function curlReadsHostTheSameWay(
        string $url,
        string $host,
        ?UriHostType $hostType,
    ): bool {
        $whatwg = WhatWgUrl::parse($url);

        return match ($hostType) {
            UriHostType::RegisteredName => preg_match(self::PINNABLE_NAME_PATTERN, $host) === 1
                && $whatwg?->getHostType() === UrlHostType::Domain
                && $whatwg->getAsciiHost() === strtolower($host),
            UriHostType::IpV4 => $whatwg?->getHostType() === UrlHostType::IpV4,
            UriHostType::IpV6 => $whatwg?->getHostType() === UrlHostType::IpV6,
            default => false,
        };
    }

    /**
     * @throws ConfigException
     */
    private function timeoutFromConfig(
        string $name,
    ): float {
        $key = "http-guzzle.$name";
        $seconds = $this->config->getFloat($key);

        if ($seconds < 0) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" must not be negative', $key),
                context: sprintf('Got %s', $seconds),
                suggestion: sprintf(
                    'Set %s to a number of seconds (0 waits forever) in config/http-guzzle.php, or pass "%s" per request.',
                    $key,
                    $name,
                ),
            );
        }

        return $seconds;
    }

    /**
     * Guzzle puts the full request URL in its exception messages, and those
     * messages end up in logs. Strip userinfo and replace the query string so
     * credentials and API keys passed in the URL are not leaked. The original
     * Guzzle exception stays available as the previous exception.
     */
    private function redactUrls(
        string $message,
    ): string {
        return (string) preg_replace_callback(
            self::URL_PATTERN,
            static fn (array $matches): string => $matches[1]
                . ($matches[2] !== '' ? '***@' : '')
                . $matches[3]
                . (str_starts_with($matches[4] ?? '', '?') ? '?…' : ''),
            $message,
        );
    }

    /**
     * headers() gets one string per header (repeated values joined with ", ");
     * headerValues() keeps every value, so Set-Cookie survives intact.
     *
     * @param array<string, array<string>> $rawHeaders
     */
    private function toHttpResponse(
        int $statusCode,
        string $body,
        array $rawHeaders,
    ): HttpResponse {
        $headerValues = [];

        foreach ($rawHeaders as $name => $values) {
            $headerValues[$name] = array_values($values);
        }

        return new HttpResponse(
            $statusCode,
            $body,
            $this->flattenHeaders($headerValues),
            $headerValues,
        );
    }

    /**
     * Repeated header values are joined with ", ". This is lossy for headers
     * such as Set-Cookie whose values may themselves contain commas; use
     * HttpResponse::headerValues() to read each value.
     *
     * @param array<string, array<string>> $headers
     *
     * @return array<string, string>
     */
    private function flattenHeaders(
        array $headers,
    ): array {
        $flat = [];

        foreach ($headers as $name => $values) {
            $flat[$name] = implode(', ', $values);
        }

        return $flat;
    }
}
