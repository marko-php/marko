<?php

declare(strict_types=1);

use Marko\Log\LogLevel;
use Marko\Log\LogRecord;

it('stores all properties immutably', function (): void {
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

it('interpolates placeholders in message', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'User {username} logged in from {ip}',
        context: ['username' => 'john', 'ip' => '192.168.1.1'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('User john logged in from 192.168.1.1');
});

it('returns original message when no placeholders', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Simple message without placeholders',
        context: ['key' => 'value'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Simple message without placeholders');
});

it('returns original message when context is empty', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Message with {placeholder}',
        context: [],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Message with {placeholder}');
});

it('handles numeric context values', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Order {order_id} has {count} items',
        context: ['order_id' => 123, 'count' => 5],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Order 123 has 5 items');
});

it('handles float context values', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Total: {amount}',
        context: ['amount' => 99.99],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Total: 99.99');
});

it('ignores non-stringable context values', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Data: {array}',
        context: ['array' => ['nested' => 'value']],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->interpolatedMessage())->toBe('Data: {array}');
});

it('returns context as JSON', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: ['user_id' => 42, 'action' => 'login'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('{"user_id":42,"action":"login"}');
});

it('returns empty string when context is empty', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: [],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('');
});

it('preserves unicode in context JSON', function (): void {
    $record = new LogRecord(
        level: LogLevel::Info,
        message: 'Test',
        context: ['name' => '日本語'],
        datetime: new DateTimeImmutable(),
        channel: 'app',
    );

    expect($record->contextAsJson())->toBe('{"name":"日本語"}');
});

it('handles stringable objects in interpolation', function (): void {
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

const INTERPOLATION_TRACE_SECRET = 'sens-pw-4711';
const INTERPOLATION_TRACE_PLAIN = 'plain-arg-0815';

function interpolationThrowWith(
    #[SensitiveParameter] string $secret,
    string $plain,
    ?Throwable $previous = null,
): never {
    throw new RuntimeException('Boom', 0, $previous);
}

/**
 * Builds an exception with zend.exception_ignore_args set as given while it is created.
 */
function interpolationCapture(
    string $ignoreArgs,
    ?Throwable $previous = null,
): Throwable {
    $original = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', $ignoreArgs);

    try {
        interpolationThrowWith(INTERPOLATION_TRACE_SECRET, INTERPOLATION_TRACE_PLAIN, $previous);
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
 * Interpolates with string arguments shown in traces, whatever php.ini says
 * (php.ini-production sets zend.exception_string_param_max_len to 0).
 *
 * @return array{native: string, interpolated: string}
 */
function interpolationRender(
    Throwable $exception,
): array {
    $original = ini_get('zend.exception_string_param_max_len');
    ini_set('zend.exception_string_param_max_len', '15');

    try {
        return [
            'native' => (string) $exception,
            'interpolated' => interpolationRecord(['exception' => $exception])->interpolatedMessage(),
        ];
    } finally {
        ini_set('zend.exception_string_param_max_len', (string) $original);
    }
}

it('interpolates a throwable placeholder in the throwable\'s own string form', function (): void {
    ['native' => $native, 'interpolated' => $interpolated] = interpolationRender(interpolationCapture('0'));

    expect($native)->toContain(INTERPOLATION_TRACE_PLAIN)
        ->and($interpolated)->toBe('Failed: ' . $native);
});

it('masks a SensitiveParameter argument in an interpolated exception', function (): void {
    ['interpolated' => $interpolated] = interpolationRender(
        interpolationCapture('0', interpolationCapture('0')),
    );

    expect($interpolated)->toContain(INTERPOLATION_TRACE_PLAIN)
        ->toContain('SensitiveParameterValue')
        ->toContain('Next RuntimeException: Boom')
        ->not->toContain(INTERPOLATION_TRACE_SECRET);
});

it('interpolates no call arguments when zend.exception_ignore_args is on', function (): void {
    ['interpolated' => $interpolated] = interpolationRender(interpolationCapture('1'));

    expect($interpolated)->toContain('interpolationThrowWith()')
        ->not->toContain(INTERPOLATION_TRACE_PLAIN)
        ->not->toContain(INTERPOLATION_TRACE_SECRET);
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
