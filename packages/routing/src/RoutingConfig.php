<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Support\UriReader;
use Marko\Routing\Exceptions\FileResponseException;
use Marko\Routing\Exceptions\InvalidBaseUrlException;
use Marko\Routing\Http\FileOffload;

readonly class RoutingConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * Base URL for absolute URLs; empty when none is configured.
     *
     * @throws ConfigNotFoundException|InvalidBaseUrlException
     */
    public function url(): string
    {
        $url = $this->config->getString('routing.url');

        if ($url === '') {
            return $url;
        }

        $uri = UriReader::read($url);

        if (
            $uri === null
            || !in_array($uri->getScheme(), ['http', 'https'], true)
            || ($uri->getRawHost() ?? '') === ''
            || $uri->getRawQuery() !== null
            || $uri->getRawFragment() !== null
        ) {
            throw InvalidBaseUrlException::forUrl($url);
        }

        return $url;
    }

    /**
     * Key that signs URLs (`routing.signing.key`); empty when none is configured.
     *
     * @throws ConfigNotFoundException
     */
    public function signingKey(): string
    {
        return $this->config->getString('routing.signing.key');
    }

    /**
     * Retired signing keys that still validate links signed before a rotation.
     *
     * @return array<mixed>
     * @throws ConfigNotFoundException
     */
    public function signingPreviousKeys(): array
    {
        return $this->config->getArray('routing.signing.previous_keys');
    }

    /**
     * Query parameters left out of the signature, e.g. tracking parameters added by email clients.
     *
     * @return list<string>
     * @throws ConfigNotFoundException
     */
    public function signingIgnoredParameters(): array
    {
        return array_values(array_map(strval(...), $this->config->getArray('routing.signing.ignored_parameters')));
    }

    /**
     * The configured file offload, or null when routing.file_offload.header is empty.
     *
     * @throws ConfigNotFoundException|FileResponseException
     */
    public function fileOffload(): ?FileOffload
    {
        $header = $this->config->getString('routing.file_offload.header');

        if ($header === '') {
            return null;
        }

        /** @var array<string, string> $prefixMap */
        $prefixMap = $this->config->getArray('routing.file_offload.prefix_map');

        return new FileOffload(header: $header, prefixMap: $prefixMap);
    }

    /**
     * The reporter classes called for every unexpected exception, by name, in order.
     *
     * Empty when the key is missing: marko/routing ships no default for it on purpose. An empty
     * default would wipe the entries of a package whose config file is merged before this one.
     *
     * @return array<mixed>
     * @throws ConfigNotFoundException
     */
    public function errorReporters(): array
    {
        if (!$this->config->has('routing.error_reporters')) {
            return [];
        }

        return $this->config->getArray('routing.error_reporters');
    }

    /**
     * The proxies whose forwarded headers are believed: addresses, ranges and `*`.
     *
     * Empty when the key is missing. This is a deliberate exception to "no fallbacks": the router
     * also runs in an app that does not load the routing module, so its config file is not there
     * and the app has no proxies.
     *
     * @return array<mixed>
     * @throws ConfigNotFoundException
     */
    public function trustedProxies(): array
    {
        if (!$this->config->has('routing.trusted_proxies')) {
            return [];
        }

        return $this->config->getArray('routing.trusted_proxies');
    }

    /**
     * The header family that counts behind a proxy: `x-forwarded` or `forwarded`.
     *
     * `x-forwarded` when the key is missing, for the reason given at {@see trustedProxies()}.
     *
     * @throws ConfigNotFoundException
     */
    public function trustedProxyHeaders(): string
    {
        if (!$this->config->has('routing.trusted_proxy_headers')) {
            return 'x-forwarded';
        }

        return $this->config->getString('routing.trusted_proxy_headers');
    }
}
