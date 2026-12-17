<?php

declare(strict_types=1);

use Marko\Core\Support\UriReader;

it('reads the components of a valid URL exactly as written', function (): void {
    $uri = UriReader::read('HTTPS://User:pw@Example.COM:8443/a%20b/../%7Ec//d?x=%5B1%5D&y=a+b#top');

    expect($uri)->not->toBeNull()
        ->and($uri->getRawScheme())->toBe('HTTPS')
        ->and($uri->getRawUserInfo())->toBe('User:pw')
        ->and($uri->getRawHost())->toBe('Example.COM')
        ->and($uri->getPort())->toBe(8443)
        ->and($uri->getRawPath())->toBe('/a%20b/../%7Ec//d')
        ->and($uri->getRawQuery())->toBe('x=%5B1%5D&y=a+b')
        ->and($uri->getRawFragment())->toBe('top');
});

it('reads characters that are not valid in a path or query as percent-encoded', function (
    string $url,
    ?string $host,
    string $path,
    ?string $query,
): void {
    $uri = UriReader::read($url);

    expect($uri)->not->toBeNull()
        ->and($uri->getRawHost())->toBe($host)
        ->and($uri->getRawPath())->toBe($path)
        ->and($uri->getRawQuery())->toBe($query);
})->with([
    'bracket in query' => ['/search?filter[a]=1', null, '/search', 'filter%5Ba%5D=1'],
    'space and non-ascii in path' => ['/a b/é', null, '/a%20b/%C3%A9', null],
    'backslash in query' => ['/x?type=App\User', null, '/x', 'type=App%5CUser'],
    'bare percent in query' => ['/sale?off=100%', null, '/sale', 'off=100%25'],
    'valid escape kept, bad one encoded' => ['/a%2Fb?c=%zz', null, '/a%2Fb', 'c=%25zz'],
    'brackets right after the host' => ['https://example.com?a[]=1', 'example.com', '', 'a%5B%5D=1'],
]);

it('never repairs the scheme and host part', function (string $url): void {
    expect(UriReader::read($url))->toBeNull();
})->with([
    'backslash in host' => ['https://example.com\@evil.test/'],
    'space in host' => ['https://exa mple.com/'],
    'non-ascii host' => ['https://exämple.com/'],
    'two at signs' => ['https://a@b@c.com/'],
    'unclosed bracket' => ['https://[::1/'],
    'leading space' => [' https://example.com/'],
]);

it('reads an IPv6 host while encoding the query', function (): void {
    $uri = UriReader::read('http://[::1]:8000/x?a[]=1');

    expect($uri)->not->toBeNull()
        ->and($uri->getRawHost())->toBe('[::1]')
        ->and($uri->getPort())->toBe(8000)
        ->and($uri->getRawQuery())->toBe('a%5B%5D=1');
});

it('returns null for a control character anywhere in the URL', function (string $url): void {
    expect(UriReader::read($url))->toBeNull();
})->with([
    'tab in path' => ["/a\tb"],
    'crlf in path' => ["https://example.com/a\r\nb"],
    'nul in query' => ["https://example.com/?a=\x00"],
    'newline in host' => ["https://exa\nmple.com/"],
    'del in path' => ["/a\x7F"],
]);

it('returns null for a port above 65535 or written with more than five digits', function (string $url): void {
    expect(UriReader::read($url))->toBeNull();
})->with([
    'above 65535' => ['https://example.com:65536/x'],
    'huge' => ['https://example.com:99999999999999999999/x'],
    'six digits' => ['https://example.com:000443/x'],
    'six digits ipv6' => ['https://[::1]:000443/x'],
]);

it('reads a port written with leading zeros within five digits', function (): void {
    expect(UriReader::read('https://example.com:00443/x')?->getPort())->toBe(443);
});

it('returns the scheme and host of a URL as its origin', function (): void {
    expect(UriReader::origin('https://cdn.example.com/a?b=1'))->toBe('https://cdn.example.com');
});

it('returns null for a URL without an origin', function (string $url): void {
    expect(UriReader::origin($url))->toBeNull();
})->with([
    'no scheme' => ['cdn.example.com'],
    'host and port without scheme' => ['localhost:9000'],
    'scheme relative' => ['//example.com/a'],
    'path only' => ['/path'],
    'empty host' => ['https://'],
    'file URL' => ['file:///x'],
    'mailto' => ['mailto:a@b.c'],
    'empty string' => [''],
    'refused by read' => ['https://exa mple.com/'],
]);

it('keeps a port that is not the default of its scheme', function (string $url, string $origin): void {
    expect(UriReader::origin($url))->toBe($origin);
})->with([
    'http dev port' => ['http://localhost:9000/x', 'http://localhost:9000'],
    'ipv6 with port' => ['https://[::1]:8443/a', 'https://[::1]:8443'],
    'websocket scheme' => ['ws://localhost:5173', 'ws://localhost:5173'],
    'https port on http' => ['http://example.com:443', 'http://example.com:443'],
    'http port on https' => ['https://example.com:80', 'https://example.com:80'],
]);

it('leaves the default port out of an origin', function (string $url, string $origin): void {
    expect(UriReader::origin($url))->toBe($origin);
})->with([
    'https default' => ['https://example.com:443/a', 'https://example.com'],
    'http default' => ['http://example.com:80', 'http://example.com'],
    'empty port' => ['https://example.com:', 'https://example.com'],
]);

it('writes the origin in lower case and without user info', function (): void {
    expect(UriReader::origin('HTTPS://User:Pass@CDN.Example.com/a'))->toBe('https://cdn.example.com');
});
