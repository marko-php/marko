<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use StreamError;
use StreamErrorMode;
use StreamException;

/**
 * Hands out PHP 8.6 stream error contexts and turns stream errors into a
 * reason string, so no package builds its own context.
 *
 * Rules for callers:
 * - Get a fresh context for every call; never keep one in a property.
 * - Read lastReason() before the next throwing() or silent() call, because
 *   both clear the stored errors (for example, before a cleanup unlink).
 *
 *     try {
 *         $contents = file_get_contents($path, context: StreamContext::throwing());
 *     } catch (StreamException $e) {
 *         throw SomeException::unreadable($path, StreamContext::reason($e), $e);
 *     }
 *
 *     if ($contents === false) {
 *         throw SomeException::unreadable($path, StreamContext::lastReason());
 *     }
 *
 *     unlink($tempPath, StreamContext::silent());
 */
class StreamContext
{
    /**
     * @return resource
     */
    public static function throwing(): mixed
    {
        return self::create(StreamErrorMode::Exception);
    }

    /**
     * @return resource
     */
    public static function silent(): mixed
    {
        return self::create(StreamErrorMode::Silent);
    }

    public static function lastReason(): ?string
    {
        $errors = stream_last_errors();
        stream_clear_errors();

        return $errors === [] ? null : self::joinMessages($errors);
    }

    public static function reason(
        StreamException $exception,
    ): string {
        $errors = $exception->getErrors();

        return $errors === [] ? $exception->getMessage() : self::joinMessages($errors);
    }

    /**
     * @param array<StreamError> $errors
     */
    private static function joinMessages(
        array $errors,
    ): string {
        return implode('; ', array_map(
            fn (StreamError $error): string => $error->message,
            $errors,
        ));
    }

    /**
     * @return resource
     */
    private static function create(
        StreamErrorMode $mode,
    ): mixed {
        stream_clear_errors();

        return stream_context_create(['stream' => ['error_mode' => $mode]]);
    }
}
