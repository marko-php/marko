<?php

declare(strict_types=1);

use Marko\Core\Support\StreamContext;

describe('StreamContext', function (): void {
    it('hands out a context that makes a failed file read throw a StreamException', function (): void {
        $path = sys_get_temp_dir() . '/marko-stream-context-' . bin2hex(random_bytes(8)) . '/missing.txt';

        expect(fn (): string|false => file_get_contents($path, context: StreamContext::throwing()))
            ->toThrow(StreamException::class);
    });

    it('joins the messages of a StreamException into the reason', function (): void {
        $path = sys_get_temp_dir() . '/marko-stream-context-' . bin2hex(random_bytes(8)) . '/missing.txt';

        try {
            file_get_contents($path, context: StreamContext::throwing());
        } catch (StreamException $exception) {
            // Expected: the caught exception is inspected below.
        }

        $messages = array_map(
            fn (StreamError $error): string => $error->message,
            $exception->getErrors(),
        );

        expect($messages)->not->toBeEmpty()
            ->and(StreamContext::reason($exception))->toBe(implode('; ', $messages));
    });

    it('falls back to the exception message when a StreamException carries no errors', function (): void {
        expect(StreamContext::reason(new StreamException('boom')))->toBe('boom');
    });

    it(
        'hands out a silent context that makes a failed unlink return false without raising a PHP error',
        function (): void {
            $path = sys_get_temp_dir() . '/marko-stream-context-' . bin2hex(random_bytes(8)) . '/missing.txt';
            $raised = [];
            set_error_handler(function (int $errno, string $message) use (&$raised): bool {
                $raised[] = $message;

                return true;
            });

            try {
                $result = unlink($path, StreamContext::silent());
            } finally {
                restore_error_handler();
            }

            expect($result)->toBeFalse()
                ->and($raised)->toBeEmpty();
        },
    );

    it('reports the reason of the last failed call made with a silent context', function (): void {
        $path = sys_get_temp_dir() . '/marko-stream-context-' . bin2hex(random_bytes(8)) . '/missing.txt';

        unlink($path, StreamContext::silent());
        $expected = implode('; ', array_map(
            fn (StreamError $error): string => $error->message,
            stream_last_errors(),
        ));
        $reason = StreamContext::lastReason();

        expect($expected)->not->toBe('')
            ->and($reason)->toBe($expected)
            ->and(stream_last_errors())->toBeEmpty();
    });

    it(
        'reports no reason when the call made with a fresh context succeeded after an earlier failure',
        function (): void {
            $directory = sys_get_temp_dir() . '/marko-stream-context-' . bin2hex(random_bytes(8));
            unlink($directory . '/missing.txt', StreamContext::silent());
            mkdir($directory, 0755, true);
            $file = $directory . '/present.txt';
            touch($file);

            try {
                $result = unlink($file, StreamContext::silent());
                $reason = StreamContext::lastReason();
            } finally {
                rmdir($directory);
            }

            expect($result)->toBeTrue()
                ->and($reason)->toBeNull();
        },
    );
});
