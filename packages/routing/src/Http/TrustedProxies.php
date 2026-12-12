<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\TrustedProxyException;
use Marko\Routing\RoutingConfig;

/**
 * Tells what a trusted proxy says about the visitor: address, scheme and host.
 *
 * The proxies (`routing.trusted_proxies`) and the header family (`routing.trusted_proxy_headers`)
 * are parsed once, here, so a wrong entry throws instead of silently never matching. A visitor
 * must never be able to choose the address, scheme or host the app believes, so:
 *
 * - nothing is read unless the connecting peer (`REMOTE_ADDR`) is trusted, and one family of
 *   headers counts at a time;
 * - the address is the right-most hop that is not a trusted proxy, and the walk stops at a hop
 *   that is not an address, never reading past it to a value the visitor may have put there;
 * - the scheme and host are the last value of their header, the one the proxy wrote; with the
 *   `Forwarded` header they come from the same element as the address;
 * - a value that is not usable is ignored, never an error, so no header can make a request throw.
 */
readonly class TrustedProxies
{
    /**
     * Every server variable that carries a forwarded header, of either family.
     */
    public const array FORWARDED_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_FORWARDED',
    ];

    private const string WILDCARD = '*';

    /**
     * A host name, an IPv4 address or a bracketed IPv6 address, with an optional port of one to
     * five digits. `D` keeps a trailing newline from passing.
     */
    private const string HOST_PATTERN = '/^(?:\[(?<ipv6>[0-9A-Fa-f:.]+)\]|[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?)'
        . '(?::[0-9]{1,5})?$/D';

    /**
     * Whether `*` is in the list: every peer that connects directly is trusted.
     */
    private bool $trustsAnyPeer;

    /**
     * The listed proxies. They are trusted as peers, and skipped as hops of the chain.
     *
     * @var list<array{network: string, prefixLength: int}>
     */
    private array $ranges;

    private ForwardedHeaders $headers;

    /**
     * @throws ConfigNotFoundException|TrustedProxyException
     */
    public function __construct(
        RoutingConfig $routingConfig,
    ) {
        [$this->trustsAnyPeer, $this->ranges] = self::parseProxies($routingConfig->trustedProxies());

        $headers = $routingConfig->trustedProxyHeaders();
        $this->headers = ForwardedHeaders::tryFrom($headers)
            ?? throw TrustedProxyException::invalidHeaders($headers);
    }

    /**
     * What the proxy says about the visitor, from the server variables of one request.
     *
     * Null when no proxy is configured or the peer is not trusted. A trusted peer always gives an
     * origin, also when every part of it is null. Only `REMOTE_ADDR` and
     * {@see self::FORWARDED_HEADERS} are read, and a value that is not a string counts as absent.
     *
     * @param array<string, mixed> $server
     */
    public function resolve(
        array $server,
    ): ?ForwardedOrigin {
        $peer = $server['REMOTE_ADDR'] ?? null;

        if (
            !is_string($peer)
            || !$this->trusts($peer)
        ) {
            return null;
        }

        return match ($this->headers) {
            ForwardedHeaders::XForwarded => new ForwardedOrigin(
                ip: $this->visitorAddress(self::value($server, 'HTTP_X_FORWARDED_FOR')),
                scheme: self::validScheme(self::lastValue(self::value($server, 'HTTP_X_FORWARDED_PROTO'))),
                host: self::validHost(self::lastValue(self::value($server, 'HTTP_X_FORWARDED_HOST'))),
            ),
            ForwardedHeaders::Forwarded => $this->fromForwarded(self::value($server, 'HTTP_FORWARDED')),
        };
    }

    /**
     * Walk the elements of a `Forwarded` header from the right, skipping the listed proxies. The
     * first other element is the visitor's, and its address, scheme and host all count: the proxy
     * that saw the visitor wrote them together. The walk stops at an element without a usable
     * address (its scheme and host still count, a trusted proxy wrote them) and at a broken one
     * (nothing counts). When every element is a proxy, the address is null and the scheme and host
     * are the right-most element's.
     */
    private function fromForwarded(
        ?string $header,
    ): ForwardedOrigin {
        $rightMost = null;

        foreach (ForwardedElements::fromRight($header ?? '') as $parameters) {
            if ($parameters === null) {
                return new ForwardedOrigin();
            }

            $rightMost ??= $parameters;
            $ip = self::hopAddress($parameters['for'] ?? '');

            if (
                $ip === null
                || !$this->isListed($ip)
            ) {
                return self::forwardedOrigin($ip, $parameters);
            }
        }

        return self::forwardedOrigin(null, $rightMost ?? []);
    }

    /**
     * @param array<string, string> $parameters
     */
    private static function forwardedOrigin(
        ?string $ip,
        array $parameters,
    ): ForwardedOrigin {
        return new ForwardedOrigin(
            ip: $ip,
            scheme: self::validScheme($parameters['proto'] ?? null),
            host: self::validHost($parameters['host'] ?? null),
        );
    }

    /**
     * @param array<mixed> $entries
     * @return array{bool, list<array{network: string, prefixLength: int}>}
     * @throws TrustedProxyException
     */
    private static function parseProxies(
        array $entries,
    ): array {
        $trustsAnyPeer = false;
        $ranges = [];

        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                throw TrustedProxyException::invalidEntry(get_debug_type($entry));
            }

            if (trim($entry) === self::WILDCARD) {
                $trustsAnyPeer = true;

                continue;
            }

            $ranges[] = self::parseRange($entry);
        }

        return [$trustsAnyPeer, $ranges];
    }

    /**
     * An address, exact or with a prefix length. A prefix length of 0 trusts every address, so it
     * throws: `*` is the way to trust every peer.
     *
     * @return array{network: string, prefixLength: int}
     * @throws TrustedProxyException
     */
    private static function parseRange(
        string $entry,
    ): array {
        $address = $entry;
        $prefixLength = null;

        if (str_contains($entry, '/')) {
            [$address, $prefix] = explode('/', $entry, 2);

            if (!ctype_digit($prefix)) {
                throw TrustedProxyException::invalidEntry($entry);
            }

            $prefixLength = (int) $prefix;
        }

        $network = IpAddress::pack(trim($address));

        if ($network === null) {
            throw TrustedProxyException::invalidEntry($entry);
        }

        $maxPrefixLength = strlen($network) * 8;

        // An IPv4-mapped network (::ffff:10.0.0.0/104) packs as IPv4, so its prefix length
        // shifts down by the 96 bits of the mapping prefix.
        if (
            $prefixLength !== null
            && $maxPrefixLength === 32
            && str_contains($address, ':')
        ) {
            $prefixLength -= 96;
        }

        $prefixLength ??= $maxPrefixLength;

        if (
            $prefixLength < 1
            || $prefixLength > $maxPrefixLength
        ) {
            throw TrustedProxyException::invalidEntry($entry);
        }

        return ['network' => $network, 'prefixLength' => $prefixLength];
    }

    /**
     * Whether the peer that connected is a proxy whose headers count.
     */
    private function trusts(
        string $peer,
    ): bool {
        return $peer !== ''
            && (
                $this->trustsAnyPeer
                || $this->isListed($peer)
            );
    }

    /**
     * Whether the address is one of the listed proxies. `*` is not a list entry: it never skips a hop.
     */
    private function isListed(
        string $ip,
    ): bool {
        $packed = IpAddress::pack($ip);

        if ($packed === null) {
            return false;
        }

        return array_any(
            $this->ranges,
            fn (array $range): bool => IpAddress::inRange($packed, $range['network'], $range['prefixLength']),
        );
    }

    /**
     * Walk the chain from right to left, skipping the listed proxies, and return the first other
     * hop: the visitor. Null when every hop is a proxy, or at a hop that is not an address.
     */
    private function visitorAddress(
        ?string $chain,
    ): ?string {
        if ($chain === null) {
            return null;
        }

        foreach (array_reverse(explode(',', $chain)) as $entry) {
            $hop = self::hopAddress($entry);

            if ($hop === null) {
                return null;
            }

            if (!$this->isListed($hop)) {
                return $hop;
            }
        }

        return null;
    }

    /**
     * The address a hop names, without padding or port. Null when it is not an IP address.
     */
    private static function hopAddress(
        string $entry,
    ): ?string {
        $hop = self::withoutPort(self::trimWhitespace($entry));

        return IpAddress::pack($hop) === null ? null : $hop;
    }

    /**
     * Strip the port a proxy may append to a hop: `[ipv6]:port`, `[ipv6]` or `ipv4:port`.
     * Anything else is returned unchanged.
     */
    private static function withoutPort(
        string $hop,
    ): string {
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $hop, $matches) === 1) {
            return $matches[1];
        }

        if (
            substr_count($hop, ':') === 1
            && preg_match('/^([^:]+):\d+$/', $hop, $matches) === 1
            && filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ) {
            return $matches[1];
        }

        return $hop;
    }

    /**
     * `http` or `https`, lowercased; null for anything else.
     */
    private static function validScheme(
        ?string $value,
    ): ?string {
        $scheme = strtolower(self::trimWhitespace($value ?? ''));

        return in_array($scheme, ['http', 'https'], true) ? $scheme : null;
    }

    /**
     * A host name, an IPv4 address or a bracketed IPv6 address with an optional port, as sent;
     * null for anything else.
     */
    private static function validHost(
        ?string $value,
    ): ?string {
        $host = self::trimWhitespace($value ?? '');

        if (preg_match(self::HOST_PATTERN, $host, $matches) !== 1) {
            return null;
        }

        if (
            ($matches['ipv6'] ?? '') !== ''
            && filter_var($matches['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
        ) {
            return null;
        }

        return $host;
    }

    /**
     * The last value of a comma-separated header: the one the proxy wrote. The first ones may
     * come from the visitor.
     */
    private static function lastValue(
        ?string $header,
    ): ?string {
        return $header === null ? null : array_last(explode(',', $header));
    }

    /**
     * @param array<string, mixed> $server
     */
    private static function value(
        array $server,
        string $key,
    ): ?string {
        $value = $server[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Trim the spaces and tabs a header value may be padded with, and nothing else: a newline in
     * a value is not whitespace to ignore.
     */
    private static function trimWhitespace(
        string $value,
    ): string {
        return trim($value, " \t");
    }
}
