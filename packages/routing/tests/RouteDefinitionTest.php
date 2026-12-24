<?php

declare(strict_types=1);

use Marko\Routing\RouteDefinition;

it('RouteDefinition stores HTTP method', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts',
        'PostController',
        'index',
    );

    expect($route->method)->toBe('GET');
});

it('RouteDefinition stores path pattern', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts/{id}',
        'PostController',
        'show',
    );

    expect($route->path)->toBe('/posts/{id}');
});

it('RouteDefinition stores controller class name', function () {
    $route = new RouteDefinition(
        'POST',
        '/posts',
        'App\\Http\\Controllers\\PostController',
        'store',
    );

    expect($route->controller)->toBe('App\\Http\\Controllers\\PostController');
});

it('RouteDefinition stores method name', function () {
    $route = new RouteDefinition(
        'PUT',
        '/posts/{id}',
        'PostController',
        'update',
    );

    expect($route->action)->toBe('update');
});

it('RouteDefinition stores middleware array', function () {
    $route = new RouteDefinition(
        'DELETE',
        '/posts/{id}',
        'PostController',
        'destroy',
        ['AuthMiddleware', 'LoggingMiddleware'],
    );

    expect($route->middleware)->toBe(['AuthMiddleware', 'LoggingMiddleware']);
});

it('RouteDefinition extracts parameter names from path', function () {
    $route = new RouteDefinition(
        'GET',
        '/users/{userId}/posts/{postId}',
        'PostController',
        'show',
    );

    expect($route->parameters)->toBe(['userId', 'postId']);
});

it('RouteDefinition with path /posts/{id} has parameter id', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts/{id}',
        'PostController',
        'show',
    );

    expect($route->parameters)->toBe(['id']);
});

it('RouteDefinition with path /posts/{id}/comments/{commentId} has parameters id and commentId', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts/{id}/comments/{commentId}',
        'CommentController',
        'show',
    );

    expect($route->parameters)->toBe(['id', 'commentId']);
});

it('RouteDefinition with no parameters has empty parameter array', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts',
        'PostController',
        'index',
    );

    expect($route->parameters)->toBe([]);
});

it('RouteDefinition generates regex pattern for matching', function () {
    $route = new RouteDefinition(
        'GET',
        '/posts/{id}',
        'PostController',
        'show',
    );

    expect($route->regex)->toBe('#^/posts/(?P<id>[^/]+)$#')
        ->and(preg_match($route->regex, '/posts/123'))->toBe(1)
        ->and(preg_match($route->regex, '/posts/'))->toBe(0)
        ->and(preg_match($route->regex, '/users/123'))->toBe(0);
});

it('RouteDefinition is readonly', function () {
    $reflection = new ReflectionClass(RouteDefinition::class);

    expect($reflection->isReadOnly())->toBeTrue();
});

describe('specificity', function (): void {
    it('marks a route without parameters as static', function (): void {
        $static = new RouteDefinition(
            'GET',
            '/shows/live',
            'ShowController',
            'live',
        );
        $dynamic = new RouteDefinition(
            'GET',
            '/shows/{id}',
            'ShowController',
            'show',
        );

        expect($static->isStatic)->toBeTrue()
            ->and($dynamic->isStatic)->toBeFalse();
    });

    it('counts static segments and static prefix length for dynamic routes', function (): void {
        $route = new RouteDefinition('GET', '/api/users/{id}/posts', 'C', 'a');
        $mixed = new RouteDefinition('GET', '/files/report.{ext}', 'C', 'a');

        expect($route->staticSegmentCount)->toBe(3)
            ->and($route->staticPrefixLength)->toBe(strlen('/api/users/'))
            ->and($mixed->staticSegmentCount)->toBe(1)
            ->and($mixed->staticPrefixLength)->toBe(strlen('/files/report.'));
    });
});
