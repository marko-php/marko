<?php

declare(strict_types=1);

namespace Marko\DevAi\Exceptions;

use Throwable;

class UnreadableConfigException extends DevAiInstallException
{
    private const string CONTEXT = 'The file was left as it is, so nothing in it is lost';

    public static function invalidJson(
        string $file,
        string $reason,
        string $suggestion,
    ): static {
        return new static(
            message: "Cannot read $file: it is not valid JSON ($reason)",
            context: self::CONTEXT,
            suggestion: $suggestion,
        );
    }

    public static function notAnObject(
        string $file,
        string $found,
        string $suggestion,
    ): static {
        return new static(
            message: "Cannot read $file: the file must hold a JSON object, but it holds $found",
            context: self::CONTEXT,
            suggestion: $suggestion,
        );
    }

    public static function notReadable(
        string $file,
        string $reason,
        Throwable $previous,
    ): static {
        return new static(
            message: "Cannot read $file: $reason",
            context: self::CONTEXT,
            suggestion: 'Make the file readable, then run `marko devai:update`.',
            previous: $previous,
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    public static function mcpJsonSuggestion(
        string $serversKey,
        string $serverName,
        array $entry,
    ): string {
        return 'Remove the comments and trailing commas, or make the file a JSON object, then run `marko devai:update`.'
            . ' Or add the entry by hand:' . "\n"
            . json_encode([$serversKey => [$serverName => $entry]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public static function settingsSuggestion(): string
    {
        return 'Make the file a valid JSON object, then run `marko devai:update`.';
    }
}
