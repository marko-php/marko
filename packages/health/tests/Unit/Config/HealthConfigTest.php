<?php

declare(strict_types=1);

use Marko\Health\Checks\DatabaseHealthCheck;
use Marko\Health\Config\HealthConfig;
use Marko\Health\Exceptions\HealthException;
use Marko\Testing\Fake\FakeConfigRepository;

it('throws when health.checks is not a list of class names', function (mixed $value): void {
    $config = new HealthConfig(new FakeConfigRepository(['health.checks' => $value]));

    expect(fn () => $config->getChecks())
        ->toThrow(HealthException::class, 'must be a list of health check class names');
})->with([
    'a string' => [DatabaseHealthCheck::class],
    'a keyed array' => [['database' => DatabaseHealthCheck::class]],
    'a list with an integer' => [[DatabaseHealthCheck::class, 7]],
]);
