<?php

declare(strict_types=1);

use Marko\Config\EnvFile;
use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Path\ProjectPaths;
use Marko\Encryption\Command\GenerateKeyCommand;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;

const ENCRYPTION_KEY_COMMAND_VARIABLES = ['ENCRYPTION_KEY', 'ENCRYPTION_PREVIOUS_KEYS'];

/**
 * A project directory holding the given .env content.
 */
function encryptionKeyProject(
    string $contents,
): string {
    $directory = sys_get_temp_dir() . '/marko-encryption-key-' . bin2hex(random_bytes(8));
    mkdir($directory);
    file_put_contents($directory . '/.env', $contents);

    return $directory;
}

/**
 * Runs the command against the project and returns its output, which is also
 * set in $written when the command throws.
 *
 * @param list<string> $arguments
 */
function runEncryptionKeyCommand(
    string $directory,
    string $key,
    array $arguments = [],
    ?string &$written = null,
): string {
    $generator = new readonly class ($key) implements EncryptionKeyGeneratorInterface
    {
        public function __construct(
            private string $key,
        ) {}

        public function generate(): string
        {
            return $this->key;
        }

        public function accepts(
            string $key,
        ): bool {
            return strlen($key) === strlen($this->key);
        }
    };
    $command = new GenerateKeyCommand($generator, new EnvFile(new ProjectPaths($directory)));
    $stream = fopen('php://memory', 'r+');

    try {
        $command->execute(
            new Input(['marko', 'encryption:key', ...$arguments], ['write', 'force']),
            new Output($stream),
        );
    } finally {
        rewind($stream);
        $written = stream_get_contents($stream);
        fclose($stream);
    }

    return $written;
}

/**
 * Whether any of the keys appears in the exception's text or in a trace argument.
 *
 * @param list<string> $keys
 */
function encryptionKeyShownBy(
    Throwable $exception,
    array $keys,
): bool {
    $text = $exception->getMessage() . $exception->getTraceAsString();

    if ($exception instanceof MarkoException) {
        $text .= $exception->getContext() . $exception->getSuggestion();
    }

    // Only frames of Marko code: the test's own helper functions hold the keys as arguments
    $frames = array_filter(
        $exception->getTrace(),
        fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Marko\\'),
    );

    foreach ($frames as $frame) {
        foreach ($frame['args'] ?? [] as $argument) {
            if (is_string($argument)) {
                $text .= $argument;
            }
        }
    }

    return array_any($keys, fn (string $key): bool => str_contains($text, $key));
}

beforeEach(function (): void {
    $this->savedEnvironment = [];

    foreach (ENCRYPTION_KEY_COMMAND_VARIABLES as $name) {
        $this->savedEnvironment[$name] = [$_ENV[$name] ?? null, getenv($name)];
        unset($_ENV[$name]);
        putenv($name);
    }
});

afterEach(function (): void {
    foreach ($this->savedEnvironment as $name => [$envValue, $processValue]) {
        unset($_ENV[$name]);
        putenv($name);

        if ($envValue !== null) {
            $_ENV[$name] = $envValue;
        }

        if ($processValue !== false) {
            putenv("$name=$processValue");
        }
    }
});

it('prints only a new key', function (): void {
    $directory = encryptionKeyProject("APP_ENV=local\nENCRYPTION_KEY=\n");

    $output = runEncryptionKeyCommand($directory, 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=');

    expect($output)->toBe("bmV3LWtleS1mb3ItdGhlLXRlc3Q=\n")
        ->and(file_get_contents($directory . '/.env'))->toBe("APP_ENV=local\nENCRYPTION_KEY=\n");
});

it('writes the key to .env and does not print it', function (): void {
    $directory = encryptionKeyProject("APP_ENV=local\nENCRYPTION_KEY=\n");

    $output = runEncryptionKeyCommand($directory, 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=', ['--write']);

    expect(file_get_contents($directory . '/.env'))->toBe(
        "APP_ENV=local\nENCRYPTION_KEY=bmV3LWtleS1mb3ItdGhlLXRlc3Q=\n",
    )
        ->and($output)->not->toContain('bmV3LWtleS1mb3ItdGhlLXRlc3Q=')
        ->toContain('ENCRYPTION_KEY')
        ->toContain($directory . '/.env')
        ->toContain('discovery:cache');
});

it('prints the shared reminders after every write', function (string ...$arguments): void {
    $directory = encryptionKeyProject("ENCRYPTION_KEY=\n");

    $output = runEncryptionKeyCommand($directory, 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=', $arguments);

    foreach (EnvFile::REMINDERS as $reminder) {
        expect($output)->toContain($reminder);
    }
})->with([
    'write' => ['--write'],
    'write and force' => ['--write', '--force'],
]);

it('says that the old key stays valid while it is listed, and to remove a leaked one', function (): void {
    $old = 'b2xkLWtleS1zZWNyZXQtdmFsdWU=';
    $older = 'b2xkZXIta2V5LXNlY3JldC12YWx1ZQ==';
    $new = 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=';
    $directory = encryptionKeyProject("ENCRYPTION_KEY=$old\nENCRYPTION_PREVIOUS_KEYS=$older\n");

    $output = runEncryptionKeyCommand($directory, $new, ['--write', '--force']);

    expect(file_get_contents($directory . '/.env'))->toBe(
        "ENCRYPTION_KEY=$new\nENCRYPTION_PREVIOUS_KEYS=$old,$older\n",
    )
        ->and($output)->not->toContain($old)
        ->not->toContain($older)
        ->not->toContain($new)
        ->toContain('ENCRYPTION_PREVIOUS_KEYS')
        ->not->toContain('no longer accepted')
        ->toContain('stay valid as long as it is listed')
        ->toContain('refuse jobs signed with the new one: restart them')
        ->toContain('If the old key leaked')
        ->toContain('Re-encrypt stored values, then remove it from ENCRYPTION_PREVIOUS_KEYS and restart')
        ->toContain('cannot be decrypted after that')
        ->toContain('discovery:cache');
});

it('refuses --force without --write and prints no key', function (): void {
    $directory = encryptionKeyProject("ENCRYPTION_KEY=\n");
    $exception = null;

    try {
        runEncryptionKeyCommand($directory, 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=', ['--force'], $written);
    } catch (EnvFileException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(EnvFileException::class)
        ->and($exception->getMessage())->toContain('--force')
        ->toContain('encryption:key')
        ->and($exception->getSuggestion())->toContain('--write --force')
        ->and($written)->toBeEmpty()
        ->and(file_get_contents($directory . '/.env'))->toBe("ENCRYPTION_KEY=\n");
});

it('refuses to overwrite an existing key and does not show it', function (): void {
    $directory = encryptionKeyProject("ENCRYPTION_KEY=b2xkLWtleS1zZWNyZXQtdmFsdWU=\n");
    $exception = null;

    try {
        runEncryptionKeyCommand($directory, 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=', ['--write'], $written);
    } catch (EnvFileException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(EnvFileException::class)
        ->and($written)->toBeEmpty()
        ->and($exception->getMessage())->toContain('ENCRYPTION_KEY')
        ->and($exception->getSuggestion())->toContain('--write --force')
        ->and(file_get_contents($directory . '/.env'))->toBe("ENCRYPTION_KEY=b2xkLWtleS1zZWNyZXQtdmFsdWU=\n")
        ->and(
            encryptionKeyShownBy($exception, ['b2xkLWtleS1zZWNyZXQtdmFsdWU=', 'bmV3LWtleS1mb3ItdGhlLXRlc3Q=']),
        )->toBeFalse();
});
