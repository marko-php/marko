<?php

declare(strict_types=1);

namespace Marko\DevAi\Writing;

use Marko\Core\Support\StreamContext;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use stdClass;
use StreamException;

class JsonConfigFile
{
    /**
     * The contents of a JSON config file, known to hold a JSON object. A file
     * that is missing, empty or only whitespace is a new file: `{}`.
     *
     * @throws UnreadableConfigException when the file is not valid JSON or does not hold an object
     */
    public static function read(
        string $projectRoot,
        string $relativePath,
        string $suggestion,
    ): string {
        $path = $projectRoot . '/' . $relativePath;

        if (!is_file($path)) {
            return '{}';
        }

        try {
            $contents = (string) file_get_contents($path, context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw UnreadableConfigException::notReadable(
                file: $relativePath,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        if (trim($contents) === '') {
            return '{}';
        }

        $decoded = json_decode($contents);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw UnreadableConfigException::invalidJson(
                file: $relativePath,
                reason: json_last_error_msg(),
                suggestion: $suggestion,
            );
        }

        if (!$decoded instanceof stdClass) {
            throw UnreadableConfigException::notAnObject(
                file: $relativePath,
                found: self::describe($decoded),
                suggestion: $suggestion,
            );
        }

        return $contents;
    }

    /**
     * Whether a file that is not valid JSON has the key quoted, followed by a colon,
     * outside a comment (`// ...` or `/* ... *\/`). One pattern matches strings and
     * comments as tokens, so a `//` inside a string is not a comment. This is a text
     * check only: it does not look at which object holds the key, at the entry's
     * content, or whether the rest of the file is sound. A file that is missing,
     * cannot be read or is valid JSON has no such key here.
     */
    public static function invalidJsonHasKey(
        string $projectRoot,
        string $relativePath,
        string $key,
    ): bool {
        $path = $projectRoot . '/' . $relativePath;

        if (!is_file($path)) {
            return false;
        }

        $contents = file_get_contents($path, context: StreamContext::silent());

        if (
            $contents === false
            || json_validate($contents)
        ) {
            return false;
        }

        $withoutComments = (string) preg_replace_callback(
            '~"(?:[^"\\\\]|\\\\.)*"|//[^\n]*|/\*.*?\*/~s',
            fn (array $token): string => str_starts_with($token[0], '"') ? $token[0] : ' ',
            $contents,
        );

        return preg_match('/"' . preg_quote($key, '/') . '"\s*:/', $withoutComments) === 1;
    }

    private static function describe(
        mixed $decoded,
    ): string {
        return match (true) {
            is_array($decoded) => 'a list',
            is_string($decoded) => 'a string',
            is_int($decoded),
            is_float($decoded) => 'a number',
            is_bool($decoded) => 'a boolean',
            default => 'null',
        };
    }
}
