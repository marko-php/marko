<?php

declare(strict_types=1);

use Marko\Authentication\AuthenticatableInterface;
use Marko\Broadcasting\Channel;
use Marko\Broadcasting\ChannelRegistry;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Broadcasting\Exceptions\ChannelAuthorizationException;
use Marko\Broadcasting\Mercure\Exceptions\MercureException;
use Marko\Broadcasting\Mercure\Jwt\MercureJwt;
use Marko\Broadcasting\Mercure\MercureConfig;
use Marko\Broadcasting\Mercure\Subscriber\MercureSubscriberToken;
use Marko\Broadcasting\PresenceChannel;
use Marko\Broadcasting\PrivateChannel;
use Marko\Routing\Http\Response;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Time\Duration;

function mercureSubscriberToken(
    string $subscriberJwtKey = 'subscriber-secret',
    string $cookieDomain = '',
    ?FakeClock $clock = null,
    string $topicPrefix = 'https://example.com/',
    string $publicUrl = 'https://example.com/.well-known/mercure',
    ?Duration $subscriberJwtTtl = null,
): MercureSubscriberToken {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub replaces discovery-backed authorization */
    $channelRegistry = new class () extends ChannelRegistry
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct() {}

        public function authorize(
            string $channelName,
            ?AuthenticatableInterface $user,
        ): bool {
            return match ($channelName) {
                'orders.7', 'customers.1{x}', 'customers.1,foo' => $user !== null,
                'orders.8' => false,
                default => throw ChannelAuthorizationException::unknownChannel($channelName),
            };
        }
    };

    return new MercureSubscriberToken(
        mercureJwt: new MercureJwt(),
        mercureConfig: new MercureConfig(
            hubUrl: 'http://caddy/.well-known/mercure',
            publicUrl: $publicUrl,
            subscriberJwtKey: $subscriberJwtKey,
            subscriberJwtTtl: $subscriberJwtTtl ?? Duration::fromSeconds(600),
            topicPrefix: $topicPrefix,
            cookieDomain: $cookieDomain,
        ),
        channelRegistry: $channelRegistry,
        clock: $clock ?? new FakeClock(),
    );
}

/**
 * @return array<string, mixed>
 */
/**
 * A private channel that skips Channel's name validation, standing in for a subclass that
 * overrides the constructor.
 */
function unvalidatedPrivateChannel(
    string $name,
): PrivateChannel {
    return new readonly class ($name) extends PrivateChannel
    {
        /** @noinspection PhpMissingParentConstructorInspection - Deliberately bypasses name validation */
        public function __construct(
            public string $name,
        ) {}
    };
}

function mercureClaims(
    string $token,
): array {
    return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
}

describe('MercureSubscriberToken', function (): void {
    it('includes only authorized private topics in the subscribe claim', function (): void {
        $token = mercureSubscriberToken()->for(
            [new PrivateChannel('orders.7'), new PrivateChannel('orders.8')],
            new FakeAuthenticatable(),
        );

        expect(mercureClaims($token)['mercure'])->toBe(['subscribe' => ['https://example.com/orders.7']]);
    });

    it('excludes public topics from the subscribe claim', function (): void {
        $token = mercureSubscriberToken()->for(['shows.42', new Channel('shows.43')], null);

        expect(mercureClaims($token)['mercure'])->toBe(['subscribe' => []]);
    });

    it('denies private topics to guests when the authorizer requires a user', function (): void {
        $token = mercureSubscriberToken()->for([new PrivateChannel('orders.7')], null);

        expect(mercureClaims($token)['mercure']['subscribe'])->toBeEmpty();
    });

    it('throws for a private channel with no registered authorizer', function (): void {
        expect(fn () => mercureSubscriberToken()->for([new PrivateChannel('invoices.1')], new FakeAuthenticatable()))
            ->toThrow(ChannelAuthorizationException::class);
    });

    it('signs the token with the subscriber key', function (): void {
        $token = mercureSubscriberToken()->for([], null);
        [$header, $payload, $signature] = explode('.', $token);
        $expected = rtrim(
            strtr(base64_encode(hash_hmac('sha256', "$header.$payload", 'subscriber-secret', true)), '+/', '-_'),
            '=',
        );

        expect($signature)->toBe($expected);
    });

    it('sets the subscriber jwt exp claim to now plus the ttl Duration in whole seconds', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $token = mercureSubscriberToken(clock: $clock, subscriberJwtTtl: Duration::fromSeconds(90))
            ->for([new PrivateChannel('orders.7')], new FakeAuthenticatable());

        expect(mercureClaims($token)['exp'])->toBe(1767268800 + 90);
    });

    it('issues the same subscriber JWT as before the upgrade for the same inputs', function (): void {
        // Issued by the pre-Duration code: key subscriber-secret, ttl 600, clock 2026-01-01 12:00:00 UTC.
        $issuedBeforeUpgrade = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJtZXJjdXJlIjp7InN1YnNjcmliZSI6WyJodHRwczovL2V4YW1wbGUuY29tL29yZGVycy43Il19LCJleHAiOjE3NjcyNjk0MDB9.yYwBVG2qZN3nZcK4sULfbZJn5l4a90ZB2JR2A-dK2B8';

        $token = mercureSubscriberToken(clock: new FakeClock('2026-01-01 12:00:00 UTC'))
            ->for([new PrivateChannel('orders.7')], new FakeAuthenticatable());

        expect($token)->toBe($issuedBeforeUpgrade)
            ->and(mercureClaims($token)['exp'])->toBe(1767269400);
    });

    it('keeps the exp claim an integer when the jwt ttl has a fraction of a second', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $token = mercureSubscriberToken(clock: $clock, subscriberJwtTtl: Duration::fromMilliseconds(1500))
            ->for([new PrivateChannel('orders.7')], new FakeAuthenticatable());

        expect(mercureClaims($token)['exp'])->toBe(1767268800 + 2);
    });

    it('sets the subscriber JWT exp from the injected clock', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $claims = mercureClaims(mercureSubscriberToken(clock: $clock)->for([], null));

        expect($claims['exp'])->toBe(1767268800 + 600);
    });

    it('sets the authorization cookie expiry from the injected clock', function (): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $response = mercureSubscriberToken(clock: $clock)->withAuthorizationCookie(
            new Response('ok'),
            [new PrivateChannel('orders.7')],
            new FakeAuthenticatable(),
        );

        expect($response->cookies()[0]->expires())->toBe(1767268800 + 600);
    });

    it('throws when no subscriber key is configured', function (): void {
        expect(fn () => mercureSubscriberToken(subscriberJwtKey: '')->for([], null))
            ->toThrow(MercureException::class, 'No Mercure subscriber JWT key is configured');
    });

    it('sets the mercureAuthorization cookie on the response', function (): void {
        $response = mercureSubscriberToken(cookieDomain: 'example.com')->withAuthorizationCookie(
            new Response('ok'),
            [new PrivateChannel('orders.7')],
            new FakeAuthenticatable(),
        );

        $cookieLine = array_find(
            $response->headerLines(),
            fn (string $line): bool => str_starts_with($line, 'Set-Cookie: mercureAuthorization='),
        );

        expect($response->cookies())->toHaveCount(1)
            ->and($response->cookies()[0]->name())->toBe('mercureAuthorization')
            ->and($response->cookies()[0]->path())->toBe('/.well-known/mercure')
            ->and($response->cookies()[0]->domain())->toBe('example.com')
            ->and($cookieLine)->toContain('HttpOnly')
            ->toContain('Secure')
            ->toContain('SameSite=Strict');
    });

    it('reads the cookie path from a hub URL given as a path', function (): void {
        $response = mercureSubscriberToken(publicUrl: '/.well-known/mercure')->withAuthorizationCookie(
            new Response('ok'),
            [],
            null,
        );

        expect($response->cookies()[0]->path())->toBe('/.well-known/mercure');
    });

    it('scopes the cookie to the root when the hub URL has no path', function (): void {
        $response = mercureSubscriberToken(publicUrl: 'https://hub.example.com')->withAuthorizationCookie(
            new Response('ok'),
            [],
            null,
        );

        expect($response->cookies()[0]->path())->toBe('/');
    });

    it('throws when the hub public URL cannot be parsed', function (): void {
        expect(fn () => mercureSubscriberToken(publicUrl: 'https://exa mple.com/hub')->withAuthorizationCookie(
            new Response('ok'),
            [],
            null,
        ))->toThrow(MercureException::class, 'not a valid URL');
    });

    it('throws when the hub public URL has no http or https scheme', function (): void {
        expect(
            fn () => mercureSubscriberToken(publicUrl: 'localhost:8080/.well-known/mercure')->withAuthorizationCookie(
                new Response('ok'),
                [],
                null,
            ),
        )->toThrow(MercureException::class, 'not a valid URL');
    });

    it('scopes the cookie to the path a browser requests for the hub URL', function (): void {
        $response = mercureSubscriberToken(publicUrl: 'https://example.com/hub/../.well-known/mercure')
            ->withAuthorizationCookie(
                new Response('ok'),
                [],
                null,
            );

        expect($response->cookies()[0]->path())->toBe('/.well-known/mercure');
    });

    it('builds the subscribe url with one topic parameter per channel', function (): void {
        $url = mercureSubscriberToken()->subscribeUrl(['shows.42', new PrivateChannel('orders.7')]);

        expect($url)->toBe(
            'https://example.com/.well-known/mercure'
            . '?topic=https%3A%2F%2Fexample.com%2Fshows.42'
            . '&topic=https%3A%2F%2Fexample.com%2Forders.7',
        );
    });

    it('refuses to sign a topic containing URI-template characters', function (string $name): void {
        expect(fn () => mercureSubscriberToken()->for([unvalidatedPrivateChannel($name)], new FakeAuthenticatable()))
            ->toThrow(MercureException::class, 'not a safe Mercure topic');
    })->with([
        'URI template' => ['customers.1{x}'],
        'comma list' => ['customers.1,foo'],
    ]);

    it('refuses to issue a token when the topic prefix contains URI-template characters', function (): void {
        expect(fn () => mercureSubscriberToken(topicPrefix: 'https://example.com/{tenant}/')->for(
            [new PrivateChannel('orders.7')],
            new FakeAuthenticatable(),
        ))->toThrow(MercureException::class, 'not a safe Mercure topic');
    });

    it('refuses to build a subscribe url for a topic containing URI-template characters', function (): void {
        expect(fn () => mercureSubscriberToken()->subscribeUrl([unvalidatedPrivateChannel('customers.{id}')]))
            ->toThrow(MercureException::class, 'not a safe Mercure topic');
    });

    it('throws a clear exception when issuing a subscriber token for a presence channel', function (): void {
        expect(fn () => mercureSubscriberToken()->for([new PresenceChannel('room.1')], new FakeAuthenticatable(id: 7)))
            ->toThrow(BroadcastException::class, "Presence channel 'room.1' is not supported by Mercure.");
    });

    it('throws a clear exception when building a subscribe url for a presence channel', function (): void {
        expect(fn () => mercureSubscriberToken()->subscribeUrl(['shows.42', new PresenceChannel('room.1')]))
            ->toThrow(BroadcastException::class, "Presence channel 'room.1' is not supported by Mercure.");
    });
});
