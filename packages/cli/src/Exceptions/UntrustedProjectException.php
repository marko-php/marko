<?php

declare(strict_types=1);

namespace Marko\Cli\Exceptions;

class UntrustedProjectException extends CliException
{
    private const string SUGGESTION = "Run the project's own vendor/bin/marko instead, or, if you trust this project, add its root directory to the MARKO_SAFE_DIRECTORIES environment variable (a %s-separated list of absolute paths, or * to trust every project).";

    public static function foreignOwner(
        string $path,
        int|false $owner,
        int $currentUid,
    ): self {
        return new self(
            message: "Refusing to run this project's code: '$path' is owned by " . self::describeOwner(
                $owner,
            ) . ', not by you or root.',
            context: "Running as uid $currentUid",
            suggestion: sprintf(self::SUGGESTION, PATH_SEPARATOR),
        );
    }

    public static function worldWritable(
        string $path,
        int $currentUid,
    ): self {
        return new self(
            message: "Refusing to run this project's code: '$path' is world-writable, so any local user could replace what runs.",
            context: "Running as uid $currentUid",
            suggestion: sprintf(self::SUGGESTION, PATH_SEPARATOR),
        );
    }

    private static function describeOwner(
        int|false $owner,
    ): string {
        if ($owner === false) {
            return 'an unknown user';
        }

        $name = function_exists('posix_getpwuid')
            ? (posix_getpwuid($owner)['name'] ?? null)
            : null;

        return $name === null
            ? "uid $owner"
            : "uid $owner ($name)";
    }
}
