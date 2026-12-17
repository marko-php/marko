<?php

declare(strict_types=1);

use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\ActiveRequest;
use Marko\Routing\Http\Request;
use Marko\Routing\Redirector;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RoutingConfig;
use Marko\Routing\UrlGenerator;
use Marko\Session\Exceptions\SessionException;
use Marko\Session\Flash\MessageResponder;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;

/**
 * @return array{responder: MessageResponder, session: FakeSession}
 */
function messageResponder(
    ?string $accept = 'text/html',
): array {
    $collection = new RouteCollection();
    $collection->add(
        new RouteDefinition(
            method: 'GET',
            path: '/shows/{id:\d+}',
            controller: 'C',
            action: 'show',
            name: 'shows.show',
        ),
    );

    $session = new FakeSession();
    $session->arm();

    $activeRequest = new ActiveRequest();

    if ($accept !== null) {
        $activeRequest->begin(new Request(server: ['HTTP_ACCEPT' => $accept]));
    }

    return [
        'responder' => new MessageResponder(
            redirector: new Redirector(
                urlGenerator: new UrlGenerator(
                    routeCollection: $collection,
                    routingConfig: new RoutingConfig(new FakeConfigRepository(['routing.url' => ''])),
                ),
            ),
            session: $session,
            activeRequest: $activeRequest,
        ),
        'session' => $session,
    ];
}

describe('MessageResponder', function (): void {
    it('flashes the message and redirects with 303 for a browser', function (): void {
        ['responder' => $responder, 'session' => $session] = messageResponder();

        $response = $responder->success('Saved.', 'shows.show', ['id' => 42]);

        expect($response->statusCode())->toBe(303)
            ->and($response->headers())->toBe(['Location' => '/shows/42'])
            ->and($session->flash()->get('success'))->toBe(['Saved.']);
    });

    it('returns the message as JSON for a client that wants JSON', function (): void {
        ['responder' => $responder, 'session' => $session] = messageResponder('application/json');

        $response = $responder->success('Saved.', 'shows.show', ['id' => 42]);

        expect($response->statusCode())->toBe(200)
            ->and($response->body())->toBe('{"message":"Saved."}')
            ->and($session->started)->toBeFalse();
    });

    it('uses the given status for JSON only', function (): void {
        ['responder' => $api] = messageResponder('application/json');
        ['responder' => $browser] = messageResponder();

        expect($api->success('Created.', 'shows.show', ['id' => 42], 201)->statusCode())->toBe(201)
            ->and($browser->success('Created.', 'shows.show', ['id' => 42], 201)->statusCode())->toBe(303);
    });

    it('throws for an unknown route for browsers and API clients', function (string $accept): void {
        ['responder' => $responder, 'session' => $session] = messageResponder($accept);

        expect(fn () => $responder->success('Saved.', 'missing'))->toThrow(UrlGenerationException::class)
            ->and($session->flash()->all())->toBeEmpty();
    })->with(['browser' => ['text/html'], 'API client' => ['application/json']]);

    it('throws when no request is being handled', function (): void {
        ['responder' => $responder, 'session' => $session] = messageResponder(null);

        expect(fn () => $responder->success('Saved.', 'shows.show', ['id' => 42]))->toThrow(
            SessionException::class,
            'no HTTP request',
        )
            ->and($session->flash()->all())->toBeEmpty();
    });

    it('accepts a type of its own', function (): void {
        ['responder' => $responder, 'session' => $session] = messageResponder();

        $responder->message('warning', 'Careful.', 'shows.show', ['id' => 42]);

        expect($session->flash()->get('warning'))->toBe(['Careful.']);
    });

    it('flashes success, info and error under their own type', function (): void {
        ['responder' => $browser, 'session' => $session] = messageResponder();
        ['responder' => $api] = messageResponder('application/json');

        $browser->success('Saved.', 'shows.show', ['id' => 42]);
        $browser->info('Heads up.', 'shows.show', ['id' => 42]);
        $browser->error('Broken.', 'shows.show', ['id' => 42]);

        expect($session->flash()->get('success'))->toBe(['Saved.'])
            ->and($session->flash()->get('info'))->toBe(['Heads up.'])
            ->and($session->flash()->get('error'))->toBe(['Broken.'])
            ->and($api->info('Heads up.', 'shows.show', ['id' => 42])->statusCode())->toBe(200)
            ->and($api->error('Broken.', 'shows.show', ['id' => 42])->statusCode())->toBe(422);
    });
});
