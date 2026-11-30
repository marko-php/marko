<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Config;

describe('roadrunner config file', function (): void {
    it('defaults the maximum request size to 16 megabytes', function (): void {
        $config = require dirname(__DIR__, 2) . '/config/roadrunner.php';

        expect($config['max_request_size'])->toBe(16);
    });
});
