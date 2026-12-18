<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Config\Exceptions\ConfigException;

/**
 * Strict conversion of a stored config value to string, int, float, bool or array.
 *
 * Shared by ConfigRepository and test doubles so every implementation of
 * ConfigRepositoryInterface accepts the same values: an unrecognised string
 * throws instead of being cast to 0, false or true.
 */
class ConfigValue
{
    /**
     * Accepts any scalar and casts it to a string (42 gives '42', false gives '').
     *
     * @throws ConfigException
     */
    public static function toString(
        string $key,
        mixed $value,
    ): string {
        if (!is_scalar($value)) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" is not a string', $key),
                context: sprintf('Expected string, got %s', get_debug_type($value)),
                suggestion: 'Ensure your config file returns a string for this key.',
            );
        }

        return (string) $value;
    }

    /**
     * Accepts a float, an int, or a numeric string ('1.5' gives 1.5).
     *
     * @throws ConfigException
     */
    public static function toFloat(
        string $key,
        mixed $value,
    ): float {
        if (!is_numeric($value)) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" is not a float', $key),
                context: sprintf('Expected float, got %s', get_debug_type($value)),
                suggestion: 'Ensure your config file returns a float for this key.',
            );
        }

        return (float) $value;
    }

    /**
     * Accepts an array and returns it unchanged.
     *
     * @return array<mixed>
     * @throws ConfigException
     */
    public static function toArray(
        string $key,
        mixed $value,
    ): array {
        if (!is_array($value)) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" is not an array', $key),
                context: sprintf('Expected array, got %s', get_debug_type($value)),
                suggestion: 'Ensure your config file returns an array for this key.',
            );
        }

        return $value;
    }

    /**
     * Accepts an int, or a string that is a whole number ("8080", "-5").
     *
     * @throws ConfigException
     */
    public static function toInt(
        string $key,
        mixed $value,
    ): int {
        if (is_int($value)) {
            return $value;
        }

        $parsed = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        if ($parsed === false) {
            throw new ConfigException(
                message: sprintf('Configuration key "%s" is not an integer', $key),
                context: sprintf('Expected integer, got %s', self::describe($value)),
                suggestion: 'Ensure your config file returns an integer for this key. Read environment variables with Marko\\Config\\Env::int() so invalid values fail at boot.',
            );
        }

        return $parsed;
    }

    /**
     * Accepts a bool, the ints 0 and 1, or the Env::bool() tokens (case-insensitive).
     *
     * @throws ConfigException
     */
    public static function toBool(
        string $key,
        mixed $value,
    ): bool {
        if (is_bool($value)) {
            return $value;
        }

        $token = (is_string($value) || $value === 0 || $value === 1)
            ? strtolower(trim((string) $value))
            : null;

        if (
            $token !== null
            && in_array($token, Env::TRUE_VALUES, true)
        ) {
            return true;
        }

        if (
            $token !== null
            && in_array($token, Env::FALSE_VALUES, true)
        ) {
            return false;
        }

        throw new ConfigException(
            message: sprintf('Configuration key "%s" is not a boolean', $key),
            context: sprintf('Expected boolean, got %s', self::describe($value)),
            suggestion: 'Ensure your config file returns true or false for this key. Strings are accepted only as true, false, 1, 0, yes, no, on or off. Read environment variables with Marko\\Config\\Env::bool() so invalid values fail at boot.',
        );
    }

    /**
     * The type of a value, with the value itself for scalars (e.g. string '1.5').
     */
    private static function describe(
        mixed $value,
    ): string {
        return is_scalar($value)
            ? sprintf('%s %s', get_debug_type($value), var_export($value, true))
            : get_debug_type($value);
    }
}
