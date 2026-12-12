<?php

declare(strict_types=1);

use Marko\RateLimiter\ClientIpResolver;
use Marko\RateLimiter\Exceptions\ClientIpException;
use Marko\Routing\Http\ForwardedOrigin;
use Marko\Routing\Http\Request;

describe('ClientIpResolver', function (): void {
    it('resolves the address of the request', function (): void {
        $resolver = new ClientIpResolver();
        $direct = new Request(server: [
            'REMOTE_ADDR' => '1.2.3.4',
            'HTTP_X_FORWARDED_FOR' => '9.9.9.9',
        ]);
        $forwarded = new Request(server: ['REMOTE_ADDR' => '10.0.0.1'])
            ->withForwardedOrigin(new ForwardedOrigin(ip: '203.0.113.9'));

        expect($resolver->resolve($direct))->toBe('1.2.3.4')
            ->and($resolver->resolve($forwarded))->toBe('203.0.113.9');
    });

    it('fails closed when the request has no address', function (): void {
        $resolver = new ClientIpResolver();

        expect(fn () => $resolver->resolve(new Request()))
            ->toThrow(ClientIpException::class)
            ->and(fn () => $resolver->resolve(new Request(server: ['REMOTE_ADDR' => ''])))
            ->toThrow(ClientIpException::class);
    });

    it('never returns a shared constant key when the client IP is resolvable', function (): void {
        $resolver = new ClientIpResolver();
        $request = new Request(server: ['REMOTE_ADDR' => '203.0.113.1']);

        $resolved = $resolver->resolve($request);

        expect($resolved)->not->toBe('unknown')
            ->and($resolved)->toBe('203.0.113.1');
    });

    it('derives distinct rate-limit keys for two clients behind different REMOTE_ADDR values', function (): void {
        $resolver = new ClientIpResolver();
        $requestA = new Request(server: ['REMOTE_ADDR' => '1.2.3.4']);
        $requestB = new Request(server: ['REMOTE_ADDR' => '5.6.7.8']);

        expect($resolver->resolve($requestA))->not->toBe($resolver->resolve($requestB))
            ->and($resolver->resolve($requestA))->toBe('1.2.3.4')
            ->and($resolver->resolve($requestB))->toBe('5.6.7.8');
    });
});
