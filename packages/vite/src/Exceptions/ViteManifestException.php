<?php

declare(strict_types=1);

namespace Marko\Vite\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class ViteManifestException extends MarkoException
{
    public static function notFound(
        string $manifestPath,
    ): self {
        return new self(
            message: sprintf('Vite manifest not found at "%s".', $manifestPath),
            context: 'The production manifest is required when vite.use_dev_server is false.',
            suggestion: 'Run "npm run build" to generate the manifest, or set vite.use_dev_server=true for development.',
        );
    }

    public static function unreadable(
        string $manifestPath,
    ): self {
        return new self(
            message: sprintf('Vite manifest at "%s" could not be read.', $manifestPath),
            context: 'file_get_contents() returned false for the manifest path.',
            suggestion: 'Check filesystem permissions on the manifest file.',
        );
    }

    public static function invalid(
        string $manifestPath,
    ): self {
        return new self(
            message: sprintf('Vite manifest at "%s" is not valid JSON.', $manifestPath),
            context: 'json_decode() failed or returned a non-object structure.',
            suggestion: 'Re-run "npm run build" to regenerate the manifest.',
        );
    }

    public static function entryNotFound(
        string $entry,
        string $manifestPath,
    ): self {
        return new self(
            message: sprintf('Vite entry "%s" was not found in manifest "%s".', $entry, $manifestPath),
            context: 'Manifest keys are paths relative to the Vite root. A file only gets a key when it is a build input or is imported from one (for example with import.meta.glob).',
            suggestion: sprintf(
                'Add "%s" to your vite.config build inputs or import it from one, or use a key that is in the manifest. A file smaller than Vite\'s build.assetsInlineLimit is inlined and gets no key.',
                $entry,
            ),
        );
    }

    public static function emptyAssetPath(): self
    {
        return new self(
            message: 'The Vite asset path is empty.',
            context: 'Vite::asset() and Vite::preload() need the path of a file relative to the Vite root.',
            suggestion: 'Pass a path such as "resources/img/logo.svg".',
        );
    }

    public static function emptyPreloadType(
        string $path,
    ): self {
        return new self(
            message: sprintf('The preload of "%s" has no type.', $path),
            context: 'A browser ignores a preload link whose "as" attribute is empty, without a message.',
            suggestion: 'Pass the type of the file as the second argument, for example "image", "style" or as: "font".',
        );
    }

    public static function entryFileInvalid(
        string $entry,
        string $manifestPath,
    ): self {
        return new self(
            message: sprintf('Vite entry "%s" in manifest "%s" has no valid "file" field.', $entry, $manifestPath),
            context: 'The manifest entry is missing or has an empty "file" attribute.',
            suggestion: 'Re-run "npm run build" to regenerate the manifest.',
        );
    }
}
