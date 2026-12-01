<?php

declare(strict_types=1);

namespace Marko\Log\Exceptions;

class InsecureLogPathException extends LogException
{
    public static function insidePublicDirectory(
        string $path,
        string $publicDirectory,
    ): self {
        return new self(
            message: 'Refusing to write logs inside the public directory',
            context: "Resolved log path: $path (public directory: $publicDirectory)",
            suggestion: "Set log.path (LOG_PATH) to a directory outside public/, such as 'storage/logs' (relative paths resolve against the project root)",
        );
    }
}
