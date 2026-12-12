<?php

declare(strict_types=1);

use Marko\Routing\Exceptions\CookieException;
use Marko\Routing\Http\Cookie;
use Time\Duration;

it('renders name and value as a set-cookie string', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123');

    expect($cookie->toSetCookieString())->toBe('session_id=abc123');
});

it('renders the path attribute when provided', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', path: '/');

    expect($cookie->toSetCookieString())->toBe('session_id=abc123; Path=/');
});

it('renders the domain attribute when provided', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', domain: 'example.com');

    expect($cookie->toSetCookieString())->toBe('session_id=abc123; Domain=example.com');
});

it('renders expires as an rfc 7231 formatted date', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', expires: 1704067200);

    expect($cookie->toSetCookieString())->toBe('session_id=abc123; Expires=Mon, 01 Jan 2024 00:00:00 GMT');
});

it('omits the expires attribute entirely for a browser session cookie', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', expires: 0);

    expect($cookie->toSetCookieString())->toBe('session_id=abc123');
});

it('renders secure and httponly flags only when enabled', function (): void {
    $enabled = new Cookie(name: 'session_id', value: 'abc123', secure: true, httpOnly: true);
    $disabled = new Cookie(name: 'session_id', value: 'abc123');

    expect($enabled->toSetCookieString())->toBe('session_id=abc123; Secure; HttpOnly')
        ->and($disabled->toSetCookieString())->toBe('session_id=abc123');
});

it('renders the samesite attribute when provided', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', sameSite: 'Lax');

    expect($cookie->toSetCookieString())->toBe('session_id=abc123; SameSite=Lax');
});

it('encodes a value containing characters that are illegal in a set-cookie header', function (): void {
    $cookie = new Cookie(name: 'data', value: 'a; b');

    expect($cookie->toSetCookieString())->toBe('data=a%3B%20b');
});

it('throws when the cookie name contains an invalid character', function (): void {
    expect(fn (): Cookie => new Cookie(name: 'sess ion', value: 'abc123'))
        ->toThrow(CookieException::class);
});

it('throws when samesite is none without the secure flag', function (): void {
    expect(fn (): Cookie => new Cookie(name: 'session_id', value: 'abc123', sameSite: 'None'))
        ->toThrow(CookieException::class);
});

it('exposes the name path and domain used to identify a cookie', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123', path: '/admin', domain: 'example.com');

    expect($cookie->name())->toBe('session_id')
        ->and($cookie->path())->toBe('/admin')
        ->and($cookie->domain())->toBe('example.com');
});

it('defaults path and domain to null when not provided', function (): void {
    $cookie = new Cookie(name: 'session_id', value: 'abc123');

    expect($cookie->path())->toBeNull()
        ->and($cookie->domain())->toBeNull();
});

it('exposes the raw value, expiry and flags it was built with', function (): void {
    $cookie = new Cookie(
        name: 'locale',
        value: 'nl nl',
        expires: 1_700_000_000,
        secure: true,
        httpOnly: true,
        sameSite: 'Strict',
    );

    expect($cookie->value())->toBe('nl nl')
        ->and($cookie->expires())->toBe(1_700_000_000)
        ->and($cookie->secure())->toBeTrue()
        ->and($cookie->httpOnly())->toBeTrue()
        ->and($cookie->sameSite())->toBe('Strict');
});

it('defaults to an empty value, no expiry and no flags', function (): void {
    $cookie = new Cookie(name: 'locale');

    expect($cookie->value())->toBe('')
        ->and($cookie->expires())->toBeNull()
        ->and($cookie->secure())->toBeFalse()
        ->and($cookie->httpOnly())->toBeFalse()
        ->and($cookie->sameSite())->toBeNull();
});

it('returns the max age it was given as a Duration', function (): void {
    $cookie = new Cookie(name: 'remember', value: 'r', maxAge: Duration::fromSeconds(2592000));

    expect($cookie->maxAge())->toEqual(Duration::fromSeconds(2592000));
});

it('defaults max age to null and emits no Max-Age attribute', function (): void {
    $cookie = new Cookie(name: 'remember', value: 'r');

    expect($cookie->maxAge())->toBeNull()
        ->and($cookie->toSetCookieString())->not->toContain('Max-Age');
});

it('emits Max-Age after Expires in the Set-Cookie string', function (): void {
    $cookie = new Cookie(
        name: 'remember',
        value: 'r',
        expires: 1704067200,
        path: '/',
        maxAge: Duration::fromSeconds(3600),
    );

    expect($cookie->toSetCookieString())
        ->toBe('remember=r; Expires=Mon, 01 Jan 2024 00:00:00 GMT; Max-Age=3600; Path=/');
});

it('writes Max-Age in whole seconds from a Duration', function (): void {
    $cookie = new Cookie(name: 'remember', maxAge: Duration::fromMinutes(90));

    expect($cookie->toSetCookieString())->toBe('remember=; Max-Age=5400');
});

it('rounds a sub-second max age up to one second', function (): void {
    $cookie = new Cookie(name: 'remember', maxAge: Duration::fromMilliseconds(200));

    expect($cookie->toSetCookieString())->toBe('remember=; Max-Age=1');
});

it('writes Max-Age=0 for a zero Duration', function (): void {
    $cookie = new Cookie(name: 'remember', maxAge: Duration::fromSeconds(0));

    expect($cookie->toSetCookieString())->toBe('remember=; Max-Age=0');
});

it('writes Max-Age=0 for a negative Duration', function (): void {
    $negative = Duration::fromSeconds(60)->negate();
    $cookie = new Cookie(name: 'remember', maxAge: $negative);

    expect($cookie->maxAge())->toEqual($negative)
        ->and($cookie->toSetCookieString())->toBe('remember=; Max-Age=0');
});

it('does not derive an Expires attribute from max age', function (): void {
    $cookie = new Cookie(name: 'remember', value: 'r', maxAge: Duration::fromSeconds(3600));

    expect($cookie->toSetCookieString())->toBe('remember=r; Max-Age=3600');
});
