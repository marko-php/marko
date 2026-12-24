<?php

declare(strict_types=1);

namespace Marko\Env;

use Marko\Env\Exceptions\EnvException;

class EnvLoader
{
    /**
     * Under CGI, PHP-FPM and mod_php a request header such as `Foo-Bar` is
     * exposed as the environment-style variable HTTP_FOO_BAR, so a client could
     * set it. Such names are never mirrored, and a .env line defining one
     * throws. marko/env cannot depend on marko/core, so this repeats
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
     *
     * @throws EnvException When a .env line defines an HTTP_ prefixed name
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

        foreach ($lines as $index => $line) {
            $this->processLine($line, $file, $index + 1);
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

    /**
     * @throws EnvException
     */
    private function processLine(
        string $line,
        string $file,
        int $lineNumber,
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

        [$name, $rawValue] = explode('=', $line, 2);
        $name = trim($name);

        // Skip empty names
        if ($name === '') {
            return;
        }

        // Fail on names a request header could set
        if (str_starts_with($name, self::REQUEST_HEADER_PREFIX)) {
            throw EnvException::reservedRequestHeaderName(name: $name, file: $file, lineNumber: $lineNumber);
        }

        $value = $this->valueOf($rawValue);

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
     * The value of a line: the text after the first "=", without a comment.
     *
     * 1. A quote opens the value and a closing quote of the same kind is
     *    followed by whitespace and "#": the text between them is the value.
     * 2. Matching quotes surround the whole value: the text inside is the value.
     * 3. Otherwise a comment starts at the first "#" that follows whitespace.
     *
     * A "#" without whitespace before it is part of the value.
     */
    private function valueOf(
        string $rawValue,
    ): string {
        if (preg_match('/^\\s*(["\'])(.*?)\\1\\s+#/', $rawValue, $matches) === 1) {
            return $matches[2];
        }

        $trimmed = trim($rawValue);

        if (preg_match('/^(["\'])(.*)\\1$/', $trimmed, $matches) === 1) {
            return $matches[2];
        }

        if (preg_match('/^(.*?)\\s+#/', $rawValue, $matches) === 1) {
            $rawValue = $matches[1];
        }

        return trim($rawValue);
    }
}
