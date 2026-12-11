<?php

declare(strict_types=1);

use Marko\Routing\RouteDefinition;

it('RouteDefinition stores HTTP method', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts',
        controller: 'PostController',
        action: 'index',
    );

    expect($route->method)->toBe('GET');
});

it('RouteDefinition stores path pattern', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts/{id}',
        controller: 'PostController',
        action: 'show',
    );

    expect($route->path)->toBe('/posts/{id}');
});

it('RouteDefinition stores controller class name', function (): void {
    $route = new RouteDefinition(
        method: 'POST',
        path: '/posts',
        controller: 'App\\Http\\Controllers\\PostController',
        action: 'store',
    );

    expect($route->controller)->toBe('App\\Http\\Controllers\\PostController');
});

it('RouteDefinition stores method name', function (): void {
    $route = new RouteDefinition(
        method: 'PUT',
        path: '/posts/{id}',
        controller: 'PostController',
        action: 'update',
    );

    expect($route->action)->toBe('update');
});

it('RouteDefinition stores middleware array', function (): void {
    $route = new RouteDefinition(
        method: 'DELETE',
        path: '/posts/{id}',
        controller: 'PostController',
        action: 'destroy',
        middleware: ['AuthMiddleware', 'LoggingMiddleware'],
    );

    expect($route->middleware)->toBe(['AuthMiddleware', 'LoggingMiddleware']);
});

it('RouteDefinition extracts parameter names from path', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/users/{userId}/posts/{postId}',
        controller: 'PostController',
        action: 'show',
    );

    expect($route->parameters)->toBe(['userId', 'postId']);
});

it('RouteDefinition with path /posts/{id} has parameter id', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts/{id}',
        controller: 'PostController',
        action: 'show',
    );

    expect($route->parameters)->toBe(['id']);
});

it('RouteDefinition with path /posts/{id}/comments/{commentId} has parameters id and commentId', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts/{id}/comments/{commentId}',
        controller: 'CommentController',
        action: 'show',
    );

    expect($route->parameters)->toBe(['id', 'commentId']);
});

it('RouteDefinition with no parameters has empty parameter array', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts',
        controller: 'PostController',
        action: 'index',
    );

    expect($route->parameters)->toBe([]);
});

it('RouteDefinition generates regex pattern for matching', function (): void {
    $route = new RouteDefinition(
        method: 'GET',
        path: '/posts/{id}',
        controller: 'PostController',
        action: 'show',
    );

    expect($route->regex)->toBe('#^/posts/(?P<id>[^/]+)$#')
        ->and(preg_match($route->regex, '/posts/123'))->toBe(1)
        ->and(preg_match($route->regex, '/posts/'))->toBe(0)
        ->and(preg_match($route->regex, '/users/123'))->toBe(0);
});

it('RouteDefinition is readonly', function (): void {
    $reflection = new ReflectionClass(RouteDefinition::class);

    expect($reflection->isReadOnly())->toBeTrue();
});

describe('specificity', function (): void {
    it('marks a route without parameters as static', function (): void {
        $static = new RouteDefinition(
            method: 'GET',
            path: '/shows/live',
            controller: 'ShowController',
            action: 'live',
        );
        $dynamic = new RouteDefinition(
            method: 'GET',
            path: '/shows/{id}',
            controller: 'ShowController',
            action: 'show',
        );

        expect($static->isStatic)->toBeTrue()
            ->and($dynamic->isStatic)->toBeFalse();
    });

    it('counts static segments and static prefix length for dynamic routes', function (): void {
        $route = new RouteDefinition(method: 'GET', path: '/api/users/{id}/posts', controller: 'C', action: 'a');
        $mixed = new RouteDefinition(method: 'GET', path: '/files/report.{ext}', controller: 'C', action: 'a');

        expect($route->staticSegmentCount)->toBe(3)
            ->and($route->staticPrefixLength)->toBe(strlen('/api/users/'))
            ->and($mixed->staticSegmentCount)->toBe(1)
            ->and($mixed->staticPrefixLength)->toBe(strlen('/files/report.'));
    });
});
