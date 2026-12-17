<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Exceptions\InvalidBaseUrlException;
use Marko\Routing\Exceptions\InvalidSignatureException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\Http\ForwardedOrigin;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\RequestBody;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RoutingConfig;
use Marko\Routing\Signing\HmacUrlSigner;
use Marko\Routing\Signing\UrlSignerInterface;
use Marko\Routing\UrlGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

const SIGNER_TEST_KEY = 'current-key-0123456789abcdef0123456789abcdef';
const SIGNER_TEST_OLD_KEY = 'retired-key-0123456789abcdef0123456789abcdef';

/**
 * @param array<string, mixed> $config
 */
function urlSignerConfig(
    array $config = [],
): RoutingConfig {
    return new RoutingConfig(new FakeConfigRepository([
        'routing.url' => 'https://example.com',
        'routing.signing.key' => SIGNER_TEST_KEY,
        'routing.signing.previous_keys' => [],
        'routing.signing.ignored_parameters' => [],
        ...$config,
    ]));
}

/**
 * @param array<string, mixed> $config
 */
function urlSigner(
    array $config = [],
    ?FakeClock $clock = null,
): HmacUrlSigner {
    $routes = new RouteCollection();
    $routes->add(new RouteDefinition(
        method: 'GET',
        path: '/newsletter/{id:\d+}/unsubscribe',
        controller: 'C',
        action: 'unsubscribe',
        name: 'newsletter.unsubscribe',
    ));
    $routingConfig = urlSignerConfig($config);

    return new HmacUrlSigner(
        urlGenerator: new UrlGenerator($routes, $routingConfig),
        routingConfig: $routingConfig,
        clock: $clock ?? new FakeClock('2026-10-31 12:00:00'),
    );
}

/**
 * Build the request a browser would send for $url.
 *
 * @param array<string, mixed> $post
 */
function signedRequest(
    string $url,
    string $method = 'GET',
    ?string $contentType = null,
    string|RequestBody $body = '',
    array $post = [],
): Request {
    $parts = parse_url($url);
    $query = [];
    parse_str($parts['query'] ?? '', $query);
    $server = [
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : ''),
    ];

    if (isset($parts['host'])) {
        $server['HTTP_HOST'] = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $server['HTTPS'] = ($parts['scheme'] ?? 'http') === 'https' ? 'on' : '';
    }

    if ($contentType !== null) {
        $server['CONTENT_TYPE'] = $contentType;
    }

    return new Request(server: $server, query: $query, post: $post, body: $body);
}

function withQuery(
    string $url,
    string $query,
): string {
    return str_contains($url, '?') ? "$url&$query" : "$url?$query";
}

describe('HmacUrlSigner', function (): void {
    it('verifies against the visitor\'s host behind a trusted proxy', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://shop.example/newsletter?list=weekly');
        $request = new Request(
            server: [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/newsletter?list=weekly',
                'HTTP_HOST' => 'internal.local:8080',
            ],
            query: ['list' => 'weekly', 'signature' => substr($url, strrpos($url, '=') + 1)],
        );

        expect($signer->hasValidSignature($request))->toBeFalse()
            ->and($signer->hasValidSignature($request->withForwardedOrigin(
                new ForwardedOrigin(scheme: 'https', host: 'shop.example'),
            )))->toBeTrue();
    });

    it('rejects a signed request whose JSON body repeats a signed query parameter', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7, 'list' => 'weekly']);
        $request = signedRequest($url, 'POST', 'application/json', '{"list":"daily"}');

        expect($signer->hasValidSignature($request))->toBeFalse();
    });

    it('rejects a signed request whose form body repeats a signed query parameter', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7, 'list' => 'weekly']);
        $put = signedRequest($url, 'PUT', 'application/x-www-form-urlencoded', 'list=daily');
        $post = signedRequest($url, 'POST', 'application/x-www-form-urlencoded', post: ['list' => 'daily']);

        expect($signer->hasValidSignature($put))->toBeFalse()
            ->and($signer->hasValidSignature($post))->toBeFalse();
    });

    it('rejects a JSON body key whose dot path starts with a signed parameter', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://example.com/share?user[id]=5');
        $request = signedRequest($url, 'POST', 'application/json', '{"user.id":6}');

        expect($signer->hasValidSignature(signedRequest($url)))->toBeTrue()
            ->and($signer->hasValidSignature($request))->toBeFalse();
    });

    it('rejects a body that repeats the expires parameter', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://example.com/share?list=weekly', new DateTimeImmutable('2026-10-31 13:00:00'));
        $request = signedRequest($url, 'POST', 'application/json', '{"expires":"9999999999"}');

        expect($signer->hasValidSignature(signedRequest($url)))->toBeTrue()
            ->and($signer->hasValidSignature($request))->toBeFalse();
    });

    it('reports an expired link as expired when the body shadows a parameter', function (): void {
        $signer = urlSigner(clock: new FakeClock('2026-10-31 14:00:00'));
        $url = $signer->sign('https://example.com/share?list=weekly', new DateTimeImmutable('2026-10-31 13:00:00'));
        $request = signedRequest($url, 'POST', 'application/json', '{"list":"daily"}');

        expect(fn () => $signer->assertValidSignature($request))
            ->toThrow(fn (InvalidSignatureException $e) => $e->isExpired() ? null : throw $e);
    });

    it('accepts a body key matching an ignored parameter', function (): void {
        $signer = urlSigner(['routing.signing.ignored_parameters' => ['utm_source']]);
        $url = $signer->sign('https://example.com/share?utm_source=mail&list=weekly');
        $request = signedRequest($url, 'POST', 'application/json', '{"utm_source":"form"}');

        expect($signer->hasValidSignature($request))->toBeTrue();
    });

    it('accepts a body with only other keys', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://example.com/share?list=weekly');
        $request = signedRequest($url, 'POST', 'application/json', '{"note":"hello","user.name":"a"}');

        expect($signer->hasValidSignature($request))->toBeTrue();
    });

    it('implements UrlSignerInterface', function (): void {
        expect(urlSigner())->toBeInstanceOf(UrlSignerInterface::class);
    });

    it('signs a named route as an absolute URL that validates', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7, 'list' => 'weekly']);

        expect($url)->toStartWith('https://example.com/newsletter/7/unsubscribe?list=weekly&signature=')
            ->and($signer->hasValidSignature(signedRequest($url)))->toBeTrue();

        $signer->assertValidSignature(signedRequest($url));
    });

    it('signs a relative route URL bound to the configured base URL host', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7], absolute: false);

        expect($url)->toStartWith('/newsletter/7/unsubscribe?signature=')
            ->and($signer->hasValidSignature(signedRequest("https://example.com$url")))->toBeTrue()
            ->and($signer->hasValidSignature(signedRequest("https://evil.test$url")))->toBeFalse();
    });

    it('lets a URL generation exception propagate from signedRoute', function (): void {
        urlSigner()->signedRoute('missing.route');
    })->throws(UrlGenerationException::class);

    it('signs an arbitrary absolute URL', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://tenant.example.org/share/abc?b=2&a=1');

        expect($url)->toStartWith('https://tenant.example.org/share/abc?b=2&a=1&signature=')
            ->and($signer->hasValidSignature(signedRequest($url)))->toBeTrue();
    });

    it('rejects a tampered parameter', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7, 'list' => 'weekly']);

        expect($signer->hasValidSignature(signedRequest(str_replace('list=weekly', 'list=daily', $url))))->toBeFalse()
            ->and($signer->hasValidSignature(signedRequest(str_replace('/7/', '/8/', $url))))->toBeFalse()
            ->and($signer->hasValidSignature(signedRequest(withQuery($url, 'extra=1'))))->toBeFalse();
    });

    it('rejects a tampered host', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7]);

        expect($signer->hasValidSignature(signedRequest(str_replace('example.com', 'other.example.com', $url))))
            ->toBeFalse();
    });

    it('rejects a tampered scheme', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7]);

        expect($signer->hasValidSignature(signedRequest(str_replace('https://', 'http://', $url))))->toBeFalse();
    });

    it('treats the host case-insensitively and ignores the default port', function (): void {
        $signer = urlSigner();
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7]);

        expect($signer->hasValidSignature(signedRequest(str_replace('example.com', 'EXAMPLE.com:443', $url))))
            ->toBeTrue();
    });

    it('rejects a request without a signature', function (): void {
        expect(urlSigner()->hasValidSignature(signedRequest('https://example.com/newsletter/7/unsubscribe')))
            ->toBeFalse();
    });

    it('validates reordered query parameters', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://example.com/share?b=2&a=1');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $reordered = 'https://example.com/share?signature=' . $query['signature'] . '&a=1&b=2';

        expect($signer->hasValidSignature(signedRequest($reordered)))->toBeTrue();
    });

    it('validates an equivalent percent-encoding of the path', function (): void {
        $signer = urlSigner();
        $url = $signer->sign('https://example.com/files/a~b');

        expect($signer->hasValidSignature(signedRequest(str_replace('a~b', 'a%7Eb', $url))))->toBeTrue();
    });

    it('ignores the configured ignored parameters', function (): void {
        $signer = urlSigner(['routing.signing.ignored_parameters' => ['utm_source', 'fbclid']]);
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7]);

        expect($signer->hasValidSignature(signedRequest(withQuery($url, 'utm_source=mail&fbclid=xyz'))))->toBeTrue()
            ->and($signer->hasValidSignature(signedRequest(withQuery($url, 'other=1'))))->toBeFalse();
    });

    it('signs an expiring URL that validates until it expires', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $signer = urlSigner(clock: $clock);
        $url = $signer->signedRoute(
            'newsletter.unsubscribe',
            ['id' => 7],
            expiresAt: new DateTimeImmutable('2026-10-31 13:00:00'),
        );

        expect($url)->toContain('expires=' . new DateTimeImmutable('2026-10-31 13:00:00')->getTimestamp())
            ->and($signer->hasValidSignature(signedRequest($url)))->toBeTrue();

        $clock->travel('+59 minutes');
        expect($signer->hasValidSignature(signedRequest($url)))->toBeTrue();

        $clock->travel('+1 minute');
        expect($signer->hasValidSignature(signedRequest($url)))->toBeFalse()
            ->and(fn () => $signer->assertValidSignature(signedRequest($url)))
            ->toThrow(InvalidSignatureException::class, 'This link has expired.');
    });

    it('rejects a tampered expiry', function (): void {
        $signer = urlSigner();
        $expiresAt = new DateTimeImmutable('2026-10-31 13:00:00');
        $url = $signer->signedRoute('newsletter.unsubscribe', ['id' => 7], expiresAt: $expiresAt);
        $tampered = str_replace(
            'expires=' . $expiresAt->getTimestamp(),
            'expires=' . ($expiresAt->getTimestamp() + 86400),
            $url,
        );

        expect(fn () => $signer->assertValidSignature(signedRequest($tampered)))
            ->toThrow(InvalidSignatureException::class, 'This link is invalid.');
    });

    it('says the link is invalid rather than expired when the signature is wrong', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $signer = urlSigner(clock: $clock);
        $url = $signer->signedRoute(
            'newsletter.unsubscribe',
            ['id' => 7],
            expiresAt: new DateTimeImmutable('2026-10-31 12:30:00'),
        );
        $clock->travel('+1 hour');

        $signer->assertValidSignature(signedRequest(str_replace('/7/', '/8/', $url)));
    })->throws(InvalidSignatureException::class, 'This link is invalid.');

    it('validates a link signed with a previous key', function (): void {
        $oldUrl = urlSigner(['routing.signing.key' => SIGNER_TEST_OLD_KEY])
            ->signedRoute('newsletter.unsubscribe', ['id' => 7]);
        $rotated = urlSigner(['routing.signing.previous_keys' => [SIGNER_TEST_OLD_KEY]]);

        expect($rotated->hasValidSignature(signedRequest($oldUrl)))->toBeTrue()
            ->and(urlSigner()->hasValidSignature(signedRequest($oldUrl)))->toBeFalse();
    });

    it('signs new URLs with the current key, not a previous key', function (): void {
        $rotated = urlSigner(['routing.signing.previous_keys' => [SIGNER_TEST_OLD_KEY]]);
        $newUrl = $rotated->signedRoute('newsletter.unsubscribe', ['id' => 7]);

        expect(urlSigner()->hasValidSignature(signedRequest($newUrl)))->toBeTrue()
            ->and(urlSigner(['routing.signing.key' => SIGNER_TEST_OLD_KEY])->hasValidSignature(signedRequest($newUrl)))
            ->toBeFalse();
    });

    it('throws when the signing key is empty', function (): void {
        urlSigner(['routing.signing.key' => ''])->sign('https://example.com/a');
    })->throws(UrlSigningException::class, 'URL signing key is not configured');

    it('throws when validating with an empty signing key', function (): void {
        urlSigner(['routing.signing.key' => ''])->hasValidSignature(
            signedRequest('https://example.com/a?signature=x'),
        );
    })->throws(UrlSigningException::class, 'URL signing key is not configured');

    it('throws when the signing key is too short', function (): void {
        urlSigner(['routing.signing.key' => 'short'])->sign('https://example.com/a');
    })->throws(UrlSigningException::class, 'at least 32 bytes');

    it('throws when the signing key config is missing', function (): void {
        $routingConfig = new RoutingConfig(new FakeConfigRepository(['routing.url' => 'https://example.com']));

        new HmacUrlSigner(
            urlGenerator: new UrlGenerator(new RouteCollection(), $routingConfig),
            routingConfig: $routingConfig,
            clock: new FakeClock(),
        )->sign('https://example.com/a');
    })->throws(ConfigNotFoundException::class, 'routing.signing.key');

    it('throws when a previous key is empty', function (): void {
        urlSigner(['routing.signing.previous_keys' => ['']])
            ->hasValidSignature(signedRequest('https://example.com/a?signature=x'));
    })->throws(UrlSigningException::class, 'routing.signing.previous_keys');

    it('throws when signing a URL that already carries a reserved parameter', function (): void {
        urlSigner()->sign('https://example.com/a?signature=abc');
    })->throws(UrlSigningException::class, "'signature'");

    it('throws when signing a URL with a fragment', function (): void {
        urlSigner()->sign('https://example.com/a#top');
    })->throws(UrlSigningException::class, 'fragment');

    it('throws when signing a relative URL without a base URL', function (): void {
        urlSigner(['routing.url' => ''])->sign('/a');
    })->throws(UrlSigningException::class, 'no base URL is configured');

    it('throws InvalidBaseUrlException when it signs a relative URL with a malformed routing.url', function (): void {
        urlSigner(['routing.url' => 'example.com'])->sign('/a');
    })->throws(InvalidBaseUrlException::class, 'routing.url');

    it('produces the same signature as before for absolute, relative, encoded, IPv6 and credentialed URLs', function (
        string $url,
        string $expected,
    ): void {
        expect(urlSigner()->sign($url))->toBe($expected);
    })->with([
        'absolute' => [
            'https://tenant.example.org/share/abc?b=2&a=1',
            'https://tenant.example.org/share/abc?b=2&a=1&signature=c4113b020887a9ea988c55800e3dc60af2695dc1a5b2c628a2684883b69c5c24',
        ],
        'relative' => [
            '/newsletter/7/unsubscribe?list=weekly',
            '/newsletter/7/unsubscribe?list=weekly&signature=8836fcb3b8a6099977f93f510eed240f8bbdf2e51a69f258a0cd1aaabbe63e93',
        ],
        'encoded' => [
            'HTTPS://Tenant.Example.ORG:443/a%20b/%7Euser?tags%5B0%5D=x&tags%5B1%5D=y',
            'HTTPS://Tenant.Example.ORG:443/a%20b/%7Euser?tags%5B0%5D=x&tags%5B1%5D=y&signature=6cb243661979b4a0213da507d949f22b577ffe3c65f314a20b4389433513832f',
        ],
        'ipv6' => [
            'http://[::1]:8000/x?a=1',
            'http://[::1]:8000/x?a=1&signature=d2693e03155e87cf44cf4b4a3a77bafc575f78c4b2591fe367390a7aae716780',
        ],
        'credentials' => [
            'https://user:pw@example.com:8443/x',
            'https://user:pw@example.com:8443/x?signature=f00d0fbfc518295469427ca60048f02f61b074c1d219467c70b9670fc0ad93c9',
        ],
    ]);

    it('produces the same expiring signature as before', function (): void {
        $signed = urlSigner()->sign('https://example.com/a?b=1', new DateTimeImmutable('2026-11-01 00:00:00 UTC'));

        expect($signed)->toBe(
            'https://example.com/a?b=1&expires=1793491200&signature=33bc73dac5253887c2982bc36d24fea557892e2312692feb4bb919fa950ad81f',
        );
    });

    it('produces the same signature as before for a generated route with array parameters', function (): void {
        $signed = urlSigner()->signedRoute(
            'newsletter.unsubscribe',
            ['id' => 7, 'list' => 'weekly', 'tags' => ['a b', 'c/d']],
        );

        expect($signed)->toBe(
            'https://example.com/newsletter/7/unsubscribe?list=weekly&tags%5B0%5D=a%20b&tags%5B1%5D=c%2Fd&signature=3faa7ba75ab644c967a946b8a776fc4353d68e1bd76797517430a4eb696cdac9',
        );
    });

    it('verifies links that were signed before the change', function (string $signed): void {
        expect(urlSigner()->hasValidSignature(signedRequest($signed)))->toBeTrue();
    })->with([
        'tenant host' => ['https://tenant.example.org/share/abc?b=2&a=1&signature=c4113b020887a9ea988c55800e3dc60af2695dc1a5b2c628a2684883b69c5c24'],
        'ipv6 host' => ['http://[::1]:8000/x?a=1&signature=d2693e03155e87cf44cf4b4a3a77bafc575f78c4b2591fe367390a7aae716780'],
        'credentials' => ['https://user:pw@example.com:8443/x?signature=f00d0fbfc518295469427ca60048f02f61b074c1d219467c70b9670fc0ad93c9'],
        'generated route' => ['https://example.com/newsletter/7/unsubscribe?list=weekly&tags%5B0%5D=a%20b&tags%5B1%5D=c%2Fd&signature=3faa7ba75ab644c967a946b8a776fc4353d68e1bd76797517430a4eb696cdac9'],
        'relative on base' => ['https://example.com/newsletter/7/unsubscribe?list=weekly&signature=8836fcb3b8a6099977f93f510eed240f8bbdf2e51a69f258a0cd1aaabbe63e93'],
    ]);

    it(
        'signs raw and percent-encoded spellings of a URL to the same signature and returns the URL as given',
        function (
            string $raw,
            string $encoded,
        ): void {
            $signer = urlSigner();
            $signatureOf = static fn (string $signed): string => substr($signed, strrpos($signed, 'signature=') + 10);
            $signedRaw = $signer->sign($raw);

            expect($signedRaw)->toStartWith($raw)
                ->and($signatureOf($signedRaw))->toBe($signatureOf($signer->sign($encoded)));
        },
    )->with([
        'brackets' => ['/search?filter[a]=1', '/search?filter%5Ba%5D=1'],
        'space' => ['/search?q=hello world', '/search?q=hello%20world'],
        'non-ascii path' => ['/files/é.pdf', '/files/%C3%A9.pdf'],
        'backslash' => ['/x?type=App\User', '/x?type=App%5CUser'],
        'bare percent' => ['/sale?off=100%', '/sale?off=100%25'],
    ]);

    it('throws when signing a URL that names a host without a scheme', function (string $url): void {
        urlSigner()->sign($url);
    })->with([
        'network path' => ['//example.com/x'],
        'host and port' => ['localhost:8000/x'],
    ])->throws(UrlSigningException::class, 'is not a valid URL');

    it(
        'throws when signing an absolute URL with an empty host, no path or a port above 65535',
        function (string $url): void {
            urlSigner()->sign($url);
        },
    )->with([
        'empty host' => ['https:///x'],
        'no path' => ['https://example.com'],
        'port too big' => ['https://example.com:99999/x'],
        'port far too big' => ['https://example.com:99999999999999999999/x'],
    ])->throws(UrlSigningException::class, 'is not a valid URL');

    it('throws when signing a URL whose port has more than five digits', function (): void {
        urlSigner()->sign('https://example.com:000443/x');
    })->throws(UrlSigningException::class, 'is not a valid URL');

    it(
        'throws when signing a URL whose host part is not valid or that holds a control character',
        function (string $url): void {
            urlSigner()->sign($url);
        },
    )->with([
        'backslash before at sign' => ['https://example.com\\@evil.test/x'],
        'non-ascii host' => ['https://exämple.com/x'],
        'tab in path' => ["/a\tb"],
    ])->throws(UrlSigningException::class, 'is not a valid URL');

    it('throws when signing a URL that has a scheme but no host', function (string $url): void {
        urlSigner()->sign($url);
    })->with([
        'mailto' => ['mailto:a@b.c'],
        'single slash' => ['https:/x'],
    ])->throws(UrlSigningException::class, 'is not a valid URL');

    it('signs a path that parse_url() took for a port', function (string $path): void {
        $signer = urlSigner();

        expect($signer->hasValidSignature(signedRequest('https://example.com' . $signer->sign($path))))->toBeTrue();
    })->with([
        'time' => ['/time/10:30'],
        'port-like segment' => ['/a:80/b'],
    ]);

    it('signs every UTF-8 byte of a raw path or query', function (string $raw, string $encoded): void {
        $signer = urlSigner();
        $signatureOf = static fn (string $signed): string => substr($signed, strrpos($signed, 'signature=') + 10);
        $signedEncoded = $signer->sign($encoded);

        expect($signatureOf($signer->sign($raw)))->toBe($signatureOf($signedEncoded))
            ->and($signer->hasValidSignature(signedRequest('https://example.com' . $signedEncoded)))->toBeTrue();
    })->with([
        'sharp s path' => ['/ß', '/%C3%9F'],
        'cjk query' => ['/x?q=日本', '/x?q=%E6%97%A5%E6%9C%AC'],
    ]);

    it('throws an InvalidSignatureException that renders as a 403', function (): void {
        try {
            urlSigner()->assertValidSignature(signedRequest('https://example.com/a?signature=nope'));
        } catch (InvalidSignatureException $exception) {
            expect($exception)->toBeInstanceOf(HttpException::class)
                ->and($exception->getStatusCode())->toBe(403)
                ->and($exception->getMessage())->toBe('This link is invalid.');

            return;
        }

        throw new RuntimeException('Expected an InvalidSignatureException.');
    });
});

describe('URL signing wiring', function (): void {
    it('binds UrlSignerInterface to HmacUrlSigner as a singleton', function (): void {
        $module = require dirname(__DIR__, 2) . '/module.php';

        expect($module['singletons'])->toMatchArray([UrlSignerInterface::class => HmacUrlSigner::class]);
    });

    it('requires marko/clock for the current time', function (): void {
        $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        expect($composer['require'])->toHaveKey('marko/clock');
    });

    it('ships signing config with no key fallback', function (): void {
        $config = require dirname(__DIR__, 2) . '/config/routing.php';

        expect($config['signing'])->toHaveKeys(['key', 'previous_keys', 'ignored_parameters'])
            ->and($config['signing']['ignored_parameters'])->toBeEmpty()
            ->and(file_get_contents(dirname(__DIR__, 2) . '/config/routing.php'))
            ->toContain("Env::string('URL_SIGNING_KEY', '')")
            ->toContain("Env::list('URL_SIGNING_PREVIOUS_KEYS', [])");
    });

    it('reads the signing settings through RoutingConfig', function (): void {
        $config = urlSignerConfig([
            'routing.signing.previous_keys' => [SIGNER_TEST_OLD_KEY],
            'routing.signing.ignored_parameters' => ['utm_source'],
        ]);

        expect($config->signingKey())->toBe(SIGNER_TEST_KEY)
            ->and($config->signingPreviousKeys())->toBe([SIGNER_TEST_OLD_KEY])
            ->and($config->signingIgnoredParameters())->toBe(['utm_source']);
    });
});
