<?php

declare(strict_types=1);

use Marko\Config\EnvFile;
use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Path\ProjectPaths;
use Marko\Env\EnvLoader;
use Marko\Routing\Commands\GenerateSigningKeyCommand;
use Marko\Routing\Exceptions\UrlSigningException;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteCollection;
use Marko\Routing\RoutingConfig;
use Marko\Routing\Signing\HmacUrlSigner;
use Marko\Routing\UrlGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

const SIGNING_KEY_COMMAND_VARIABLES = ['URL_SIGNING_KEY', 'URL_SIGNING_PREVIOUS_KEYS'];

/**
 * A project directory holding the given .env content.
 */
function signingKeyProject(
    string $contents,
): string {
    $directory = sys_get_temp_dir() . '/marko-signing-key-' . bin2hex(random_bytes(8));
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
function runSigningKeyCommand(
    string $directory,
    array $arguments = [],
    ?string &$written = null,
): string {
    $command = new GenerateSigningKeyCommand(new EnvFile(new ProjectPaths($directory)));
    $stream = fopen('php://memory', 'r+');

    try {
        $command->execute(
            new Input(['marko', 'routing:signing-key', ...$arguments], ['write', 'force']),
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
 * A URL signer configured with the given keys.
 *
 * @param list<string> $previousKeys
 */
function signingKeySigner(
    string $key,
    array $previousKeys = [],
): HmacUrlSigner {
    $config = new RoutingConfig(new FakeConfigRepository([
        'routing.url' => 'https://example.com',
        'routing.signing.key' => $key,
        'routing.signing.previous_keys' => $previousKeys,
        'routing.signing.ignored_parameters' => [],
    ]));

    return new HmacUrlSigner(
        urlGenerator: new UrlGenerator(new RouteCollection(), $config),
        routingConfig: $config,
        clock: new FakeClock('2026-10-31 12:00:00'),
    );
}

/**
 * The request a browser would send for a signed URL.
 */
function signingKeyRequest(
    string $url,
): Request {
    $parts = parse_url($url);
    $query = [];
    parse_str($parts['query'], $query);

    return new Request(
        server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $parts['path'] . '?' . $parts['query'],
            'HTTP_HOST' => $parts['host'],
            'HTTPS' => 'on',
        ],
        query: $query,
    );
}

/**
 * Whether any of the keys appears in the exception's text or in a trace argument.
 *
 * @param list<string> $keys
 */
function signingKeyShownBy(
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

    foreach (SIGNING_KEY_COMMAND_VARIABLES as $name) {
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

it('prints only a new key the URL signer accepts', function (): void {
    $directory = signingKeyProject("APP_ENV=local\nURL_SIGNING_KEY=\n");

    $output = runSigningKeyCommand($directory);
    $key = trim($output);
    $signer = signingKeySigner($key);

    expect($output)->toBe($key . "\n")
        ->and($key)->toMatch('/^[0-9a-f]{64}$/')
        ->and(
            $signer->hasValidSignature(signingKeyRequest($signer->sign('https://example.com/unsubscribe'))),
        )->toBeTrue()
        ->and(file_get_contents($directory . '/.env'))->toBe("APP_ENV=local\nURL_SIGNING_KEY=\n");
});

it('writes the key to .env and does not print it', function (): void {
    $directory = signingKeyProject("APP_ENV=local\nURL_SIGNING_KEY=\n");

    $output = runSigningKeyCommand($directory, ['--write']);
    $contents = file_get_contents($directory . '/.env');

    expect($contents)->toMatch('/^APP_ENV=local\nURL_SIGNING_KEY=[0-9a-f]{64}\n$/');

    $key = substr($contents, strlen("APP_ENV=local\nURL_SIGNING_KEY="), 64);

    expect($output)->not->toContain($key)
        ->toContain('URL_SIGNING_KEY')
        ->toContain($directory . '/.env')
        ->toContain('discovery:cache');
});

it('rotates the key with --write --force and keeps old links valid', function (): void {
    $old = 'old-signing-key-0123456789abcdef0123456789abcdef';
    $directory = signingKeyProject("URL_SIGNING_KEY=$old\n");
    $oldLink = signingKeySigner($old)->sign('https://example.com/unsubscribe');

    $output = runSigningKeyCommand($directory, ['--write', '--force']);

    // EnvLoader never overwrites a variable, so the command's own run must leave none behind
    foreach (SIGNING_KEY_COMMAND_VARIABLES as $name) {
        unset($_ENV[$name]);
        putenv($name);
    }

    new EnvLoader()->load($directory);

    $new = $_ENV['URL_SIGNING_KEY'];
    $previousKeys = explode(',', $_ENV['URL_SIGNING_PREVIOUS_KEYS']);
    $signer = signingKeySigner($new, $previousKeys);

    expect($new)->toMatch('/^[0-9a-f]{64}$/')
        ->and($previousKeys)->toBe([$old])
        ->and($signer->hasValidSignature(signingKeyRequest($oldLink)))->toBeTrue()
        ->and(
            $signer->hasValidSignature(signingKeyRequest($signer->sign('https://example.com/unsubscribe'))),
        )->toBeTrue()
        ->and(signingKeySigner($new)->hasValidSignature(signingKeyRequest($oldLink)))->toBeFalse()
        ->and($output)->not->toContain($old)
        ->not->toContain($new)
        ->toContain('URL_SIGNING_PREVIOUS_KEYS')
        ->toContain('stay valid')
        ->toContain('restart')
        ->toContain('discovery:cache');
});

it('refuses --force without --write and prints no key', function (): void {
    $directory = signingKeyProject("URL_SIGNING_KEY=\n");
    $exception = null;

    try {
        runSigningKeyCommand($directory, ['--force'], $written);
    } catch (EnvFileException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(EnvFileException::class)
        ->and($exception->getMessage())->toContain('--force')
        ->toContain('routing:signing-key')
        ->and($exception->getSuggestion())->toContain('--write --force')
        ->and($written)->toBeEmpty()
        ->and(file_get_contents($directory . '/.env'))->toBe("URL_SIGNING_KEY=\n");
});

it('names the command in the signing key suggestion', function (string $key): void {
    $exception = null;

    try {
        signingKeySigner($key)->sign('https://example.com/unsubscribe');
    } catch (UrlSigningException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(UrlSigningException::class)
        ->and($exception->getSuggestion())->toContain('marko routing:signing-key --write')
        ->toContain('Do not reuse ENCRYPTION_KEY')
        ->not->toContain('random_bytes');
})->with([
    'missing key' => [''],
    'short key' => ['too-short'],
]);

it('refuses to overwrite an existing key and does not show it', function (): void {
    $old = 'b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0';
    $directory = signingKeyProject("URL_SIGNING_KEY=$old\n");
    $exception = null;

    try {
        runSigningKeyCommand($directory, ['--write'], $written);
    } catch (EnvFileException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(EnvFileException::class)
        ->and($written)->toBeEmpty()
        ->and($exception->getMessage())->toContain('URL_SIGNING_KEY')
        ->and($exception->getSuggestion())->toContain('--write --force')
        ->and(file_get_contents($directory . '/.env'))->toBe("URL_SIGNING_KEY=$old\n")
        ->and(signingKeyShownBy($exception, [$old]))->toBeFalse();
});
