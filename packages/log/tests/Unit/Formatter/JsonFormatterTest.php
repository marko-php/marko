<?php

declare(strict_types=1);

use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Formatter\ContextNormalizer;
use Marko\Log\Formatter\JsonFormatter;
use Marko\Log\LogLevel;
use Marko\Log\LogRecord;
use Marko\Log\Tests\Fixtures\BrokenSerializable;
use Marko\Log\Tests\Fixtures\EmptySelfSerializable;
use Marko\Log\Tests\Fixtures\HiddenPlain;
use Marko\Log\Tests\Fixtures\HiddenSerializable;
use Marko\Log\Tests\Fixtures\LinkedHidden;
use Marko\Log\Tests\Fixtures\LinkedHiddenSerializable;
use Marko\Log\Tests\Fixtures\LinkedNode;
use Marko\Log\Tests\Fixtures\MisplacedHidden;
use Marko\Log\Tests\Fixtures\OnlyHiddenPlain;
use Marko\Log\Tests\Fixtures\OnlyHiddenSerializable;
use Marko\Log\Tests\Fixtures\OrderStatus;
use Marko\Log\Tests\Fixtures\SelfSerializable;
use Marko\Log\Tests\Fixtures\SerializableAccount;
use Marko\Log\Tests\Fixtures\StringableHiddenSerializable;
use Marko\Log\Tests\Fixtures\StringableSelfSerializable;
use Marko\Log\Tests\Fixtures\UserWithCredentials;
use Marko\Log\Tests\Fixtures\Visibility;

const JSON_TRACE_SECRET = 'sens-pw-4711';
const JSON_TRACE_PLAIN = 'plain-arg-0815';

function jsonTraceThrowWith(
    #[SensitiveParameter] string $secret,
    string $plain,
    ?Throwable $previous = null,
): never {
    throw new RuntimeException('Boom', 0, $previous);
}

/**
 * Builds an exception with zend.exception_ignore_args set as given while it is created.
 */
function jsonTraceCapture(
    string $ignoreArgs,
    ?Throwable $previous = null,
): Throwable {
    $original = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', $ignoreArgs);

    try {
        jsonTraceThrowWith(JSON_TRACE_SECRET, JSON_TRACE_PLAIN, $previous);
    } catch (Throwable $throwable) {
        return $throwable;
    } finally {
        ini_set('zend.exception_ignore_args', (string) $original);
    }
}

/**
 * Formats the exception with string arguments shown in traces, whatever php.ini says
 * (php.ini-production sets zend.exception_string_param_max_len to 0).
 *
 * @return array{written: array<string, mixed>, native: string}
 */
function jsonTraceWrite(
    Throwable $exception,
): array {
    $original = ini_get('zend.exception_string_param_max_len');
    ini_set('zend.exception_string_param_max_len', '15');

    try {
        $line = (new JsonFormatter())->format(jsonRecord(['exception' => $exception]));

        return [
            'written' => decodeJsonLine($line)['context']['exception'],
            'native' => $exception->getTraceAsString(),
        ];
    } finally {
        ini_set('zend.exception_string_param_max_len', (string) $original);
    }
}

function jsonRecord(
    array $context = [],
    string $message = 'Hello',
): LogRecord {
    return new LogRecord(
        level: LogLevel::Error,
        message: $message,
        context: $context,
        datetime: new DateTimeImmutable('2026-01-21 10:30:45.123456', new DateTimeZone('UTC')),
        channel: 'app',
    );
}

/**
 * @return array<string, mixed>
 */
function decodeJsonLine(
    string $line,
): array {
    expect($line)->toEndWith("\n")
        ->and(substr_count($line, "\n"))->toBe(1);

    return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
}

it('implements LogFormatterInterface', function (): void {
    expect(new JsonFormatter())->toBeInstanceOf(LogFormatterInterface::class);
});

it('writes one JSON object per line with datetime, level, channel, message and context', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['order' => 42]));

    expect(decodeJsonLine($line))->toBe([
        'datetime' => '2026-01-21T10:30:45.123+00:00',
        'level' => 'error',
        'channel' => 'app',
        'message' => 'Hello',
        'context' => ['order' => 42],
    ]);
});

it('writes an empty context as a JSON object', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord());

    expect($line)->toContain('"context":{}');
});

it('keeps a multi-line message on a single output line', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(message: "first\nsecond\r\nthird"));

    expect(decodeJsonLine($line)['message'])->toBe("first\nsecond\r\nthird");
});

it('interpolates placeholders in the message', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['id' => 7], 'Order {id} failed'));

    expect(decodeJsonLine($line)['message'])->toBe('Order 7 failed');
});

it('redacts the default sensitive keys at any depth, including a placeholder', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(
        ['password' => 'hunter2', 'user' => ['API_KEY' => 'k', 'name' => 'Ann']],
        'Login with {password}',
    ));
    $decoded = decodeJsonLine($line);

    expect($decoded['message'])->toBe('Login with [redacted]')
        ->and($decoded['context'])->toBe([
            'password' => '[redacted]',
            'user' => ['API_KEY' => '[redacted]', 'name' => 'Ann'],
        ])
        ->and($line)->not->toContain('hunter2');
});

it('uses a custom redact key list', function (): void {
    $line = (new JsonFormatter(redactKeys: ['ssn']))->format(jsonRecord(['ssn' => '1', 'password' => 'p']));

    expect(decodeJsonLine($line)['context'])->toBe(['ssn' => '[redacted]', 'password' => 'p']);
});

it('writes an object as its class name, or its string form when it defines __toString', function (): void {
    $stringable = new class ()
    {
        public function __toString(): string
        {
            return 'stringable value';
        }
    };
    $line = (new JsonFormatter())->format(jsonRecord([
        'plain' => new DateTimeZone('UTC'),
        'stringable' => $stringable,
    ]));

    expect(decodeJsonLine($line)['context'])->toBe([
        'plain' => DateTimeZone::class,
        'stringable' => 'stringable value',
    ]);
});

it('writes an exception as class, message, code, file, line and trace', function (): void {
    $exception = new RuntimeException('Boom', 12);
    ['written' => $written, 'native' => $native] = jsonTraceWrite($exception);

    expect($written['class'])->toBe(RuntimeException::class)
        ->and($written['message'])->toBe('Boom')
        ->and($written['code'])->toBe(12)
        ->and($written['file'])->toBe($exception->getFile())
        ->and($written['line'])->toBe($exception->getLine())
        ->and($written['trace'])->toBe($native);
});

it('writes call arguments in a JSON formatted trace when php.ini allows them', function (): void {
    $exception = jsonTraceCapture('0');
    ['written' => $written, 'native' => $native] = jsonTraceWrite($exception);

    expect($native)->toContain(JSON_TRACE_PLAIN)
        ->and($written['trace'])->toBe($native)
        ->toContain(JSON_TRACE_PLAIN);
});

it('masks a SensitiveParameter argument in a JSON formatted trace', function (): void {
    ['written' => $written] = jsonTraceWrite(jsonTraceCapture('0'));

    expect($written['trace'])->toContain(JSON_TRACE_PLAIN)
        ->toContain('SensitiveParameterValue')
        ->not->toContain(JSON_TRACE_SECRET);
});

it('masks a SensitiveParameter argument in a previous exception\'s JSON formatted trace', function (): void {
    ['written' => $written] = jsonTraceWrite(jsonTraceCapture('0', jsonTraceCapture('0')));

    expect($written['previous']['trace'])->toContain(JSON_TRACE_PLAIN)
        ->toContain('SensitiveParameterValue')
        ->not->toContain(JSON_TRACE_SECRET);
});

it('writes no call arguments in a JSON formatted trace when zend.exception_ignore_args is on', function (): void {
    ['written' => $written] = jsonTraceWrite(jsonTraceCapture('1'));

    expect($written['trace'])->toContain('jsonTraceThrowWith()')
        ->not->toContain(JSON_TRACE_PLAIN)
        ->not->toContain(JSON_TRACE_SECRET);
});

it('includes the previous exception chain', function (): void {
    $exception = new RuntimeException('Outer', 0, new LogicException('Inner'));
    $line = (new JsonFormatter())->format(jsonRecord(['exception' => $exception]));
    $written = decodeJsonLine($line)['context']['exception'];

    expect($written['previous']['class'])->toBe(LogicException::class)
        ->and($written['previous']['message'])->toBe('Inner');
});

it('cuts off recursive context at the depth limit instead of failing', function (): void {
    $recursive = ['name' => 'loop'];
    $recursive['self'] = &$recursive;
    $line = (new JsonFormatter(maxDepth: 3))->format(jsonRecord(['data' => $recursive]));
    $context = decodeJsonLine($line)['context'];

    expect($context['data']['name'])->toBe('loop')
        ->and($context['data']['self']['self'])->toBe(JsonFormatter::MAX_DEPTH_REACHED);
});

it('substitutes invalid UTF-8 instead of failing', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['bad' => "caf\xE9"], "bad \xFF message"));
    $decoded = decodeJsonLine($line);

    expect($decoded['context']['bad'])->toBe("caf\u{FFFD}")
        ->and($decoded['message'])->toBe("bad \u{FFFD} message");
});

it('writes resources and non-finite floats without failing', function (): void {
    $stream = fopen('php://memory', 'r');
    $line = (new JsonFormatter())->format(jsonRecord(['handle' => $stream, 'ratio' => INF, 'nan' => NAN]));
    fclose($stream);
    $context = decodeJsonLine($line)['context'];

    expect($context['handle'])->toBe('resource (stream)')
        ->and($context['ratio'])->toBe('INF')
        ->and($context['nan'])->toBe('NAN');
});

it('redacts sensitive properties of nested objects in the JSON format', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['data' => ['owner' => new UserWithCredentials()]]));

    expect($line)->not->toContain('hash-of-hunter2')
        ->and(decodeJsonLine($line)['context']['data']['owner'])->toMatchArray([
            'name' => 'john',
            'password' => '[redacted]',
        ]);
});

it('cuts an object cycle at the repeated object and keeps the rest of the context', function (): void {
    $node = new LinkedNode('loop');
    $node->next = $node;
    $line = (new JsonFormatter())->format(jsonRecord(['node' => $node, 'user_id' => 7]));
    $context = decodeJsonLine($line)['context'];

    expect($context['node'])->toBe(['name' => 'loop', 'next' => ContextNormalizer::CIRCULAR_REFERENCE])
        ->and($context['user_id'])->toBe(7);
});

it('writes a DateTimeInterface value as an ISO-8601 string in the JSON format', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord([
        'at' => new DateTimeImmutable('2026-01-01 10:00:00', new DateTimeZone('UTC')),
    ]));

    expect(decodeJsonLine($line)['context'])->toBe(['at' => '2026-01-01T10:00:00+00:00']);
});

it('writes a backed enum as its value and a unit enum as its case name in the JSON format', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord([
        'status' => OrderStatus::Shipped,
        'visibility' => Visibility::Hidden,
    ]));

    expect(decodeJsonLine($line)['context'])->toBe(['status' => 'shipped', 'visibility' => 'Hidden']);
});

it(
    'normalises a JsonSerializable object through jsonSerialize and still redacts its sensitive keys in the JSON format',
    function (): void {
        $line = (new JsonFormatter())->format(jsonRecord(['account' => new SerializableAccount()]));

        expect($line)->not->toContain('hash-of-hunter2')
            ->and(decodeJsonLine($line)['context']['account'])->toBe([
                'id' => 5,
                'password' => '[redacted]',
                'owner' => ['name' => 'john', 'password' => '[redacted]', 'rememberToken' => '[redacted]'],
            ]);
    },
);

it('writes the class name when jsonSerialize throws and keeps the rest of the JSON context', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['broken' => new BrokenSerializable(), 'user_id' => 7]));

    expect(decodeJsonLine($line)['context'])->toBe(['broken' => BrokenSerializable::class, 'user_id' => 7]);
});

it('keeps line terminators and controls escaped so a record cannot forge another line', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['v' => "a\u{2028}b\x1b[31m"], "x\u{2029}y"));

    expect($line)->not->toContain("\u{2028}")
        ->and($line)->not->toContain("\u{2029}")
        ->and($line)->not->toContain("\x1b")
        ->and(decodeJsonLine($line)['context']['v'])->toBe("a\u{2028}b\x1b[31m");
});

it('logs an object whose jsonSerialize returns the object itself by its public properties', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord([
        'draft' => new SelfSerializable(),
        'empty' => new EmptySelfSerializable(),
    ]));

    expect(decodeJsonLine($line)['context'])->toBe([
        'draft' => ['title' => 'Draft'],
        'empty' => EmptySelfSerializable::class,
    ]);
});

it('logs a Stringable object whose jsonSerialize returns the object itself as its string', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['order' => new StringableSelfSerializable()]));

    expect(decodeJsonLine($line)['context'])->toBe(['order' => 'Order #5']);
});

it('leaves a hidden property out of the log context', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord([
        'plain' => new HiddenPlain(),
        'serializable' => new HiddenSerializable(),
        'nested' => ['rows' => [new HiddenPlain(), new HiddenSerializable()]],
    ]));

    expect($line)->not->toContain('hidden-value-123')
        ->and(decodeJsonLine($line)['context'])->toBe([
            'plain' => ['name' => 'ada'],
            'serializable' => ['name' => 'ada'],
            'nested' => ['rows' => [['name' => 'ada'], ['name' => 'ada']]],
        ]);
});

it('writes the class name of an object with only hidden values', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord([
        'plain' => new OnlyHiddenPlain(),
        'serializable' => new OnlyHiddenSerializable(),
    ]));

    expect(decodeJsonLine($line)['context'])->toBe([
        'plain' => OnlyHiddenPlain::class,
        'serializable' => OnlyHiddenSerializable::class,
    ]);
});

it(
    'writes the class name of an object with a misplaced hidden attribute and keeps the rest of the context',
    function (): void {
        $line = (new JsonFormatter())->format(jsonRecord(['misplaced' => new MisplacedHidden(), 'user_id' => 7]));

        expect(decodeJsonLine($line)['context'])->toBe(['misplaced' => MisplacedHidden::class, 'user_id' => 7]);
    },
);

it('still marks a real circular reference', function (): void {
    $plainA = new LinkedHidden('a');
    $plainA->next = new LinkedHidden('b', $plainA);
    $serializableA = new LinkedHiddenSerializable('a');
    $serializableA->next = new LinkedHiddenSerializable('b', $serializableA);
    $line = (new JsonFormatter())->format(jsonRecord(['plain' => $plainA, 'serializable' => $serializableA]));
    $circular = ContextNormalizer::CIRCULAR_REFERENCE;

    expect($line)->not->toContain('hidden-value-123')
        ->and(decodeJsonLine($line)['context'])->toBe([
            'plain' => ['name' => 'a', 'next' => ['name' => 'b', 'next' => $circular]],
            'serializable' => ['name' => 'a', 'next' => ['name' => 'b', 'next' => $circular]],
        ]);
});

it('logs the result of jsonSerialize for a Stringable object that returns something else', function (): void {
    $line = (new JsonFormatter())->format(jsonRecord(['order' => new StringableHiddenSerializable()]));

    expect(decodeJsonLine($line)['context'])->toBe(['order' => ['name' => 'ada']]);
});
