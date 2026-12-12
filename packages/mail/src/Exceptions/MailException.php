<?php

declare(strict_types=1);

namespace Marko\Mail\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class MailException extends MarkoException
{
    public static function configFileNotFound(
        string $path,
    ): self {
        return new self(
            message: 'Mail configuration file not found.',
            context: "Expected configuration file at: $path",
            suggestion: 'Create a mail.php configuration file or publish the default config.',
        );
    }

    /**
     * @param array<string> $allowed
     */
    public static function invalidSmtpValue(
        string $key,
        mixed $value,
        array $allowed,
    ): self {
        $rendered = match (true) {
            $value === null => 'null',
            is_scalar($value) => var_export($value, true),
            default => get_debug_type($value),
        };
        $allowedList = implode(', ', array_map(fn (string $item): string => var_export($item, true), $allowed));

        return new self(
            message: "Invalid SMTP configuration value $rendered for '$key'.",
            context: "The 'mail.smtp.$key' config key must be one of: $allowedList",
            suggestion: "Set '$key' in the smtp section of config/mail.php to one of: $allowedList.",
        );
    }

    public static function missingRequiredSmtpKey(
        string $key,
    ): self {
        return new self(
            message: "Required SMTP configuration key '$key' is missing.",
            context: "The 'mail.smtp.$key' config key must be present",
            suggestion: "Add '$key' to the smtp section of config/mail.php.",
        );
    }
}
