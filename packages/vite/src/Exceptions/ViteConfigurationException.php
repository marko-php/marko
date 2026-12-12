<?php

declare(strict_types=1);

namespace Marko\Vite\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class ViteConfigurationException extends MarkoException
{
    public static function missingOrInvalid(
        string $key,
        Throwable $previous,
    ): self {
        return new self(
            sprintf('Vite configuration key "%s" is missing or invalid.', $key),
            $previous->getMessage(),
            'Publish or update config/vite.php with the expected Vite configuration keys.',
            previous: $previous,
        );
    }

    /**
     * @param array<string, string> $renamed old key => new key
     */
    public static function renamedKeys(
        array $renamed,
    ): self {
        $changes = implode(', ', array_map(
            static fn (string $old, string $new): string => sprintf('"%s" is now "%s"', $old, $new),
            array_keys($renamed),
            $renamed,
        ));

        return new self(
            message: sprintf('config/vite.php uses renamed configuration keys: %s.', $changes),
            context: 'The old key names are no longer read, so their values would be ignored.',
            suggestion: 'Rename the keys in config/vite.php. A module can ship this file too, so check module config as well.',
        );
    }

    public static function empty(
        string $key,
        string $suggestion,
    ): self {
        return new self(
            sprintf('Vite configuration key "%s" must not be empty.', $key),
            sprintf('The "%s" value resolved to an empty string.', $key),
            $suggestion,
        );
    }
}
