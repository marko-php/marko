<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Mcp\Exceptions\McpException;
use Marko\Mcp\Tests\Fixtures\RecordingConnectionFactory;
use Marko\Mcp\Tools\Runtime\Adapters\QueryConnectionFactory;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @param array<string, mixed> $config
 */
function queryConnectionFactory(
    RecordingConnectionFactory $connectionFactory,
    array $config = [],
): QueryConnectionFactory {
    return new QueryConnectionFactory(
        connectionFactory: $connectionFactory,
        configRepository: new FakeConfigRepository($config),
        projectPaths: new ProjectPaths('/project/base'),
    );
}

it(
    'builds the dedicated connection from the mcp.database.connection settings with database.timezone and the project base path',
    function (): void {
        $connectionFactory = new RecordingConnectionFactory('sqlite');

        $connection = queryConnectionFactory($connectionFactory, ['database.timezone' => 'Europe/Paris'])->make([
            'driver' => 'sqlite',
            'database' => 'storage/mcp.sqlite',
        ]);

        expect($connection)->toBe($connectionFactory->connection)
            ->and($connectionFactory->config->driver)->toBe('sqlite')
            ->and($connectionFactory->config->database)->toBe('/project/base/storage/mcp.sqlite')
            ->and($connectionFactory->config->timezone->getName())->toBe('Europe/Paris');
    },
);

it('keeps a timezone set in mcp.database.connection over database.timezone', function (): void {
    $connectionFactory = new RecordingConnectionFactory('sqlite');

    queryConnectionFactory($connectionFactory, ['database.timezone' => 'Europe/Paris'])->make([
        'driver' => 'sqlite',
        'database' => 'mcp.sqlite',
        'timezone' => 'Asia/Tokyo',
    ]);

    expect($connectionFactory->config->timezone->getName())->toBe('Asia/Tokyo');
});

it(
    'throws an McpException naming mcp.database.connection when the setting is not a non-empty array',
    function (mixed $settings): void {
        expect(fn () => queryConnectionFactory(new RecordingConnectionFactory())->make($settings))
            ->toThrow(McpException::class, 'mcp.database.connection');
    },
)->with([
    'a string' => 'pgsql',
    'an empty array' => [[]],
    'null' => null,
]);

it(
    'throws an McpException naming mcp.database.connection when a required connection key is missing',
    function (): void {
        expect(fn () => queryConnectionFactory(new RecordingConnectionFactory())->make([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'username' => 'mcp_readonly',
            'password' => 'secret',
        ]))->toThrow(McpException::class, 'mcp.database.connection');
    },
);

it(
    'throws an McpException naming mcp.database.connection when a connection value has the wrong type',
    function (): void {
        expect(fn () => queryConnectionFactory(new RecordingConnectionFactory())->make([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 'not-a-port',
            'database' => 'app',
            'username' => 'mcp_readonly',
            'password' => 'secret',
        ]))->toThrow(McpException::class, 'mcp.database.connection');
    },
);

it(
    'throws an McpException when the mcp.database.connection driver does not match the installed database driver',
    function (): void {
        expect(fn () => queryConnectionFactory(new RecordingConnectionFactory('mysql'))->make([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'username' => 'mcp_readonly',
            'password' => 'secret',
        ]))->toThrow(McpException::class, "'pgsql' does not match the installed database driver 'mysql'");
    },
);

function messagesOf(
    Throwable $exception,
): string {
    $messages = '';

    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $messages .= $current->getMessage();

        if ($current instanceof McpException) {
            $messages .= $current->getContext() . $current->getSuggestion();
        }
    }

    return $messages;
}

/**
 * Everything a failing make() call exposes about the password: message, context, suggestion, and the same of
 * every previous exception, plus the stack-trace arguments of each.
 */
function exposedByFailure(
    Throwable $exception,
): string {
    $exposed = messagesOf($exception);

    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        foreach ($current->getTrace() as $frame) {
            // Frames from the test body upwards hold the test runner's object graph, not code under test.
            if (str_starts_with($frame['function'], '{closure')) {
                break;
            }

            $exposed .= var_export($frame['args'] ?? [], true);
        }
    }

    return $exposed;
}

/**
 * @param array<string, mixed> $settings
 */
function failureOf(
    RecordingConnectionFactory $connectionFactory,
    #[SensitiveParameter] array $settings,
): McpException {
    try {
        queryConnectionFactory($connectionFactory)->make($settings);
    } catch (McpException $exception) {
        return $exception;
    }

    throw new LogicException('make() was expected to fail');
}

it('never includes the configured password in a mcp.database.connection error', function (): void {
    $password = 's3cret-mcp-probe';
    $settings = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'username' => 'mcp_readonly',
        'password' => $password,
    ];
    $missingKey = failureOf(new RecordingConnectionFactory(), $settings);
    $driverMismatch = failureOf(new RecordingConnectionFactory('mysql'), [...$settings, 'database' => 'app']);

    $messages = messagesOf($missingKey) . messagesOf($driverMismatch);

    expect($messages)->toContain('mcp.database.connection')
        ->not->toContain($password);
});

it(
    'keeps the configured password out of the stack-trace arguments of a mcp.database.connection error',
    function (): void {
        $password = 's3cret-mcp-probe';
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $exception = failureOf(new RecordingConnectionFactory(), [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'username' => 'mcp_readonly',
                'password' => $password,
            ]);
            $exposed = exposedByFailure($exception);
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        expect($exposed)->toContain('mcp.database.connection')
            ->not->toContain($password);
    },
);
