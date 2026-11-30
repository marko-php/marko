<?php

declare(strict_types=1);

use Marko\Authentication\Database\Connection\DatabasePrimaryReadScope;
use Marko\Authentication\Database\Tests\Fixtures\SqlitePasswordResetTokenConnection;

it('runs the callback directly on a connection without replicas', function (): void {
    $scope = new DatabasePrimaryReadScope(new SqlitePasswordResetTokenConnection());

    expect($scope->onPrimary(fn (): string => 'result'))->toBe('result')
        ->and($scope->onPrimary(fn (): null => null))->toBeNull();
});
