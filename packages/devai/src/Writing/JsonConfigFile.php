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
            throw UnreadableConfigException::notReadable($relativePath, StreamContext::reason($e), $e);
        }

        if (trim($contents) === '') {
            return '{}';
        }

        $decoded = json_decode($contents);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw UnreadableConfigException::invalidJson($relativePath, json_last_error_msg(), $suggestion);
        }

        if (!$decoded instanceof stdClass) {
            throw UnreadableConfigException::notAnObject($relativePath, self::describe($decoded), $suggestion);
        }

        return $contents;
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
