<?php

declare(strict_types=1);

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\DevAi\Guidelines\GuidelinesAggregator;

function aggregatePackageGuidelines(
    string $package,
): string {
    $module = new ModuleInfo(
        name: "marko/$package",
        path: dirname(__DIR__, 5) . "/packages/$package",
        namespace: '',
    );
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $walker = new class ($module) extends ModuleWalker
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(private readonly ModuleInfo $module) {}

        public function walk(): array
        {
            return [$this->module];
        }
    };
    $aggregator = new GuidelinesAggregator($walker);

    return $aggregator->aggregate()["marko/$package"] ?? '';
}

dataset('package guidelines', [
    'routing' => ['routing', ['#[FromBody]', '#[FromQuery]', '#[FromInput]', 'UrlGeneratorInterface', 'RedirectorInterface', '#[Middleware]']],
    'database' => ['database', ['#[BindEntity', 'findOrFail()', 'increment()', 'Sql::expr()', 'saveIf()', 'EntityFactory']],
    'authentication' => ['authentication', ['#[CurrentUser]']],
    'session' => ['session', ['MessageResponderInterface']],
    'ratelimiter' => ['ratelimiter', ['#[RateLimit]']],
    'view' => ['view', ['route(']],
    'vite' => ['vite', ['vite(', 'vite_asset()']],
    'testing' => ['testing', ['TestClient', 'actingAs(', 'withCsrfToken()']],
]);

it('aggregates the guidelines a package ships', function (string $package, array $names): void {
    expect(aggregatePackageGuidelines($package))->toContain(...$names);
})->with('package guidelines');

it('keeps the guidelines of a package short', function (string $package): void {
    expect(substr_count(aggregatePackageGuidelines($package), "\n"))->toBeLessThanOrEqual(12);
})->with(['routing', 'database', 'authentication', 'session', 'ratelimiter', 'view', 'vite', 'testing']);
