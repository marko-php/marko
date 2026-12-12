<?php

declare(strict_types=1);

use Marko\Routing\Exceptions\TrustedProxyException;
use Marko\Routing\Http\ForwardedOrigin;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @param array<mixed> $proxies
 */
function trustedProxiesFor(
    array $proxies,
    string $headers = 'x-forwarded',
): TrustedProxies {
    return new TrustedProxies(new RoutingConfig(new FakeConfigRepository([
        'routing.trusted_proxies' => $proxies,
        'routing.trusted_proxy_headers' => $headers,
    ])));
}

/**
 * The origin for a peer and the forwarded headers it sends.
 *
 * @param array<mixed> $proxies
 * @param array<string, string> $headers server variables such as HTTP_X_FORWARDED_FOR
 */
function trustedOrigin(
    array $proxies,
    string $peer = '10.0.0.1',
    array $headers = [],
): ?ForwardedOrigin {
    return trustedProxiesFor($proxies)->resolve(['REMOTE_ADDR' => $peer, ...$headers]);
}

/**
 * The address a trusted peer's X-Forwarded-For chain gives.
 *
 * @param array<mixed> $proxies
 */
function trustedAddress(
    array $proxies,
    string $chain,
    string $peer = '10.0.0.1',
): ?string {
    return trustedOrigin($proxies, $peer, ['HTTP_X_FORWARDED_FOR' => $chain])?->ip;
}

describe('TrustedProxies address', function (): void {
    it('gives nothing for a peer that is not trusted, whatever headers it sends', function (): void {
        $headers = [
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
            'HTTP_FORWARDED' => 'for=9.9.9.9;proto=https;host=evil.example',
        ];

        expect(trustedOrigin(['10.0.0.1'], '5.5.5.5', $headers))->toBeNull()
            ->and(trustedOrigin([], '10.0.0.1', $headers))->toBeNull();
    });

    it('gives nothing when the request has no peer address', function (): void {
        $headers = ['HTTP_X_FORWARDED_FOR' => '9.9.9.9'];

        expect(trustedProxiesFor(['10.0.0.1'])->resolve($headers))->toBeNull()
            ->and(trustedProxiesFor(['*'])->resolve($headers))->toBeNull()
            ->and(trustedProxiesFor(['*'])->resolve(['REMOTE_ADDR' => '', ...$headers]))->toBeNull()
            ->and(trustedProxiesFor(['*'])->resolve(['REMOTE_ADDR' => 10, ...$headers]))->toBeNull();
    });

    it('takes the forwarded address from a trusted peer', function (): void {
        expect(trustedAddress(['10.0.0.1'], '203.0.113.50'))->toBe('203.0.113.50')
            ->and(trustedAddress(['::1'], '2001:db8::1', '::1'))->toBe('2001:db8::1');
    });

    it('takes the right-most untrusted hop, not an address the visitor put in front', function (): void {
        expect(trustedAddress(['10.0.0.1'], '6.6.6.6, 203.0.113.9'))->toBe('203.0.113.9')
            ->and(trustedAddress(['10.0.0.1', '10.0.0.2'], '6.6.6.6, 203.0.113.9, 10.0.0.2'))->toBe('203.0.113.9');
    });

    it('skips trusted hops, exact, in a range and with a port', function (): void {
        $proxies = ['10.0.0.1', '10.0.0.2', '172.16.0.0/12', 'fd00::/8'];

        expect(trustedAddress($proxies, '203.0.113.9, 10.0.0.2'))->toBe('203.0.113.9')
            ->and(trustedAddress($proxies, '203.0.113.9, 172.31.255.254, fd12::7'))->toBe('203.0.113.9')
            ->and(trustedAddress($proxies, '203.0.113.9, 10.0.0.2:443'))->toBe('203.0.113.9');
    });

    it('strips the port of an IPv4 and a bracketed IPv6 hop', function (): void {
        expect(trustedAddress(['10.0.0.1'], '1.2.3.4, 203.0.113.9:51234'))->toBe('203.0.113.9')
            ->and(trustedAddress(['10.0.0.1'], '9.9.9.9, [2001:db8::1]:5678'))->toBe('2001:db8::1')
            ->and(trustedAddress(['10.0.0.1'], '9.9.9.9, [2001:db8::1]'))->toBe('2001:db8::1');
    });

    it(
        'stops at a hop that is not an address and never reads past it',
        function (string $chain): void {
            $origin = trustedOrigin(['10.0.0.1'], '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => $chain]);

            expect($origin)->toBeInstanceOf(ForwardedOrigin::class)
                ->and($origin->ip)->toBeNull();
        },
    )->with([
        'garbage' => '9.9.9.9, garbage',
        'empty hop' => '9.9.9.9, ',
        'unknown' => '9.9.9.9, unknown',
    ]);

    it('gives no address when every hop is trusted or the header is missing', function (): void {
        expect(trustedAddress(['10.0.0.0/8'], '10.1.1.1, 10.2.2.2'))->toBeNull()
            ->and(trustedOrigin(['10.0.0.1'])?->ip)->toBeNull();
    });

    it('matches IPv4 and IPv6 ranges at their edges', function (): void {
        $ranges = ['10.0.0.0/8', '192.168.1.0/25', '2001:db8:ffff::/48'];
        $trusted = fn (string $peer): bool => trustedOrigin($ranges, $peer) !== null;

        expect($trusted('10.0.0.0'))->toBeTrue()
            ->and($trusted('10.255.255.255'))->toBeTrue()
            ->and($trusted('9.255.255.255'))->toBeFalse()
            ->and($trusted('11.0.0.0'))->toBeFalse()
            ->and($trusted('192.168.1.0'))->toBeTrue()
            ->and($trusted('192.168.1.127'))->toBeTrue()
            ->and($trusted('192.168.1.128'))->toBeFalse()
            ->and($trusted('2001:db8:ffff::'))->toBeTrue()
            ->and($trusted('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'))->toBeTrue()
            ->and($trusted('2001:db8:fffe:ffff:ffff:ffff:ffff:ffff'))->toBeFalse()
            ->and($trusted('2001:db8:10000::'))->toBeFalse();
    });

    it('matches an IPv4-mapped peer against an IPv4 range', function (): void {
        expect(trustedOrigin(['10.0.0.0/8'], '::ffff:10.1.2.3'))->toBeInstanceOf(ForwardedOrigin::class)
            ->and(trustedOrigin(['::ffff:10.0.0.0/104'], '10.1.2.3'))->toBeInstanceOf(ForwardedOrigin::class)
            ->and(trustedOrigin(['10.0.0.0/8'], '::ffff:11.1.2.3'))->toBeNull()
            ->and(trustedOrigin(['::ffff:10.0.0.0/104'], '11.1.2.3'))->toBeNull();
    });

    it(
        'throws on an invalid entry with the bad value',
        function (mixed $entry, string $named): void {
            expect(fn () => trustedProxiesFor(['10.0.0.1', $entry]))
                ->toThrow(TrustedProxyException::class, "Invalid routing.trusted_proxies entry: '$named'");
        },
    )->with([
        'not an address' => ['not-an-ip', 'not-an-ip'],
        'empty string' => ['', ''],
        'IPv4 prefix too long' => ['10.0.0.0/33', '10.0.0.0/33'],
        'IPv6 prefix too long' => ['2001:db8::/129', '2001:db8::/129'],
        'empty prefix' => ['10.0.0.0/', '10.0.0.0/'],
        'prefix not a number' => ['10.0.0.0/abc', '10.0.0.0/abc'],
        'octet too big' => ['300.0.0.0/8', '300.0.0.0/8'],
        'partial wildcard' => ['10.*', '10.*'],
        'number' => [10, 'int'],
    ]);

    it(
        'throws on a range with prefix length 0 and names the wildcard',
        function (string $entry): void {
            $thrown = null;

            try {
                trustedProxiesFor([$entry]);
            } catch (TrustedProxyException $exception) {
                $thrown = $exception;
            }

            expect($thrown)->toBeInstanceOf(TrustedProxyException::class)
                ->and($thrown->getMessage())->toContain("'$entry'")
                ->and($thrown->getSuggestion())->toContain('*');
        },
    )->with(['0.0.0.0/0', '::/0', '::ffff:0.0.0.0/96']);

    it('gives an origin without any part for a trusted peer that sends nothing usable', function (): void {
        $nothing = new ForwardedOrigin();

        expect(trustedOrigin(['10.0.0.1']))->toEqual($nothing)
            ->and(trustedOrigin(['10.0.0.1'], '10.0.0.1', [
                'HTTP_X_FORWARDED_FOR' => 'garbage',
                'HTTP_X_FORWARDED_PROTO' => 'wss',
                'HTTP_X_FORWARDED_HOST' => 'user@evil.example',
            ]))->toEqual($nothing);
    });
});

describe('TrustedProxies scheme and host', function (): void {
    it('takes the last scheme, not the one the visitor sent', function (): void {
        expect(trustedOrigin(['10.0.0.1'], '10.0.0.1', ['HTTP_X_FORWARDED_PROTO' => 'https, http'])?->scheme)
            ->toBe('http')
            ->and(trustedOrigin(['10.0.0.1'], '10.0.0.1', ['HTTP_X_FORWARDED_PROTO' => ' http , HTTPS '])?->scheme)
            ->toBe('https');
    });

    it(
        'ignores a scheme other than http and https',
        function (string $value): void {
            expect(trustedOrigin(['10.0.0.1'], '10.0.0.1', ['HTTP_X_FORWARDED_PROTO' => $value])?->scheme)->toBeNull();
        },
    )->with(['wss', 'on', 'empty' => '', 'trailing comma' => 'http, ']);

    it('takes the last host, not the one the visitor sent', function (): void {
        $headers = ['HTTP_X_FORWARDED_HOST' => 'evil.example, shop.example'];

        expect(trustedOrigin(['10.0.0.1'], '10.0.0.1', $headers)?->host)->toBe('shop.example');
    });

    it(
        'ignores a host that is more than a host and a port',
        function (string $value): void {
            expect(trustedOrigin(['10.0.0.1'], '10.0.0.1', ['HTTP_X_FORWARDED_HOST' => $value])?->host)->toBeNull();
        },
    )->with([
        'user info' => 'user@shop.example',
        'path' => 'shop.example/path',
        'query' => 'shop.example?x=1',
        'space' => 'shop example',
        'port with letters' => 'shop.example:80ab',
        'port with six digits' => 'shop.example:123456',
        'empty port' => 'shop.example:',
        'trailing newline' => "shop.example\n",
        'empty' => '',
        'broken IPv6' => '[2001:zz::1]',
    ]);

    it('accepts a host with a port and a bracketed IPv6 host', function (): void {
        $host = fn (string $value): ?string => trustedOrigin(['10.0.0.1'], '10.0.0.1', [
            'HTTP_X_FORWARDED_HOST' => $value,
        ])?->host;

        expect($host('shop.example'))->toBe('shop.example')
            ->and($host('localhost'))->toBe('localhost')
            ->and($host('shop.example:8443'))->toBe('shop.example:8443')
            ->and($host('203.0.113.9:80'))->toBe('203.0.113.9:80')
            ->and($host('[2001:db8::1]'))->toBe('[2001:db8::1]')
            ->and($host('[2001:db8::1]:8443'))->toBe('[2001:db8::1]:8443');
    });

    it('takes the scheme and host from a trusted peer that sends no address', function (): void {
        $origin = trustedOrigin(['10.0.0.1'], '10.0.0.1', [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'shop.example',
        ]);

        expect($origin)->toEqual(new ForwardedOrigin(scheme: 'https', host: 'shop.example'));
    });

    it('ignores the Forwarded header when the family is x-forwarded', function (): void {
        $origin = trustedOrigin(['10.0.0.1'], '10.0.0.1', [
            'HTTP_FORWARDED' => 'for=9.9.9.9;proto=https;host=evil.example',
        ]);

        expect($origin)->toEqual(new ForwardedOrigin());
    });

    it('ignores the X-Forwarded headers when the family is forwarded', function (): void {
        $origin = trustedProxiesFor(['10.0.0.1'], 'forwarded')->resolve([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);

        expect($origin)->toEqual(new ForwardedOrigin());
    });

    it('uses the visitor\'s X-Forwarded-Host when a trusted proxy passes it through', function (): void {
        // Documented risk, pinned here: a proxy that sets X-Forwarded-For and -Proto but leaves
        // the visitor's X-Forwarded-Host in place makes the visitor's host the app's host. The
        // app cannot tell the difference, so the proxy must set or remove every header of the family.
        $origin = trustedOrigin(['10.0.0.1'], '10.0.0.1', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);

        expect($origin?->host)->toBe('evil.example');
    });
});

describe('TrustedProxies wildcard', function (): void {
    it('trusts any peer with a wildcard and takes the right-most hop', function (): void {
        expect(trustedAddress(['*'], '203.0.113.9', '198.51.100.7'))->toBe('203.0.113.9')
            ->and(trustedAddress(['*'], '203.0.113.9', '2001:db8::99'))->toBe('203.0.113.9');
    });

    it('does not skip any hop because of the wildcard', function (): void {
        expect(trustedAddress(['*'], '1.1.1.1, 2.2.2.2', '198.51.100.7'))->toBe('2.2.2.2');
    });

    it('skips the listed proxies next to a wildcard', function (): void {
        expect(trustedAddress(['*', '10.0.0.0/8'], '203.0.113.9, 10.0.0.5', '198.51.100.7'))->toBe('203.0.113.9');
    });

    it('gives no address with a wildcard when the header is missing', function (): void {
        $origin = trustedOrigin(['*'], '198.51.100.7');

        expect($origin)->toBeInstanceOf(ForwardedOrigin::class)
            ->and($origin->ip)->toBeNull();
    });
});
