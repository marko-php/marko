<?php

declare(strict_types=1);

namespace Marko\Env;

class EnvLoader
{
    /**
     * Under CGI, PHP-FPM and mod_php a request header such as `Foo-Bar` is
     * exposed as the environment-style variable HTTP_FOO_BAR, so a client could
     * set it. Such names are never mirrored or loaded. marko/env cannot
     * depend on marko/core, so this repeats
     * Marko\Core\Environment\EnvironmentVariables::REQUEST_HEADER_PREFIX; keep
     * both in step with EnvironmentVariables::isRequestHeaderName().
     */
    private const string REQUEST_HEADER_PREFIX = 'HTTP_';

    /**
     * Load environment variables from a .env file.
     *
     * The .env file is optional - if it doesn't exist, the application
     * should work with sensible defaults defined in config files.
     *
     * Real environment variables are first mirrored into $_ENV (without
     * overwriting existing entries), so config files reading $_ENV work even
     * when PHP's variables_order lacks "E" and no .env file exists.
     *
     * System environment variables take precedence over .env values,
     * allowing production deployments to override via system env vars.
     */
    public function load(
        string $path,
    ): void {
        $this->mirrorRealEnvironment();

        $file = $path . '/.env';

        if (!is_file($file)) {
            return;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $this->processLine($line);
        }
    }

    /**
     * Copy real environment variables into $_ENV without overwriting.
     */
    private function mirrorRealEnvironment(): void
    {
        foreach (getenv() as $name => $value) {
            if (str_starts_with((string) $name, self::REQUEST_HEADER_PREFIX)) {
                continue;
            }

            $_ENV[$name] ??= $value;
        }
    }

    private function processLine(
        string $line,
    ): void {
        $trimmed = trim($line);

        // Skip comments
        if (str_starts_with($trimmed, '#')) {
            return;
        }

        // Skip lines without =
        if (!str_contains($line, '=')) {
            return;
        }

        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);

        // Skip empty names
        if ($name === '') {
            return;
        }

        // Skip names a request header could set
        if (str_starts_with($name, self::REQUEST_HEADER_PREFIX)) {
            return;
        }

        // Remove surrounding quotes if present
        $value = $this->unquote($value);

        // Don't overwrite existing environment variables
        // This allows system env vars to take precedence
        if (
            isset($_ENV[$name])
            || getenv($name) !== false
        ) {
            return;
        }

        $_ENV[$name] = $value;
        putenv("$name=$value");
    }

    /**
     * Remove surrounding quotes from a value.
     *
     * Supports both single and double quotes.
     */
    private function unquote(
        string $value,
    ): string {
        if (preg_match('/^(["\'])(.*)\\1$/', $value, $matches)) {
            return $matches[2];
        }

        return $value;
    }
}
