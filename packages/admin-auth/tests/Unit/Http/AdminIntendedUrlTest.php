<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Unit\Http;

use Marko\AdminAuth\Http\AdminIntendedUrl;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeSession;

/**
 * A GET request for the given path and query.
 */
function intendedUrlRequest(
    string $uri,
): Request {
    return new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri]);
}

/**
 * The frontend and the admin service on one started session.
 *
 * @return array{session: FakeSession, frontend: IntendedUrl, admin: AdminIntendedUrl}
 */
function intendedUrlsOnOneSession(): array
{
    $session = new FakeSession();
    $session->start();

    return [
        'session' => $session,
        'frontend' => new IntendedUrl($session),
        'admin' => new AdminIntendedUrl($session),
    ];
}

it('never returns an admin URL to a frontend login', function (): void {
    ['session' => $session, 'frontend' => $frontend, 'admin' => $admin] = intendedUrlsOnOneSession();

    $admin->remember(intendedUrlRequest('/admin/posts?page=2'));

    expect($frontend->pull('/home'))->toBe('/home')
        ->and($session->get(AdminIntendedUrl::SESSION_KEY))->toBe('/admin/posts?page=2');
});

it('never returns a frontend URL to an admin login', function (): void {
    ['session' => $session, 'frontend' => $frontend, 'admin' => $admin] = intendedUrlsOnOneSession();

    $frontend->remember(intendedUrlRequest('/orders?page=2'));

    expect($admin->pull('/admin'))->toBe('/admin')
        ->and($session->get(IntendedUrl::SESSION_KEY))->toBe('/orders?page=2');
});
