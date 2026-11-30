<?php

declare(strict_types=1);

use Marko\Log\LogLevel;
use Marko\Log\LogRecord;

it('stores all properties immutably', function () {
    $datetime = new DateTimeImmutable('2026-01-21 10:30:00');
    $record = new LogRecord(
        level: LogLevel::Error,
        message: 'Test message',
        context: ['key' => 'value'],
        datetime: $datetime,
        channel: 'app',
    );

    expect($record->level)->toBe(LogLevel::Error)
        ->and($record->message)->toBe('Test message')
        ->and($record->context)->toBe(['key' => 'value'])
        ->and($record->datetime)->toBe($datetime)
        ->and($record->channel)->toBe('app');
});

it('interpolates placeholders in message', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'User {username} logged in from {ip}',
        context: ['username' => 'john', 'ip' => '192.168.1.1'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('User john logged in from 192.168.1.1');
});

it('returns original message when no placeholders', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Simple message without placeholders',
        context: ['key' => 'value'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Simple message without placeholders');
});

it('returns original message when context is empty', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Message with {placeholder}',
        context: [],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Message with {placeholder}');
});

it('handles numeric context values', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Order {order_id} has {count} items',
        context: ['order_id' => 123, 'count' => 5],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Order 123 has 5 items');
});

it('handles float context values', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Total: {amount}',
        context: ['amount' => 99.99],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Total: 99.99');
});

it('ignores non-stringable context values', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Data: {array}',
        context: ['array' => ['nested' => 'value']],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Data: {array}');
});

it('returns context as JSON', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: ['user_id' => 42, 'action' => 'login'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('{"user_id":42,"action":"login"}');
});

it('returns empty string when context is empty', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: [],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('');
});

it('preserves unicode in context JSON', function () {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: ['name' => '日本語'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('{"name":"日本語"}');
});

it('handles stringable objects in interpolation', function () {
    $stringable = new class ()
    {
        public function __toString(): string
        {
            return 'stringable-value';
        }
    };

    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Value: {obj}',
        context: ['obj' => $stringable],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Value: stringable-value');
});

const INTERPOLATION_TRACE_SECRET = 'tr-secret-91234';

function interpolationThrowWith(
    string $secret,
    ?Throwable $previous = null,
): never {
    throw new RuntimeException('Boom', 0, $previous);
}

/**
 * Builds an exception whose raw trace holds call arguments, whatever php.ini says.
 */
function interpolationCapture(
    ?Throwable $previous = null,
): Throwable {
    $original = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        interpolationThrowWith(INTERPOLATION_TRACE_SECRET, $previous);
    } catch (Throwable $throwable) {
        return $throwable;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $original);
    }
}

function interpolationRecord(
    array $context,
): LogRecord {
    return new LogRecord(
        level: LogLevel::Error,
        message: 'Failed: {exception}',
        context: $context,
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );
}

/**
 * Renders with string arguments shown in traces, whatever php.ini says
 * (php.ini-production sets zend.exception_string_param_max_len to 0).
 *
 * @return array{raw: string, interpolated: string}
 */
function interpolationRender(
    Throwable $exception,
): array {
    $original = ini_get('zend.exception_string_param_max_len');
    ini_set('zend.exception_string_param_max_len', '15');

    try {
        return [
            'raw' => (string) $exception,
            'interpolated' => interpolationRecord(['exception' => $exception])->interpolatedMessage(),
        ];
    } finally {
        ini_set('zend.exception_string_param_max_len', (string) $original);
    }
}

it('interpolates a throwable context value without call arguments', function (): void {
    ['raw' => $raw, 'interpolated' => $interpolated] = interpolationRender(interpolationCapture());

    expect($raw)->toContain(INTERPOLATION_TRACE_SECRET)
        ->and($interpolated)
        ->not->toContain(INTERPOLATION_TRACE_SECRET);
});

it('keeps the throwable class, message and trace frames in an interpolated exception', function (): void {
    $message = interpolationRecord(['exception' => interpolationCapture()])->interpolatedMessage();

    expect($message)
        ->toContain('RuntimeException: Boom')
        ->toContain('interpolationThrowWith()')
        ->toContain('{main}');
});

it('interpolates a previous exception chain without call arguments', function (): void {
    ['raw' => $raw, 'interpolated' => $interpolated] = interpolationRender(
        interpolationCapture(interpolationCapture()),
    );

    expect($raw)->toContain(INTERPOLATION_TRACE_SECRET)
        ->and($interpolated)
        ->not->toContain(INTERPOLATION_TRACE_SECRET)
        ->toContain('Next RuntimeException: Boom');
});

it('still interpolates non-throwable stringable context values with their string form', function (): void {
    $value = new class () implements Stringable
    {
        public function __toString(): string
        {
            return 'stringable-form';
        }
    };

    expect(interpolationRecord(['exception' => $value])->interpolatedMessage())->toBe('Failed: stringable-form');
});
