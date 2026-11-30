<?php

declare(strict_types=1);

/**
 * @param array<string, string> $environment
 * @return array<string, float>
 */
function loadHttpGuzzleConfigWith(
    array $environment,
): array {
    foreach ($environment as $name => $value) {
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
    }

    return require dirname(__DIR__, 2) . '/config/http-guzzle.php';
}

describe('config/http-guzzle.php', function (): void {
    afterEach(function (): void {
        foreach (['GUZZLE_TIMEOUT', 'GUZZLE_CONNECT_TIMEOUT', 'HTTP_GUZZLE_TIMEOUT'] as $name) {
            putenv($name);
            unset($_ENV[$name]);
        }
    });

    it('defaults to a 30 second timeout and a 10 second connect timeout', function (): void {
        $config = require dirname(__DIR__, 2) . '/config/http-guzzle.php';

        expect($config)->toBe([
            'timeout' => 30.0,
            'connect_timeout' => 10.0,
        ]);
    });

    it('reads the Guzzle timeout from GUZZLE_TIMEOUT', function (): void {
        $config = loadHttpGuzzleConfigWith(['GUZZLE_TIMEOUT' => '5']);

        expect($config['timeout'])->toBe(5.0);
    });

    it('reads the Guzzle connect timeout from GUZZLE_CONNECT_TIMEOUT', function (): void {
        $config = loadHttpGuzzleConfigWith(['GUZZLE_CONNECT_TIMEOUT' => '2']);

        expect($config['connect_timeout'])->toBe(2.0);
    });

    it('keeps the default timeout when HTTP_GUZZLE_TIMEOUT is set in the environment', function (): void {
        $config = loadHttpGuzzleConfigWith(['HTTP_GUZZLE_TIMEOUT' => '0']);

        expect($config['timeout'])->toBe(30.0);
    });
});
