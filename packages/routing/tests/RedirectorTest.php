<?php

declare(strict_types=1);

use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;
use Marko\Routing\Redirector;
use Marko\Routing\RedirectorInterface;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RoutingConfig;
use Marko\Routing\UrlGenerator;
use Marko\Testing\Fake\FakeConfigRepository;

function redirector(): Redirector
{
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

    return new Redirector(
        urlGenerator: new UrlGenerator(
            routeCollection: $collection,
            routingConfig: new RoutingConfig(new FakeConfigRepository(['routing.url' => ''])),
        ),
    );
}

describe('Redirector', function (): void {
    it('redirects to a named route with 303', function (): void {
        $response = redirector()->toRoute('shows.show', ['id' => 42, 'page' => 2]);

        expect($response)->toBeInstanceOf(Response::class)
            ->and($response->statusCode())->toBe(303)
            ->and($response->headers())->toBe(['Location' => '/shows/42?page=2']);
    });

    it('redirects with an explicit status', function (): void {
        $response = redirector()->toRoute('shows.show', ['id' => 42], 302);

        expect($response->statusCode())->toBe(302)
            ->and($response->headers())->toBe(['Location' => '/shows/42']);
    });

    it('throws for an unknown route name', function (): void {
        expect(fn () => redirector()->toRoute('missing'))->toThrow(UrlGenerationException::class);
    });

    it('binds the redirector in module.php', function (): void {
        $module = require dirname(__DIR__) . '/module.php';

        expect($module['singletons'])->toMatchArray([RedirectorInterface::class => Redirector::class]);
    });
});
