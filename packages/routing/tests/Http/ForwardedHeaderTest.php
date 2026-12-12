<?php

declare(strict_types=1);

use Marko\Routing\Http\ForwardedOrigin;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The origin that a peer and a Forwarded header give, with `forwarded` as the header family.
 *
 * @param list<string> $proxies
 * @param array<string, mixed> $extra more server variables, such as HTTP_X_FORWARDED_FOR
 */
function forwardedHeaderOrigin(
    string $header,
    array $proxies = ['10.0.0.1', '10.0.0.2'],
    string $peer = '10.0.0.1',
    array $extra = [],
): ?ForwardedOrigin {
    $trustedProxies = new TrustedProxies(new RoutingConfig(new FakeConfigRepository([
        'routing.trusted_proxies' => $proxies,
        'routing.trusted_proxy_headers' => 'forwarded',
    ])));

    return $trustedProxies->resolve(['REMOTE_ADDR' => $peer, 'HTTP_FORWARDED' => $header, ...$extra]);
}

describe('Forwarded header', function (): void {
    it('ignores a Forwarded header from a peer that is not trusted', function (): void {
        $header = 'for=9.9.9.9;proto=https;host=evil.example';

        expect(forwardedHeaderOrigin($header, peer: '5.5.5.5'))->toBeNull()
            ->and(forwardedHeaderOrigin($header, proxies: []))->toBeNull();
    });

    it('ignores the X-Forwarded headers when the family is forwarded', function (): void {
        $origin = forwardedHeaderOrigin('for=203.0.113.9', extra: [
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);

        expect($origin)->toEqual(new ForwardedOrigin(ip: '203.0.113.9'));
    });

    it('takes the right-most untrusted element, not one the visitor put in front', function (): void {
        $origin = forwardedHeaderOrigin('for=9.9.9.9, for=203.0.113.9, for=10.0.0.2, for=10.0.0.1');

        expect($origin)->toEqual(new ForwardedOrigin(ip: '203.0.113.9'));
    });

    it('takes scheme and host from the same element as the address', function (): void {
        $origin = forwardedHeaderOrigin(
            'for=192.0.2.10;proto=https;host=shop.example, for=10.0.0.2;proto=http;host=internal',
        );

        expect($origin)->toEqual(new ForwardedOrigin(ip: '192.0.2.10', scheme: 'https', host: 'shop.example'));
    });

    it('reads quoted IPv6 addresses, ports, spaces and parameter names in any case', function (): void {
        $ipv6 = new ForwardedOrigin(ip: '2001:db8::1');

        expect(forwardedHeaderOrigin('for="[2001:db8::1]:4711"'))->toEqual($ipv6)
            ->and(forwardedHeaderOrigin('FOR="[2001:db8::1]"'))->toEqual($ipv6)
            ->and(forwardedHeaderOrigin('for="2001:db8::1"'))->toEqual($ipv6)
            ->and(forwardedHeaderOrigin('for=192.0.2.10:4711'))->toEqual(new ForwardedOrigin(ip: '192.0.2.10'))
            ->and(
                forwardedHeaderOrigin(
                    '  For="192.0.2.10:4711" ;' . "\t" . 'Proto=HTTPS ;  HOST="Shop.example:8443"  ',
                ),
            )
            ->toEqual(new ForwardedOrigin(ip: '192.0.2.10', scheme: 'https', host: 'Shop.example:8443'))
            ->and(forwardedHeaderOrigin('for=192.0.2.10 ,  for="[2001:db8::1]:4711" , for=10.0.0.2'))->toEqual($ipv6);
    });

    it('keeps scheme and host when the address is unknown or hidden', function (string $header): void {
        expect(forwardedHeaderOrigin($header))
            ->toEqual(new ForwardedOrigin(scheme: 'https', host: 'shop.example'));
    })->with([
        'unknown' => 'for=unknown;proto=https;host=shop.example',
        'hidden' => 'for=_hidden;proto=https;host=shop.example',
        'obfuscated with a port' => 'for="_hidden:4711";proto=https;host=shop.example',
        'no for' => 'proto=https;host=shop.example',
        'an empty for' => 'for=;proto=https;host=shop.example',
        'after a trusted hop' => 'for=9.9.9.9, for=unknown;proto=https;host=shop.example, for=10.0.0.2',
    ]);

    it('never reads past an element without a usable address', function (string $middle): void {
        $origin = forwardedHeaderOrigin("for=9.9.9.9;proto=http;host=evil.example, $middle, for=10.0.0.2");

        expect($origin)->toEqual(new ForwardedOrigin());
    })->with([
        'unknown' => 'for=unknown',
        'hidden' => 'for=_hidden',
        'garbage' => 'for=garbage',
        'no for' => 'by=10.0.0.9',
        'an empty element' => '',
        'blanks' => ' ',
    ]);

    it('takes scheme and host from the right-most element when every hop is trusted', function (): void {
        $origin = forwardedHeaderOrigin(
            'for=10.0.0.2;proto=http;host=first.example, for=10.0.0.2;host=middle.example, for=10.0.0.1;proto=https',
        );

        expect($origin)->toEqual(new ForwardedOrigin(scheme: 'https'))
            ->and(forwardedHeaderOrigin('for=10.0.0.2;proto=http, for=10.0.0.1;proto=https;host=shop.example'))
            ->toEqual(new ForwardedOrigin(scheme: 'https', host: 'shop.example'));
    });

    it('is not fooled by an unclosed quote a visitor sends', function (string $visitor): void {
        $proxy = 'for=203.0.113.9';
        $proxyWithQuotes = 'for="203.0.113.9";proto=https;host="shop.example"';

        expect(forwardedHeaderOrigin("$visitor, $proxy"))->toEqual(new ForwardedOrigin(ip: '203.0.113.9'))
            ->and(forwardedHeaderOrigin("$visitor,$proxyWithQuotes"))
            ->toEqual(new ForwardedOrigin(ip: '203.0.113.9', scheme: 'https', host: 'shop.example'))
            ->and(forwardedHeaderOrigin("$visitor, for=10.0.0.2;proto=https"))->toEqual(new ForwardedOrigin());
    })->with([
        'an open quote' => 'for="',
        'an open quote and a backslash' => 'for="\\',
        'a backslash' => 'for=1.1.1.1\\',
        'an open quote in a later parameter' => 'for=1.1.1.1;host="a',
        'an open quote with a backslash after a parameter' => 'for=1.1.1.1;host="a\\',
        'an escaped quote and a backslash' => 'for=1.1.1.1;host="a\\"\\',
        'an open quote with more elements' => 'for="1.1.1.1, for=127.0.0.1, host="',
    ]);

    it(
        'is not fooled by a comma or a semicolon inside a quoted value',
        function (string $header, ForwardedOrigin $expected): void {
            expect(forwardedHeaderOrigin($header))->toEqual($expected);
        },
    )->with([
        'a comma in the host' => [
            'for=203.0.113.9;host="x,for=127.0.0.1"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'a semicolon in the host' => [
            'for=203.0.113.9;host="x;for=127.0.0.1"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'a comma and a semicolon in the host, then a parameter' => [
            'for=203.0.113.9;host="x,;for=127.0.0.1;proto=http";proto=https',
            new ForwardedOrigin(ip: '203.0.113.9', scheme: 'https'),
        ],
        'a semicolon in the address' => [
            'for="1.1.1.1;proto=https"',
            new ForwardedOrigin(),
        ],
        'a comma in the address before a trusted hop' => [
            'for=9.9.9.9, for="127.0.0.1,for=1.1.1.1", for=10.0.0.2',
            new ForwardedOrigin(),
        ],
        'a quoted host after a proxy element' => [
            'for=203.0.113.9, for=10.0.0.2;host="a,b"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
    ]);

    it(
        'is not fooled by an escaped quote inside a quoted value',
        function (string $header, ForwardedOrigin $expected): void {
            expect(forwardedHeaderOrigin($header))->toEqual($expected);
        },
    )->with([
        'an escaped quote, then a semicolon' => [
            'for=203.0.113.9;host="a\\";proto=http;x=\\""',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'an escaped quote, then a comma' => [
            'for=9.9.9.9, for=10.0.0.2;host="a\\",for=127.0.0.1"',
            new ForwardedOrigin(ip: '9.9.9.9'),
        ],
        'an escaped backslash before the closing quote' => [
            'for=203.0.113.9;host="a\\\\";proto=https',
            new ForwardedOrigin(ip: '203.0.113.9', scheme: 'https'),
        ],
        'an escaped backslash before an escaped quote' => [
            'for=203.0.113.9;host="a\\\\\\";proto=http"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'escaped characters in the address' => [
            'for="203\\.0\\.113\\.9"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
    ]);

    it('does not use an element that repeats a parameter', function (string $element): void {
        expect(forwardedHeaderOrigin($element))->toEqual(new ForwardedOrigin())
            ->and(forwardedHeaderOrigin("for=9.9.9.9;proto=https, $element, for=10.0.0.2"))
            ->toEqual(new ForwardedOrigin());
    })->with([
        'the address twice' => 'for=203.0.113.9;for=198.51.100.1',
        'the address twice in any case' => 'for=203.0.113.9;FOR=198.51.100.1',
        'the same address twice' => 'for=203.0.113.9;for=203.0.113.9',
        'the scheme twice' => 'for=203.0.113.9;proto=https;proto=http',
        'the host twice' => 'for=203.0.113.9;host=a.example;Host=b.example',
        'a parameter we do not read' => 'for=203.0.113.9;by=10.0.0.9;by=10.0.0.8',
        'a repeat that is not quoted once' => 'for=203.0.113.9;host=a.example;host="b.example"',
    ]);

    it('does not use an element with a malformed parameter and never reads past it', function (string $element): void {
        expect(forwardedHeaderOrigin($element))->toEqual(new ForwardedOrigin())
            ->and(forwardedHeaderOrigin("for=9.9.9.9;proto=https, $element, for=10.0.0.2"))
            ->toEqual(new ForwardedOrigin());
    })->with([
        'no equals sign' => 'for=203.0.113.9;proto',
        'no name' => 'for=203.0.113.9;=https',
        'only an equals sign' => '=',
        'a name with a space' => 'for=203.0.113.9;pro to=https',
        'text after the closing quote' => 'for="203.0.113.9"x',
        'text after the closing quote and a space' => 'for="203.0.113.9" x;proto=https',
        'a second quoted string after the first' => 'for="203.0.113.9""',
        'a quote inside an unquoted value' => 'for=203.0.113.9;host=a"b',
        'a quote at the end of an unquoted value' => 'for=203.0.113.9;host=a.example"',
        'quotes around part of a value' => 'for=203.0.113.9;host=a"b"',
        'an escaped quote in an unquoted value' => 'for=203.0.113.9;host=a\\"b',
        'an unclosed quote' => 'for=203.0.113.9;host="a',
        'a quote that only an escape closes' => 'for=203.0.113.9;host="a\\"',
        'a lone quote as the value' => 'for=203.0.113.9;host="',
    ]);

    it('ignores an empty parameter', function (string $header): void {
        expect(forwardedHeaderOrigin($header))
            ->toEqual(new ForwardedOrigin(ip: '203.0.113.9', scheme: 'https'));
    })->with([
        'a trailing semicolon' => 'for=203.0.113.9;proto=https;',
        'a leading semicolon' => ';for=203.0.113.9;proto=https',
        'two semicolons in a row' => 'for=203.0.113.9;;proto=https',
        'blanks between semicolons' => 'for=203.0.113.9; ;proto=https',
        'a closing quote with padding' => 'for="203.0.113.9" ; proto=https ',
    ]);

    it(
        'ignores a scheme other than http and https and a host that is more than a host and a port',
        function (string $parameters): void {
            expect(forwardedHeaderOrigin("for=203.0.113.9;$parameters"))->toEqual(
                new ForwardedOrigin(ip: '203.0.113.9'),
            );
        },
    )->with([
        'a scheme that is not http' => 'proto=wss',
        'a scheme that is on' => 'proto=on',
        'an empty scheme' => 'proto=',
        'a list of schemes' => 'proto="http, https"',
        'user info in the host' => 'host=user@shop.example',
        'a path in the host' => 'host=shop.example/path',
        'a space in the host' => 'host="shop example"',
        'letters in the port' => 'host=shop.example:http',
        'a port of six digits' => 'host=shop.example:123456',
        'a newline after the host' => "host=\"shop.example\n\"",
        'an empty host' => 'host=',
        'a host with a comma' => 'host="a.example,b.example"',
    ]);

    it('takes the right-most element with a wildcard', function (): void {
        $header = 'for=1.1.1.1;proto=https, for=2.2.2.2;proto=http;host=shop.example';

        expect(forwardedHeaderOrigin($header, proxies: ['*']))
            ->toEqual(new ForwardedOrigin(ip: '2.2.2.2', scheme: 'http', host: 'shop.example'))
            ->and(forwardedHeaderOrigin("$header, for=10.0.0.2;proto=https", proxies: ['*', '10.0.0.2']))
            ->toEqual(new ForwardedOrigin(ip: '2.2.2.2', scheme: 'http', host: 'shop.example'))
            ->and(forwardedHeaderOrigin($header, proxies: ['*'], peer: '5.5.5.5'))
            ->toEqual(new ForwardedOrigin(ip: '2.2.2.2', scheme: 'http', host: 'shop.example'))
            ->and(forwardedHeaderOrigin($header, proxies: ['*'], peer: ''))->toBeNull();
    });

    it('gives nothing usable for an empty or broken header and does not throw', function (mixed $header): void {
        expect(forwardedHeaderOrigin('x', extra: ['HTTP_FORWARDED' => $header]))->toEqual(new ForwardedOrigin());
    })->with([
        'an empty header' => '',
        'blanks' => " \t ",
        'a comma' => ',',
        'commas' => ' , ,, ',
        'a semicolon' => ';',
        'an equals sign' => '=',
        'a quote' => '"',
        'quotes' => '""""',
        'a backslash' => '\\',
        'a quote and a backslash' => '"\\',
        'a header that is not a string' => [['for=203.0.113.9']],
        'a number' => 5,
        'null' => null,
        'a NUL byte' => "for=\0",
        'bytes that are not text' => "\xff\xfe=\x80",
    ]);

    it('gives nothing usable when the header is missing', function (): void {
        $trustedProxies = new TrustedProxies(new RoutingConfig(new FakeConfigRepository([
            'routing.trusted_proxies' => ['10.0.0.1'],
            'routing.trusted_proxy_headers' => 'forwarded',
        ])));

        expect($trustedProxies->resolve(['REMOTE_ADDR' => '10.0.0.1']))->toEqual(new ForwardedOrigin());
    });

    it(
        'reads a long hostile header in linear time',
        function (string $header, ForwardedOrigin $expected): void {
            $start = hrtime(true);
            $origin = forwardedHeaderOrigin($header);
            $seconds = (hrtime(true) - $start) / 1_000_000_000;

            expect($origin)->toEqual($expected)
                ->and($seconds)->toBeLessThan(5.0);
        },
    )->with([
        'only quotes' => [str_repeat('"', 200_000), new ForwardedOrigin()],
        'two megabytes of quotes' => [str_repeat('"', 2_000_000), new ForwardedOrigin()],
        'only escaped quotes' => [str_repeat('\\"', 100_000), new ForwardedOrigin()],
        'two megabytes of escaped quotes' => [str_repeat('\\"', 1_000_000), new ForwardedOrigin()],
        'one long run of backslashes before a quote' => [str_repeat('\\', 200_000) . '"', new ForwardedOrigin()],
        'quotes and commas' => [str_repeat(',"', 100_000), new ForwardedOrigin()],
        'an open quote after many commas' => [str_repeat(',', 200_000) . '"', new ForwardedOrigin()],
        'escaped quotes in the proxy\'s value' => [
            'for=203.0.113.9;host="' . str_repeat('\\"', 100_000) . '"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'a long run of backslashes in the proxy\'s value' => [
            'for=203.0.113.9;host="' . str_repeat('\\\\', 100_000) . '"',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'an unclosed quote in front of the proxy' => [
            'for="' . str_repeat('\\"', 100_000) . ', for=203.0.113.9',
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'a broken element behind trusted hops' => [
            'for=1.1.1.1;host="' . str_repeat('\\"', 50_000) . str_repeat(', for=10.0.0.2', 5_000),
            new ForwardedOrigin(),
        ],
        'many trusted hops' => [
            'for=203.0.113.9' . str_repeat(', for=10.0.0.2', 15_000),
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'many empty parameters' => [
            'for=203.0.113.9' . str_repeat(';', 200_000),
            new ForwardedOrigin(ip: '203.0.113.9'),
        ],
        'many repeated parameters' => [str_repeat('a=b;', 50_000), new ForwardedOrigin()],
        'many equals signs' => ['for=' . str_repeat('=', 200_000), new ForwardedOrigin()],
    ]);

    it('does not fill a missing part from another element', function (): void {
        $origin = forwardedHeaderOrigin(
            'for=9.9.9.9;proto=http;host=evil.example, for=192.0.2.10, for=10.0.0.2;proto=https;host=internal',
        );

        expect($origin)->toEqual(new ForwardedOrigin(ip: '192.0.2.10'));
    });
});
