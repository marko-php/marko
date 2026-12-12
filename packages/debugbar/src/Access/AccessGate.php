<?php

declare(strict_types=1);

namespace Marko\Debugbar\Access;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Environment\AppEnvironment;
use Marko\Debugbar\Exceptions\DebugbarConfigException;
use Marko\Routing\Exceptions\TrustedProxyException;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\RoutingConfig;

/**
 * Decides whether the debugbar may run at all, and whether the current client may see it.
 *
 * Both the injected toolbar and the /_debugbar profiler routes go through this gate, so the
 * production hard-stop and the IP allowlist apply to every surface that exposes captured data.
 */
class AccessGate
{
    /** @var list<string> */
    private const array DEFAULT_ALLOWED_IPS = ['127.0.0.1', '::1'];

    /** @var list<string> */
    private const array FORWARDING_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'HTTP_X_REAL_IP',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_VIA',
    ];

    /**
     * Headers that do not mark a request as proxied by themselves, but that a trusted proxy may
     * send without an address.
     *
     * @var list<string>
     */
    private const array SCHEME_AND_HOST_HEADERS = [
        'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_FORWARDED_HOST',
    ];

    /** @var list<string> */
    private const array DEFAULT_ALLOWED_HOSTS = ['*.localhost'];

    /** @var list<string> */
    private const array BUILT_IN_ALLOWED_HOSTS = ['localhost'];

    /** Packed form of `::1`. */
    private const string IPV6_LOOPBACK = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\x01";

    /** Packed first 12 bytes of an IPv4-mapped IPv6 address (`::ffff:a.b.c.d`). */
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private readonly TrustedProxies $trustedProxies;

    /**
     * @throws ConfigNotFoundException|TrustedProxyException
     */
    public function __construct(
        private readonly ConfigRepositoryInterface $config,
        private readonly AppEnvironment $environment = new AppEnvironment(),
        ?TrustedProxies $trustedProxies = null,
    ) {
        $this->trustedProxies = $trustedProxies ?? new TrustedProxies(new RoutingConfig($config));
    }

    /**
     * True when `debugbar.enabled` is on and the app is not running in production,
     * unless production has been explicitly allowed with `debugbar.allow_production`.
     */
    public function enabled(): bool
    {
        if (! $this->configBool('debugbar.enabled', false)) {
            return false;
        }

        if (
            $this->environment->isProduction()
            && ! $this->configBool('debugbar.allow_production', false)
        ) {
            return false;
        }

        return true;
    }

    /**
     * True when the client described by $server may see captured debug data.
     *
     * A missing REMOTE_ADDR denies. Forwarding headers from a peer that is not a trusted proxy
     * (`routing.trusted_proxies`) deny, because a same-host reverse proxy makes every visitor look
     * like loopback. Behind a trusted proxy the visitor's address is checked against the allowlist
     * instead of the proxy's own address, and a request without a usable visitor address denies,
     * also when the proxy sent only a scheme or a host. It never falls back to REMOTE_ADDR.
     *
     * @param array<mixed> $server
     *
     * @throws DebugbarConfigException
     */
    public function clientAllowed(
        array $server,
    ): bool {
        if ($this->configBool('debugbar.route.open', false)) {
            return true;
        }

        $remoteAddress = $server['REMOTE_ADDR'] ?? null;

        if (
            ! is_string($remoteAddress)
            || filter_var($remoteAddress, FILTER_VALIDATE_IP) === false
        ) {
            return false;
        }

        $client = $remoteAddress;

        if ($this->hasForwardingHeaders($server)) {
            $client = $this->trustedProxies->resolve($server)?->ip;

            if ($client === null) {
                return false;
            }
        } elseif (
            $this->hasSchemeOrHostHeader($server)
            && $this->trustedProxies->resolve($server) !== null
        ) {
            return false;
        }

        if (
            ! $this->matches(
                $client,
                $this->configList('debugbar.route.allowed_ips', self::DEFAULT_ALLOWED_IPS),
            )
        ) {
            return false;
        }

        return ! $this->isLoopback($client)
            || $this->hostAllowed($server);
    }

    /**
     * A loopback client is only trusted when the browser addressed a loopback name, which stops
     * DNS rebinding: a rebound hostname still sends its own name in the Host header.
     *
     * @param array<mixed> $server
     *
     * @throws DebugbarConfigException
     */
    private function hostAllowed(
        array $server,
    ): bool {
        $exactHosts = [];
        $wildcardSuffixes = [];

        foreach ($this->configList('debugbar.route.allowed_hosts', self::DEFAULT_ALLOWED_HOSTS) as $allowed) {
            if (str_contains($allowed, '*')) {
                $wildcardSuffixes[] = $this->wildcardSuffix($allowed);
            } else {
                $exactHosts[] = $this->parseHost($allowed) ?? '';
            }
        }

        $host = $this->parseHost($server['HTTP_HOST'] ?? null);

        if ($host === null) {
            return false;
        }

        return in_array($host, self::BUILT_IN_ALLOWED_HOSTS, true)
            || in_array($host, $exactHosts, true)
            || $this->matchesWildcardSuffix($host, $wildcardSuffixes)
            || (
                filter_var($host, FILTER_VALIDATE_IP) !== false
                && $this->isLoopback($host)
            );
    }

    /**
     * Return the `.domain` part of a `*.domain` entry, or throw when the wildcard is anything else.
     *
     * @throws DebugbarConfigException
     */
    private function wildcardSuffix(
        string $entry,
    ): string {
        $normalized = strtolower(trim($entry));

        if (preg_match('/^\*(\.[a-z0-9_-]+)+$/', $normalized) !== 1) {
            throw DebugbarConfigException::malformedWildcardHost($entry);
        }

        return substr($normalized, 1);
    }

    /**
     * @param list<string> $suffixes
     */
    private function matchesWildcardSuffix(
        string $host,
        array $suffixes,
    ): bool {
        return array_any(
            $suffixes,
            fn (string $suffix): bool => preg_match(
                '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*' . preg_quote($suffix, '/') . '$/',
                $host,
            ) === 1,
        );
    }

    /**
     * Lowercase the Host header, strip the port (before the trailing dot, because browsers send
     * `localhost.:8000`) and one trailing dot. Returns null for a missing or malformed value.
     */
    private function parseHost(
        mixed $value,
    ): ?string {
        if (! is_string($value)) {
            return null;
        }

        $host = strtolower(trim($value));

        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');

            if (
                $end === false
                || preg_match('/^(:\d*)?$/', substr($host, $end + 1)) !== 1
            ) {
                return null;
            }

            $host = substr($host, 1, $end - 1);
        } elseif (substr_count($host, ':') === 1) {
            $host = explode(':', $host)[0];
        }

        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        return $host === '' ? null : $host;
    }

    private function isLoopback(
        string $ip,
    ): bool {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return $packed[0] === "\x7f";
        }

        return $packed === self::IPV6_LOOPBACK
            || (
                str_starts_with($packed, self::IPV4_MAPPED_PREFIX)
                && $packed[12] === "\x7f"
            );
    }

    /**
     * @param array<mixed> $server
     */
    private function hasSchemeOrHostHeader(
        array $server,
    ): bool {
        return array_any(
            self::SCHEME_AND_HOST_HEADERS,
            fn (string $header): bool => array_key_exists($header, $server),
        );
    }

    /**
     * @param array<mixed> $server
     */
    private function hasForwardingHeaders(
        array $server,
    ): bool {
        return array_any(
            self::FORWARDING_HEADERS,
            fn (string $header): bool => array_key_exists($header, $server),
        );
    }

    /**
     * @param list<string> $addresses
     */
    private function matches(
        string $ip,
        array $addresses,
    ): bool {
        $normalized = $this->normalize($ip);

        return array_any($addresses, fn (string $address): bool => $this->normalize($address) === $normalized);
    }

    private function normalize(
        string $ip,
    ): string {
        $ip = strtolower(trim($ip));
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        if ($packed === false) {
            return $ip;
        }

        $normalized = inet_ntop($packed);

        return $normalized === false ? $ip : $normalized;
    }

    private function configBool(
        string $key,
        bool $default,
    ): bool {
        if (! $this->config->has($key)) {
            return $default;
        }

        $value = $this->config->get($key);

        if (is_bool($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            $normalized = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

            return $normalized ?? (bool) $value;
        }

        return $default;
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    private function configList(
        string $key,
        array $default,
    ): array {
        if (! $this->config->has($key)) {
            return $default;
        }

        $value = $this->config->get($key);

        if (! is_array($value)) {
            return $default;
        }

        return array_values(array_map('strval', array_filter($value, 'is_scalar')));
    }
}
