<?php

declare(strict_types=1);

use Marko\Debugbar\Support\Redactor;

it('treats cookie headers as sensitive', function (): void {
    $redactor = new Redactor();

    expect($redactor->isSensitiveKey('Cookie'))->toBeTrue()
        ->and($redactor->isSensitiveKey('Set-Cookie'))->toBeTrue()
        ->and($redactor->isSensitiveKey('Accept'))->toBeFalse();
});

it('masks every cookie value but keeps the cookie names', function (): void {
    expect((new Redactor())->header('Cookie', 'marko_session=abc123; remember_me=xyz; theme=dark'))
        ->toBe('marko_session=[masked]; remember_me=[masked]; theme=[masked]');
});

it('masks the Set-Cookie value but keeps its attributes', function (): void {
    expect((new Redactor())->headerLine('Set-Cookie: marko_session=abc123; Path=/; HttpOnly'))
        ->toBe('Set-Cookie: marko_session=[masked]; Path=/; HttpOnly');
});

it('masks other sensitive header lines entirely and leaves the rest alone', function (): void {
    $redactor = new Redactor();

    expect($redactor->headerLine('X-Api-Key: live-key'))->toBe('X-Api-Key: [masked]')
        ->and($redactor->headerLine('Content-Type: text/html'))->toBe('Content-Type: text/html');
});

it('recursively masks nested sensitive keys', function (): void {
    expect((new Redactor())->redact(['user' => ['id' => 1, 'password' => 'hunter2'], 'api_token' => 'abc']))
        ->toBe(['user' => ['id' => 1, 'password' => '[masked]'], 'api_token' => '[masked]']);
});

it('masks sensitive query-string values inside a uri', function (): void {
    $redactor = new Redactor();

    expect($redactor->uri('/reset?token=abc123&page=2#top'))->toBe('/reset?token=[masked]&page=2#top')
        ->and($redactor->uri('/dashboard?tab=debug'))->toBe('/dashboard?tab=debug')
        ->and($redactor->uri('/plain'))->toBe('/plain');
});

it('masks secret-looking binding values and keeps ordinary values readable', function (): void {
    $hex32 = 'a3f9c1e7b2d4086f5a1c9e3b7d2f4a60';
    $sessionId = 'q3k9v1m7a2t8r4u6b0c5d1e7f3';
    $hex64 = str_repeat('a1b2c3d4', 8);
    $hash = '$2y$10$N9qo8uLOickgx2ZMRZoMyeIjZAgcfl7p92ldGxad68LJZdL17lhWy';
    $base64 = 'Ab1+Cd2/Ef3GhIjKlMnOpQ==';
    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln';
    $sentence = 'The quick brown fox jumps over the lazy dog and keeps running far away';

    $masked = (new Redactor())->bindings([
        $hex32,
        $sessionId,
        $hex64,
        $hash,
        $base64,
        $jwt,
        $sentence,
        'password' => 'hunter2',
        'nested' => ['id' => 7, 'remember' => $hex32],
    ]);

    $readable = [
        42,
        1.5,
        null,
        true,
        'ada@example.com',
        '550e8400-e29b-41d4-a716-446655440000',
        'my-first-post-2026',
        'internationalization',
        '2026-11-30 12:00:00',
        'active',
    ];

    expect($masked)->toBe([
        '[masked string(32)]',
        '[masked string(26)]',
        '[masked string(64)]',
        '[masked string('.strlen($hash).')]',
        '[masked string('.strlen($base64).')]',
        '[masked string('.strlen($jwt).')]',
        '[masked string('.strlen($sentence).')]',
        'password' => '[masked]',
        'nested' => ['id' => 7, 'remember' => '[masked string(32)]'],
    ])
        ->and((new Redactor())->bindings($readable))->toBe($readable);
});
