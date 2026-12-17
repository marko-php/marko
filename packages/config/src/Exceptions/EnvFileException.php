<?php

declare(strict_types=1);

namespace Marko\Config\Exceptions;

/**
 * No message, context or suggestion of this exception holds a value from the
 * .env file, the environment or a caller, because those values are secrets.
 */
class EnvFileException extends ConfigException
{
    public static function unreadable(
        string $path,
        string $reason,
    ): self {
        return new self(
            message: "Cannot read the .env file \"$path\"",
            context: "While reading the .env file: $reason",
            suggestion: 'Copy .env.example to .env, or set the variable in the server\'s environment',
        );
    }

    public static function changedByAnotherProcess(
        string $path,
    ): self {
        return new self(
            message: "The .env file \"$path\" is being changed by another process",
            context: 'While taking the lock on the .env file',
            suggestion: 'Run the command again once the other process has finished',
        );
    }

    public static function overriddenByEnvironment(
        string $name,
    ): self {
        return new self(
            message: "Environment variable \"$name\" is set in the real environment, which overrides the .env file",
            context: "While writing \"$name\" to the .env file: a value written there would have no effect",
            suggestion: 'Change the variable where the environment is set, or run the command again if .env changed while it ran',
        );
    }

    public static function alreadyHasValue(
        string $name,
    ): self {
        return new self(
            message: "Environment variable \"$name\" already has a value in the .env file",
            context: "While writing \"$name\" to the .env file",
            suggestion: 'Run the command with --write --force to rotate the value',
        );
    }

    public static function previousKeyNotAccepted(
        string $name,
        string $previousName,
    ): self {
        return new self(
            message: "The current value of \"$name\" is not a key the application can use, so it cannot be moved to \"$previousName\"",
            context: "While rotating \"$name\": a previous key must pass the same check as the key, so moving it would break the application",
            suggestion: "Check whether the cipher or the value of \"$name\" was changed by mistake. Only if the value was never used as a key, empty the variable and run the command with --write",
        );
    }

    public static function previousKeyNotStorable(
        string $name,
        string $previousName,
    ): self {
        return new self(
            message: "The current value of \"$name\" cannot be stored in the list \"$previousName\": it holds a comma or has spaces at either end",
            context: "While rotating \"$name\": the list is split at commas and its items are trimmed, so the value would be read back as something else",
            suggestion: 'Put the current value in a variable of its own, and add that variable to the previous keys in config/',
        );
    }

    public static function notReadBackUnchanged(
        string $name,
    ): self {
        return new self(
            message: "Environment variable \"$name\" would be read back from the .env file as a different value",
            context: "While checking the new .env text for \"$name\": nothing was written",
            suggestion: 'Use a value that does not start and end with a quote, contain a line break or contain whitespace followed by #',
        );
    }

    public static function notWritable(
        string $path,
        string $reason,
    ): self {
        return new self(
            message: "Cannot write the .env file \"$path\"",
            context: "While writing the .env file: $reason",
            suggestion: 'Make the file writable, or run the command as the owner of the file',
        );
    }

    public static function forceWithoutWrite(
        string $command,
    ): self {
        return new self(
            message: "The option --force of \"$command\" needs --write",
            context: "While reading the options of \"$command\": --force only changes how a key is written to .env, so alone it would do nothing",
            suggestion: "Run \"$command --write --force\" to replace the key in .env, or leave out --force",
        );
    }
}
