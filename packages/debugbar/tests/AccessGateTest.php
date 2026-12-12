<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Environment\AppEnvironment;
use Marko\Debugbar\Access\AccessGate;
use Marko\Debugbar\Exceptions\DebugbarConfigException;

function makeAccessGate(
    array $debugbar = [],
    string $environment = 'local',
    array $routing = [],
): AccessGate {
    $config = new ConfigRepository([
        'debugbar' => array_replace_recursive([
            'enabled' => true,
            'allow_production' => false,
            'route' => [
                'open' => false,
                'allowed_ips' => ['127.0.0.1', '::1'],
            ],
        ], $debugbar),
        'routing' => $routing,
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
    it('refuses a request with proxy headers of either family from an untrusted address', function (
        string $family,
        array $headers,
    ): void {
        foreach ([[], ['trusted_proxies' => ['10.0.0.2']]] as $routing) {
            $gate = makeAccessGate(routing: [...$routing, 'trusted_proxy_headers' => $family]);

            foreach (['127.0.0.1', '::1'] as $peer) {
                expect($gate->clientAllowed(['REMOTE_ADDR' => $peer, 'HTTP_HOST' => 'localhost', ...$headers]))
                    ->toBeFalse($peer);
            }
        }
    })->with([
        'X-Forwarded-For with its family' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => '::1']],
        'Forwarded with the other family' => ['x-forwarded', ['HTTP_FORWARDED' => 'for="[::1]"']],
        'Forwarded with its family' => ['forwarded', ['HTTP_FORWARDED' => 'for="[::1]"']],
        'X-Forwarded-For with the other family' => ['forwarded', ['HTTP_X_FORWARDED_FOR' => '::1']],
    ]);

    it('refuses an untrusted loopback peer that forwards a loopback client', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']]);
        $server = [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ];

        expect($gate->clientAllowed($server))->toBeFalse();
    });

    it('refuses a garbage, empty or fully trusted chain from a proxy on 127.0.0.1', function (
        string $family,
        array $headers,
    ): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['127.0.0.1'], 'trusted_proxy_headers' => $family]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', ...$headers]))
            ->toBeFalse();
    })->with([
        'unknown hop' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => 'unknown']],
        'empty header' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => '']],
        'only the proxy' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => '127.0.0.1']],
        'only proxies' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => '127.0.0.1, 127.0.0.1']],
        'garbage in front of the proxy' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => 'garbage, 127.0.0.1']],
        'Forwarded unknown hop' => ['forwarded', ['HTTP_FORWARDED' => 'for=unknown']],
        'Forwarded empty header' => ['forwarded', ['HTTP_FORWARDED' => '']],
        'Forwarded only the proxy' => ['forwarded', ['HTTP_FORWARDED' => 'for=127.0.0.1']],
        'Forwarded hidden hop' => ['forwarded', ['HTTP_FORWARDED' => 'for=_hidden']],
    ]);

    it('refuses a trusted proxy on 127.0.0.1 that sends only a marker header', function (
        string $marker,
    ): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['127.0.0.1']]);

        foreach (['127.0.0.1', '203.0.113.9'] as $value) {
            expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', $marker => $value]))
                ->toBeFalse($value);
        }
    })->with(['HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_VIA']);

    it('refuses a trusted proxy on 127.0.0.1 that sends only the family that is not configured', function (
        string $family,
        string $header,
    ): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['127.0.0.1'], 'trusted_proxy_headers' => $family]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', $header => '::1']))
            ->toBeFalse();
    })->with([
        'Forwarded under x-forwarded' => ['x-forwarded', 'HTTP_FORWARDED'],
        'X-Forwarded-For under forwarded' => ['forwarded', 'HTTP_X_FORWARDED_FOR'],
    ]);

    it('refuses a trusted proxy on 127.0.0.1 that sends only a scheme or a host', function (
        string $family,
        string $header,
        string $value,
    ): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['127.0.0.1'], 'trusted_proxy_headers' => $family]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', $header => $value]))
            ->toBeFalse();
    })->with([
        'X-Forwarded-Proto, x-forwarded' => ['x-forwarded', 'HTTP_X_FORWARDED_PROTO', 'https'],
        'X-Forwarded-Host, x-forwarded' => ['x-forwarded', 'HTTP_X_FORWARDED_HOST', 'shop.example'],
        'X-Forwarded-Proto, forwarded' => ['forwarded', 'HTTP_X_FORWARDED_PROTO', 'https'],
        'X-Forwarded-Host, forwarded' => ['forwarded', 'HTTP_X_FORWARDED_HOST', 'shop.example'],
    ]);

    it('lets a direct loopback client with X-Forwarded-Proto in when no proxy is configured', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];
        $elsewhere = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']]);

        expect(makeAccessGate()->clientAllowed([...$server, 'HTTP_X_FORWARDED_PROTO' => 'https']))->toBeTrue()
            ->and(makeAccessGate()->clientAllowed([...$server, 'HTTP_X_FORWARDED_HOST' => 'shop.example']))->toBeTrue()
            ->and($elsewhere->clientAllowed([...$server, 'HTTP_X_FORWARDED_PROTO' => 'https']))->toBeTrue()
            ->and($elsewhere->clientAllowed([...$server, 'HTTP_X_FORWARDED_HOST' => 'shop.example']))->toBeTrue();
    });

    it('checks the right-most hop with a wildcard, not an address the visitor put in front', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['*']]);
        $server = [
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1, 203.0.113.9',
        ];

        expect($gate->clientAllowed($server))->toBeFalse();
    });

    it('believes the header of a direct visitor with a wildcard', function (): void {
        // The documented risk of `*`: it trusts whoever connects, so a visitor who reaches the app
        // directly can say that it is a local client. `*` is safe only when the proxy is the only way in.
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['*']]);
        $server = [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ];

        expect($gate->clientAllowed($server))->toBeTrue();
    });

    it('does not read an address from the family that is not configured', function (
        string $family,
        array $headers,
    ): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['127.0.0.1'], 'trusted_proxy_headers' => $family]);

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', ...$headers]))
            ->toBeFalse();
    })->with([
        'x-forwarded' => ['x-forwarded', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_FORWARDED' => 'for="[::1]"']],
        'forwarded' => ['forwarded', ['HTTP_FORWARDED' => 'for=203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '::1']],
    ]);

    it('checks the forwarded client against the allowlist behind a trusted proxy', function (): void {
        $gate = makeAccessGate(
            ['route' => ['allowed_ips' => ['192.0.2.10']]],
            routing: ['trusted_proxies' => ['127.0.0.1']],
        );

        expect($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.10']))
            ->toBeTrue()
            ->and($gate->clientAllowed(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']))
            ->toBeFalse();
    });

    it('uses the right-most untrusted hop so a spoofed left-most entry cannot pass', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']]);

        $server = [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1, 203.0.113.9',
        ];

        expect($gate->clientAllowed($server))->toBeFalse();
    });

    it('reads the client from a Forwarded header when that family is configured', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2'], 'trusted_proxy_headers' => 'forwarded']);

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

    it('trusts a proxy in an address range', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.0/24']]);
        $forwarded = fn (string $peer): array => [
            'REMOTE_ADDR' => $peer,
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ];

        expect($gate->clientAllowed($forwarded('10.0.0.77')))->toBeTrue()
            ->and($gate->clientAllowed($forwarded('10.0.1.77')))->toBeFalse();
    });

    it('checks the raw Host of a forwarded loopback client and ignores X-Forwarded-Host', function (): void {
        $gate = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']]);
        $server = [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ];

        expect(
            $gate->clientAllowed(
                [...$server, 'HTTP_HOST' => 'attacker.example', 'HTTP_X_FORWARDED_HOST' => 'localhost'],
            ),
        )
            ->toBeFalse()
            ->and(
                $gate->clientAllowed(
                    [...$server, 'HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_HOST' => 'attacker.example'],
                ),
            )
            ->toBeTrue();
    });

    it('lets a direct loopback client in when no proxy is configured', function (): void {
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];

        expect(makeAccessGate()->clientAllowed($server))->toBeTrue()
            ->and(makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']])->clientAllowed($server))->toBeTrue();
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
            ['route' => ['allowed_ips' => ['127.0.0.1', '192.0.2.10']]],
            routing: ['trusted_proxies' => ['10.0.0.2']],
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
            $trusted = makeAccessGate(routing: ['trusted_proxies' => ['10.0.0.2']]);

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
