<?php

declare(strict_types=1);

use Marko\RateLimiter\ClientIpResolver;
use Marko\RateLimiter\Exceptions\ClientIpException;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeConfigRepository;

function createResolver(
    array $trustedProxies = [],
): ClientIpResolver {
    $config = new FakeConfigRepository([
        'ratelimiter.trusted_proxies' => $trustedProxies,
    ]);

    return new ClientIpResolver($config);
}

describe('ClientIpResolver', function (): void {
    it('resolves the client IP from REMOTE_ADDR when no proxies are trusted', function (): void {
        $resolver = createResolver();
        $request = new Request(server: [
            'REMOTE_ADDR' => '1.2.3.4',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
        ]);

        expect($resolver->resolve($request))->toBe('1.2.3.4');
    });

    it('ignores a forged X-Forwarded-For when REMOTE_ADDR is not a trusted proxy', function (): void {
        $resolver = createResolver(['10.0.0.1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '5.5.5.5',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
        ]);

        expect($resolver->resolve($request))->toBe('5.5.5.5');
    });

    it('honors X-Forwarded-For only when REMOTE_ADDR is in trusted_proxies', function (): void {
        $resolver = createResolver(['10.0.0.1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it('resolves the right-most untrusted hop from a multi-entry X-Forwarded-For chain', function (): void {
        // XFF chain: client, proxy1, proxy2 (right to left: proxy2 connects to REMOTE_ADDR)
        // REMOTE_ADDR is proxy2 (trusted), proxy1 is also trusted, so real client is the first entry
        $resolver = createResolver(['10.0.0.1', '10.0.0.2']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50, 10.0.0.2',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it('stops at a forged non-IP X-Forwarded-For entry and uses the peer address', function (): void {
        // The walk from the right meets an unparseable hop first and stops there,
        // falling back to REMOTE_ADDR instead of trusting anything further left
        $resolver = createResolver(['10.0.0.1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip, garbage-value',
        ]);

        expect($resolver->resolve($request))->toBe('10.0.0.1');
    });

    it('resolves a forwarded IPv4 hop that carries a port', function (): void {
        $resolver = createResolver(['10.0.0.1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9:51234',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.9');
    });

    it('resolves a bracketed IPv6 hop with or without a port', function (): void {
        $resolver = createResolver(['10.0.0.1']);

        expect($resolver->resolve(new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9, [2001:db8::1]:5678',
        ])))->toBe('2001:db8::1')
            ->and($resolver->resolve(new Request(server: [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_FOR' => '9.9.9.9, [2001:db8::1]',
            ])))->toBe('2001:db8::1');
    });

    it('does not skip past a hop it cannot parse to a client supplied address', function (): void {
        $resolver = createResolver(['10.0.0.1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9, garbage',
        ]);

        expect($resolver->resolve($request))->toBe('10.0.0.1');
    });

    it('stops at an empty or unknown hop', function (): void {
        $resolver = createResolver(['10.0.0.1']);

        expect($resolver->resolve(new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9, ',
        ])))->toBe('10.0.0.1')
            ->and($resolver->resolve(new Request(server: [
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_X_FORWARDED_FOR' => '9.9.9.9, unknown',
            ])))->toBe('10.0.0.1');
    });

    it('skips a trusted proxy hop that carries a port', function (): void {
        $resolver = createResolver(['10.0.0.1', '10.0.0.2']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50, 10.0.0.2:443',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it('matches an IPv6 REMOTE_ADDR against a trusted_proxies entry', function (): void {
        $resolver = createResolver(['::1']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '::1',
            'HTTP_X_FORWARDED_FOR' => '2001:db8::1',
        ]);

        expect($resolver->resolve($request))->toBe('2001:db8::1');
    });

    it('trusts a REMOTE_ADDR inside an IPv4 CIDR range in trusted_proxies', function (): void {
        $resolver = createResolver(['10.0.0.0/8']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.20.30.40',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it('does not trust a REMOTE_ADDR outside an IPv4 CIDR range', function (): void {
        $resolver = createResolver(['10.0.0.0/8', '192.168.1.0/25']);

        expect($resolver->resolve(new Request(server: [
            'REMOTE_ADDR' => '11.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
        ])))->toBe('11.0.0.1')
            ->and($resolver->resolve(new Request(server: [
                'REMOTE_ADDR' => '192.168.1.128',
                'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
            ])))->toBe('192.168.1.128')
            ->and($resolver->resolve(new Request(server: [
                'REMOTE_ADDR' => '192.168.1.127',
                'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
            ])))->toBe('9.9.9.9');
    });

    it('trusts a REMOTE_ADDR inside an IPv6 CIDR range in trusted_proxies', function (): void {
        $resolver = createResolver(['2001:db8:ffff::/48']);

        expect($resolver->resolve(new Request(server: [
            'REMOTE_ADDR' => '2001:db8:ffff:1::5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
        ])))->toBe('203.0.113.50')
            ->and($resolver->resolve(new Request(server: [
                'REMOTE_ADDR' => '2001:db8:fffe::5',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
            ])))->toBe('2001:db8:fffe::5');
    });

    it('skips CIDR-trusted hops when walking the X-Forwarded-For chain', function (): void {
        $resolver = createResolver(['10.0.0.0/8', 'fd00::/8']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50, fd12::7, 10.9.9.9',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it('matches an IPv4-mapped IPv6 REMOTE_ADDR against an IPv4 CIDR range', function (): void {
        $resolver = createResolver(['10.0.0.0/8']);
        $request = new Request(server: [
            'REMOTE_ADDR' => '::ffff:10.1.2.3',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
        ]);

        expect($resolver->resolve($request))->toBe('203.0.113.50');
    });

    it(
        'throws on an invalid trusted_proxies entry instead of silently never matching',
        function (string $entry): void {
            $resolver = createResolver(['10.0.0.1', $entry]);
            $request = new Request(server: ['REMOTE_ADDR' => '10.0.0.1']);

            expect(fn () => $resolver->resolve($request))
                ->toThrow(ClientIpException::class, "Invalid ratelimiter.trusted_proxies entry: $entry");
        },
    )->with(['not-an-ip', '10.0.0.0/33', '2001:db8::/129', '10.0.0.0/', '10.0.0.0/abc', '300.0.0.0/8']);

    it('fails closed (no shared global key) when REMOTE_ADDR is absent', function (): void {
        $resolver = createResolver();
        $request = new Request();

        expect(fn () => $resolver->resolve($request))
            ->toThrow(ClientIpException::class);
    });

    it('never returns a shared constant key when the client IP is resolvable', function (): void {
        $resolver = createResolver();
        $request = new Request(server: ['REMOTE_ADDR' => '203.0.113.1']);

        $resolved = $resolver->resolve($request);

        expect($resolved)->not->toBe('unknown')
            ->and($resolved)->toBe('203.0.113.1');
    });

    it('derives distinct rate-limit keys for two clients behind different REMOTE_ADDR values', function (): void {
        $resolver = createResolver();
        $requestA = new Request(server: ['REMOTE_ADDR' => '1.2.3.4']);
        $requestB = new Request(server: ['REMOTE_ADDR' => '5.6.7.8']);

        expect($resolver->resolve($requestA))->not->toBe($resolver->resolve($requestB))
            ->and($resolver->resolve($requestA))->toBe('1.2.3.4')
            ->and($resolver->resolve($requestB))->toBe('5.6.7.8');
    });

    it('defaults trusted_proxies to an empty list from config', function (): void {
        $configFile = require __DIR__ . '/../../config/ratelimiter.php';

        expect($configFile)->toHaveKey('trusted_proxies')
            ->and($configFile['trusted_proxies'])->toBeEmpty();
    });
});
