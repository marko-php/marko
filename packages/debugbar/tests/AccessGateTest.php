<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Environment\AppEnvironment;
use Marko\Debugbar\Access\AccessGate;
use Marko\Debugbar\Exceptions\DebugbarConfigException;

function makeAccessGate(
    array $debugbar = [],
    string $environment = 'local',
): AccessGate {
    $config = new ConfigRepository([
        'debugbar' => array_replace_recursive([
            'enabled' => true,
            'allow_production' => false,
            'route' => [
                'open' => false,
                'allowed_ips' => ['127.0.0.1', '::1'],
                'trusted_proxies' => [],
            ],
        ], $debugbar),
    ]);

    return new AccessGate($config, new AppEnvironment(['APP_ENV' => $environment]));
}

describe('production hard-stop', function (): void {
    it('refuses to enable in production even when debugbar.enabled is true', function (): void {
        expect(makeAccessGate(environment: 'production')->enabled())->toBeFalse()
            ->and(makeAccessGate(environment: 'prod')->enabled())->toBeFalse();
    });

    it('treats an unset environment as production', function (): void {
        $config = new ConfigRepository(['debugbar' => ['enabled' => true]]);

        expect((new AccessGate($config, new AppEnvironment([])))->enabled())->toBeFalse();
    });

    it('enables in production only when allow_production is explicitly true', function (): void {
        expect(makeAccessGate(['allow_production' => true], 'production')->enabled())->toBeTrue();
    });

    it('enables outside production when debugbar.enabled is true', function (): void {
        expect(makeAccessGate()->enabled())->toBeTrue()
            ->and(makeAccessGate(environment: 'testing')->enabled())->toBeTrue();
    });

    it('stays disabled when debugbar.enabled is false, even with allow_production', function (): void {
        expect(makeAccessGate(['enabled' => false, 'allow_production' => true])->enabled())->toBeFalse();
    });
});

describe('client allowlist', function (): void {
    it('allows a direct loopback client', function (): void {
        expect(makeAccessGate()->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost']))->toBeTrue()
            ->and(makeAccessGate()->clientAllowed(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => 'localhost']))->toBeTrue();
    });

    it('denies when REMOTE_ADDR is missing', function (): void {
        expect(makeAccessGate()->clientAllowed([]))->toBeFalse();
    });

    it('denies when REMOTE_ADDR is not a valid IP address', function (): void {
        expect(makeAccessGate()->clientAllowed(['REMOTE_ADDR' => 'localhost']))->toBeFalse();
    });

    it('denies a client outside the allowlist', function (): void {
        expect(makeAccessGate()->clientAllowed(['REMOTE_ADDR' => '203.0.113.9']))->toBeFalse();
    });

    it('matches IPv6 addresses regardless of notation', function (): void {
        expect(
            makeAccessGate()->clientAllowed(['REMOTE_ADDR' => '0:0:0:0:0:0:0:1', 'HTTP_HOST' => 'localhost']),
        )->toBeTrue();
    });

    it('allows any client when route.open is true', function (): void {
        expect(makeAccessGate(['route' => ['open' => true]])->clientAllowed([]))->toBeTrue();
    });
});

describe('reverse proxies', function (): void {
    it('denies a loopback peer that forwards X-Forwarded-For when no proxy is trusted', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'];

        expect(makeAccessGate()->clientAllowed($server))->toBeFalse();
    });

    it('denies a loopback peer that forwards a Forwarded header when no proxy is trusted', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_FORWARDED' => 'for=203.0.113.9'];

        expect(makeAccessGate()->clientAllowed($server))->toBeFalse();
    });

    it('denies even a forwarded loopback client when the peer is not a trusted proxy', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'];

        expect(makeAccessGate()->clientAllowed($server))->toBeFalse();
    });

    it('checks the forwarded client against the allowlist behind a trusted proxy', function (): void {
        $gate = makeAccessGate([
            'route' => [
                'allowed_ips' => ['192.0.2.10'],
                'trusted_proxies' => ['127.0.0.1'],
            ],
        ]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.10']))
            ->toBeTrue()
            ->and($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']))
            ->toBeFalse();
    });

    it('uses the right-most untrusted hop so a spoofed left-most entry cannot pass', function (): void {
        $gate = makeAccessGate(['route' => ['trusted_proxies' => ['10.0.0.2']]]);

        $server = ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1, 203.0.113.9'];

        expect($gate->clientAllowed($server))->toBeFalse();
    });

    it('reads the client from an RFC 7239 Forwarded header behind a trusted proxy', function (): void {
        $gate = makeAccessGate(['route' => ['trusted_proxies' => ['10.0.0.2']]]);

        expect($gate->clientAllowed([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_HOST' => 'localhost',
            'HTTP_FORWARDED' => 'for="[::1]:4711";proto=http',
        ]))
            ->toBeTrue()
            ->and(
                $gate->clientAllowed(
                    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'localhost', 'HTTP_FORWARDED' => 'for=127.0.0.1:8080'],
                ),
            )
            ->toBeTrue()
            ->and($gate->clientAllowed(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_FORWARDED' => 'for=203.0.113.9']))
            ->toBeFalse();
    });

    it('denies when a forwarded hop is not a valid IP address', function (): void {
        $gate = makeAccessGate(['route' => ['trusted_proxies' => ['10.0.0.2']]]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_FORWARDED' => 'for=unknown']))
            ->toBeFalse()
            ->and($gate->clientAllowed(['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '']))
            ->toBeFalse();
    });
});

describe('host check', function (): void {
    it('denies a loopback client whose Host is not a loopback name or allowed host', function (): void {
        $gate = makeAccessGate();
        $denied = [
            'attacker.example',
            'attacker.example:8000',
            'ATTACKER.EXAMPLE.',
            'localhost.attacker.example',
            '127.0.0.1.attacker.example:8000',
            'localhost@attacker.example',
        ];
        $allowed = ['localhost', 'localhost:8000', 'LOCALHOST.', 'localhost.:8000', '127.0.0.1:8000', '127.0.0.2'];

        foreach ($denied as $host) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host]))
                ->toBeFalse($host);
        }

        foreach ($allowed as $host) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host]))
                ->toBeTrue($host);
        }

        $mapped = makeAccessGate(['route' => ['allowed_ips' => ['::ffff:127.0.0.1']]]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => '[::1]:8000']))->toBeTrue()
            ->and($mapped->clientAllowed(['REMOTE_ADDR' => '::ffff:127.0.0.1', 'HTTP_HOST' => 'attacker.example']))
            ->toBeFalse();
    });

    it('allows a host listed in route.allowed_hosts', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'myapp.test:8080'];
        $configured = makeAccessGate(['route' => ['allowed_hosts' => ['MyApp.test']]]);

        expect(makeAccessGate()->clientAllowed($server))->toBeFalse()
            ->and($configured->clientAllowed($server))->toBeTrue();
    });

    it('allows a host matching a leading wildcard entry', function (): void {
        $gate = makeAccessGate(['route' => ['allowed_hosts' => ['*.Test']]]);

        foreach (['myapp.test', 'MyApp.TEST:8080', 'a.b.test', 'myapp.test.'] as $host) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host]))
                ->toBeTrue($host);
        }
    });

    it('does not let a wildcard entry match the bare domain or a lookalike suffix', function (): void {
        $gate = makeAccessGate(['route' => ['allowed_hosts' => ['*.test']]]);

        foreach (['test', 'myapptest', 'myapp.test.attacker.example', '.test', 'myapp.testing'] as $host) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host]))
                ->toBeFalse($host);
        }
    });

    it('allows a .localhost subdomain by default', function (): void {
        $gate = makeAccessGate();

        $subdomain = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'myapp.localhost:8000'];
        $lookalike = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'myapp.localhost.attacker.example'];

        expect($gate->clientAllowed($subdomain))->toBeTrue()
            ->and($gate->clientAllowed($lookalike))->toBeFalse();
    });

    it('rejects a malformed wildcard host entry', function (): void {
        foreach (['*', '*.', 'my*.test', '*.*.test', 'myapp.*', '**.test', '*test'] as $entry) {
            $gate = makeAccessGate(['route' => ['allowed_hosts' => [$entry]]]);

            expect(fn () => $gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'myapp.test']))
                ->toThrow(DebugbarConfigException::class, $entry);
        }
    });

    it('still rejects a host that matches no entry', function (): void {
        $gate = makeAccessGate(['route' => ['allowed_hosts' => ['*.test', 'exact.example']]]);

        foreach (['attacker.example', 'exact.example.attacker.example', 'sub.exact.example'] as $host) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host]))
                ->toBeFalse($host);
        }
    });

    it('denies a loopback client with a missing or empty Host header', function (): void {
        $gate = makeAccessGate();

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1']))->toBeFalse()
            ->and($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => '']))->toBeFalse();
    });

    it('checks the Host of a loopback client forwarded by a trusted proxy', function (): void {
        $gate = makeAccessGate(
            ['route' => ['trusted_proxies' => ['10.0.0.2'], 'allowed_ips' => ['127.0.0.1', '192.0.2.10']]],
        );
        $forwarded = fn (string $client, string $host): array => [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => $client,
            'HTTP_HOST' => $host,
        ];

        expect($gate->clientAllowed($forwarded('127.0.0.1', 'attacker.example')))->toBeFalse()
            ->and($gate->clientAllowed($forwarded('127.0.0.1', 'localhost')))->toBeTrue()
            ->and($gate->clientAllowed($forwarded('192.0.2.10', 'staging.example')))->toBeTrue();
    });

    it(
        'does not trust a loopback peer that sends another proxy marker header',
        function (): void {
            $markers = ['HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_VIA'];
            $untrusted = makeAccessGate();
            $trusted = makeAccessGate(['route' => ['trusted_proxies' => ['10.0.0.2']]]);

            foreach ($markers as $marker) {
                expect(
                    $untrusted->clientAllowed(
                        ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', $marker => '203.0.113.9'],
                    ),
                )
                    ->toBeFalse($marker);
            }

            expect(
                $trusted->clientAllowed(
                    ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_HOST' => 'localhost', 'HTTP_X_REAL_IP' => '127.0.0.1'],
                ),
            )
                ->toBeFalse()
                ->and($trusted->clientAllowed([
                    'REMOTE_ADDR' => '10.0.0.2',
                    'HTTP_HOST' => 'localhost',
                    'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
                    'HTTP_X_REAL_IP' => '127.0.0.1',
                ]))->toBeTrue();
        },
    );
});
