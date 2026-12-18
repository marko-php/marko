<?php

declare(strict_types=1);

use BcMath\Number;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnencodableValueException;
use Marko\Core\Support\JsonEncoder;
use Random\Randomizer;
use Time\Duration;
use Uri\Rfc3986\Uri;
use Uri\WhatWg\Url;

enum JsonSuit: string
{
    case Hearts = 'H';
}

enum JsonPlainEnum
{
    case One;
}

enum JsonSuitSerializable: string implements JsonSerializable
{
    case Spades = 'S';

    public function jsonSerialize(): string
    {
        return 'suit-' . $this->value;
    }
}

class JsonHookedObject
{
    public int $id;

    public string $first = 'Ada';

    public string $full {
        get => $this->first . ' Lovelace';
    }

    public string $name = 'x' {
        set => strtoupper($value);
    }
}

class JsonSelfSerializable implements JsonSerializable
{
    public string $label = 'self';

    protected string $hidden = 'hidden';

    public function jsonSerialize(): self
    {
        return $this;
    }
}

class JsonArrayObjectChild extends ArrayObject
{
    public string $extra = 'extra';
}

class JsonLazySource
{
    public function __construct(
        public string $label = 'lazy',
    ) {}
}

class JsonCallCounter
{
    public int $calls = 0;
}

class JsonCountingSerializable implements JsonSerializable
{
    public string $label = 'x';

    public function __construct(
        private readonly string $mode,
        private readonly JsonCallCounter $counter,
    ) {}

    public function jsonSerialize(): array|self
    {
        $this->counter->calls++;

        return match ($this->mode) {
            'date' => ['at' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC'))],
            'plain' => ['id' => 1],
            'itself' => $this,
        };
    }
}

class JsonEmptyArrayObject extends ArrayObject {}

class JsonAppException extends RuntimeException {}

class JsonAppStorage extends SplObjectStorage {}

class JsonHandlerHolder
{
    public function __construct(
        public Closure $handler,
    ) {}
}

class JsonSerializesHandler implements JsonSerializable
{
    /**
     * @return array<string, Closure>
     */
    public function jsonSerialize(): array
    {
        return ['inner' => fn (): int => 1];
    }
}

class JsonNoProperties {}

class JsonOnlyStatic
{
    private static int $count = 3;

    public static function count(): int
    {
        return self::$count;
    }
}

class JsonPublicNotSet
{
    public int $id;
}

class JsonPublicNotSetPrivateSet
{
    public int $id;

    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';
}

#[AllowDynamicProperties]
class JsonDynamicPrivate
{
    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';
}

#[AllowDynamicProperties]
class JsonDynamicParent {}

class JsonDynamicInheritedPrivate extends JsonDynamicParent
{
    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';
}

class JsonPublicAndPrivate
{
    public string $name = 'Ada';

    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';
}

class JsonPrivateSerializable implements JsonSerializable
{
    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';

    /**
     * @return array<string, int>
     */
    public function jsonSerialize(): array
    {
        return ['id' => 7];
    }
}

class JsonPrivateSelfSerializable implements JsonSerializable
{
    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';

    public function jsonSerialize(): self
    {
        return $this;
    }
}

class JsonPrivateOnly
{
    /** @phpstan-ignore property.onlyWritten */
    private string $secret = 'hunter2';
}

class JsonProtectedOnly
{
    /** @phpstan-ignore property.onlyWritten */
    protected string $secret = 'hunter2';
}

class JsonPrivateNull
{
    /** @phpstan-ignore property.onlyWritten */
    private ?string $secret = null;
}

class JsonPrivateEmptyArray
{
    /** @phpstan-ignore property.onlyWritten */
    private array $items = [];
}

class JsonPrivateInParent extends JsonPrivateOnly {}

class JsonHiddenAccount
{
    public string $name = 'Ada';

    #[Hidden]
    public string $password = 'secret';
}

class JsonHiddenSelfAccount implements JsonSerializable
{
    public string $name = 'Ada';

    #[Hidden]
    public string $password = 'secret';

    public function jsonSerialize(): self
    {
        return $this;
    }
}

class JsonHiddenOnly
{
    #[Hidden]
    public string $password = 'secret';

    private string $note = 'private';
}

class JsonHiddenOnlyPublic
{
    #[Hidden]
    public string $password = 'secret';
}

class JsonHiddenMisplaced
{
    public string $name = 'Ada';

    #[Hidden]
    protected string $password = 'secret';
}

class JsonHiddenChosen implements JsonSerializable
{
    #[Hidden]
    public string $password = 'secret';

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return ['password' => $this->password];
    }
}

function jsonEncodeFailure(
    Closure $make,
): ?JsonException {
    try {
        JsonEncoder::encode($make());
    } catch (JsonException $exception) {
        return $exception;
    }

    return null;
}

it('writes a date as an RFC 3339 string with its offset', function (DateTimeInterface $date, string $expected): void {
    expect(JsonEncoder::encode($date))->toBe($expected);
})->with([
    'immutable in New York with microseconds' => [
        new DateTimeImmutable('2026-12-18 09:30:00.123456', new DateTimeZone('America/New_York')),
        '"2026-12-18T09:30:00-05:00"',
    ],
    'mutable' => [
        new DateTime('2026-12-18 09:30:00', new DateTimeZone('Europe/Berlin')),
        '"2026-12-18T09:30:00+01:00"',
    ],
    'UTC' => [
        new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC')),
        '"2026-12-18T09:30:00+00:00"',
    ],
]);

it('writes dates in nested arrays and in public properties of nested objects', function (): void {
    $date = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC'));
    $inner = new class ($date)
    {
        public string $name = 'inner';

        protected string $hidden = 'secret';

        private string $alsoHidden = 'secret';

        public function __construct(
            public DateTimeImmutable $at,
        ) {}
    };
    $value = [
        'list' => [$date, 'x', $date],
        'map' => ['b' => 1, 'a' => ['when' => $date]],
        'object' => $inner,
    ];

    $expected = '{"list":["2026-12-18T09:30:00+00:00","x","2026-12-18T09:30:00+00:00"],'
        . '"map":{"b":1,"a":{"when":"2026-12-18T09:30:00+00:00"}},'
        . '"object":{"name":"inner","at":"2026-12-18T09:30:00+00:00"}}';

    expect(JsonEncoder::encode($value))->toBe($expected);
});

it('keeps the form of a date class that implements JsonSerializable', function (): void {
    $date = new class ('2026-12-18 09:30:00', new DateTimeZone(
        'UTC',
    )) extends DateTimeImmutable implements JsonSerializable
    {
        public function jsonSerialize(): string
        {
            return $this->format('d/m/Y');
        }
    };

    expect(JsonEncoder::encode(['at' => $date]))->toBe('{"at":"18\/12\/2026"}');
});

it('writes a date inside the result of jsonSerialize', function (): void {
    $resource = new readonly class (new DateTimeImmutable(
        '2026-12-18 09:30:00',
        new DateTimeZone('UTC'),
    )) implements JsonSerializable
    {
        public function __construct(
            private DateTimeImmutable $createdAt,
        ) {}

        /**
         * @return array<string, mixed>
         */
        public function jsonSerialize(): array
        {
            return ['id' => 1, 'created' => ['at' => $this->createdAt]];
        }
    };

    expect(JsonEncoder::encode($resource))->toBe('{"id":1,"created":{"at":"2026-12-18T09:30:00+00:00"}}');
});

it('writes dates held by an ArrayObject', function (): void {
    $date = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC'));

    expect(JsonEncoder::encode(new ArrayObject(['at' => $date])))->toBe('{"at":"2026-12-18T09:30:00+00:00"}')
        ->and(JsonEncoder::encode(new ArrayIterator([$date])))->toBe('{"0":"2026-12-18T09:30:00+00:00"}');
});

it('leaves the given arrays and objects unchanged, also behind a reference', function (): void {
    $date = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC'));
    $shared = $date;
    $object = new stdClass();
    $object->at = $date;
    $nested = ['inner' => &$shared];
    $value = ['ref' => &$shared, 'nested' => $nested, 'object' => $object];

    $json = JsonEncoder::encode($value);

    expect($json)->toBe(
        '{"ref":"2026-12-18T09:30:00+00:00","nested":{"inner":"2026-12-18T09:30:00+00:00"},"object":{"at":"2026-12-18T09:30:00+00:00"}}',
    )
        ->and($shared)->toBe($date)
        ->and($value['ref'])->toBe($date)
        ->and($nested['inner'])->toBe($date)
        ->and($object->at)->toBe($date);
});

it('encodes values without dates exactly as json_encode does', function (Closure $make, int $flags): void {
    expect(JsonEncoder::encode($make(), $flags))->toBe(json_encode($make(), $flags | JSON_THROW_ON_ERROR));
})->with(function (): Generator {
    $lazy = static function (bool $proxy): Closure {
        return static function () use ($proxy): object {
            $reflection = new ReflectionClass(JsonLazySource::class);
            $initializer = static fn (): JsonLazySource => new JsonLazySource();

            return $proxy
                ? $reflection->newLazyProxy($initializer)
                : $reflection->newLazyGhost(static function (JsonLazySource $object): void {
                    $object->__construct();
                });
        };
    };
    $values = [
        'integer' => fn (): int => 42,
        'string' => fn (): string => 'a/b <tag> & "quote" \'single\' é',
        'boolean' => fn (): bool => true,
        'null' => fn (): null => null,
        'float' => fn (): float => 0.1 + 0.2,
        'whole float' => fn (): float => 10.0,
        'empty array' => fn (): array => [],
        'empty object' => fn (): object => new stdClass(),
        'list' => fn (): array => [1, 'two', [3]],
        'map' => fn (): array => ['b' => 1, 'a' => ['c' => null]],
        'numeric string keys' => fn (): object => (object) ['1' => 'a', '2' => 'b'],
        'backed enum' => fn (): JsonSuit => JsonSuit::Hearts,
        'enum in array' => fn (): array => ['suit' => JsonSuit::Hearts],
        'serializable enum' => fn (): JsonSuitSerializable => JsonSuitSerializable::Spades,
        'hooked and uninitialized properties' => fn (): JsonHookedObject => new JsonHookedObject(),
        'lazy ghost' => $lazy(false),
        'lazy proxy' => $lazy(true),
        'duration' => fn (): object => Duration::fromSeconds(90),
        'ArrayObject' => fn (): ArrayObject => new ArrayObject(['a' => 1, 'b' => [2]]),
        'ArrayObject subclass' => fn (): JsonArrayObjectChild => new JsonArrayObjectChild(['a' => 1]),
        'jsonSerialize returning itself' => fn (): JsonSelfSerializable => new JsonSelfSerializable(),
    ];

    foreach ($values as $name => $make) {
        yield $name => [$make, 0];
    }

    $flagged = fn (): array => ['url' => 'a/b', 'tag' => '<a href="x">&\'</a>', 'n' => 1.0, 'list' => [1, 2]];

    yield 'unescaped slashes' => [$flagged, JSON_UNESCAPED_SLASHES];
    yield 'hex flags' => [$flagged, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT];
    yield 'pretty print' => [$flagged, JSON_PRETTY_PRINT];
    yield 'force object' => [$flagged, JSON_FORCE_OBJECT];
    yield 'preserve zero fraction' => [$flagged, JSON_PRESERVE_ZERO_FRACTION];
});

it('returns arrays and objects without dates as they were given', function (): void {
    $object = new stdClass();
    $object->items = [1, 'two'];
    $arrayObject = new ArrayObject(['a' => 1]);
    $list = [1, ['inner' => $object], $arrayObject, JsonSuit::Hearts];

    expect(JsonEncoder::normalize($object))->toBe($object)
        ->and(JsonEncoder::normalize($arrayObject))->toBe($arrayObject)
        ->and(JsonEncoder::normalize($list))->toBe($list)
        ->and(JsonEncoder::normalize($list)[1]['inner'])->toBe($object);
});

it('encodes the same object twice in one value', function (): void {
    $shared = new stdClass();
    $shared->at = new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('UTC'));
    $counter = new JsonCallCounter();
    $serializable = new JsonCountingSerializable('plain', $counter);
    $value = ['a' => $shared, 'b' => [$shared, $shared], 'c' => $serializable, 'd' => $serializable];
    $at = '{"at":"2026-12-18T09:30:00+00:00"}';

    expect(JsonEncoder::encode($value))->toBe(
        '{"a":' . $at . ',"b":[' . $at . ',' . $at . '],"c":{"id":1},"d":{"id":1}}',
    );
});

it('throws a JsonException for a value that contains itself', function (Closure $make, bool $sameAsNative): void {
    $thrown = null;

    try {
        JsonEncoder::encode($make());
    } catch (JsonException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(JsonException::class);

    if ($sameAsNative) {
        try {
            json_encode($make(), JSON_THROW_ON_ERROR);
        } catch (JsonException $native) {
            expect($thrown->getCode())->toBe($native->getCode())
                ->and($thrown->getMessage())->toBe($native->getMessage());
        }
    }
})->with([
    'object cycle' => [
        function (): object {
            $object = new stdClass();
            $object->self = $object;

            return $object;
        },
        true,
    ],
    'object cycle through jsonSerialize' => [
        fn (): JsonSerializable => new class () implements JsonSerializable
        {
            public function jsonSerialize(): array
            {
                return ['again' => $this];
            }
        },
        true,
    ],
    'array cycle by reference' => [
        function (): array {
            $array = [];
            $array['me'] = &$array;

            return $array;
        },
        false,
    ],
]);

it(
    'accepts and refuses the same nesting depth as json_encode',
    function (bool $objects, int $levels, bool $empty): void {
        $make = function () use ($objects, $levels, $empty): array|object {
            $innermost = $objects ? new stdClass() : [];

            if (
                !$empty
                && $objects
            ) {
                $innermost->leaf = 1;
            }

            if (
                !$empty
                && !$objects
            ) {
                $innermost = [1];
            }

            $value = $innermost;

            for ($level = 1; $level < $levels; $level++) {
                $value = $objects ? (object) ['child' => $value] : [$value];
            }

            return $value;
        };

        try {
            $expected = json_encode($make(), JSON_THROW_ON_ERROR);
        } catch (JsonException $native) {
            expect(fn () => JsonEncoder::encode($make()))->toThrow(JsonException::class, $native->getMessage());

            return;
        }

        expect(JsonEncoder::encode($make()))->toBe($expected);
    },
)->with(function (): Generator {
    foreach ([false, true] as $objects) {
        foreach ([512, 513] as $levels) {
            foreach ([true, false] as $empty) {
                yield ($objects ? 'objects' : 'arrays') . ", $levels levels, innermost " . ($empty ? 'empty' : 'not empty')
                    => [$objects, $levels, $empty];
            }
        }
    }
});

it('throws a JsonException for a value that cannot be encoded', function (Closure $make): void {
    expect(fn () => JsonEncoder::encode($make()))->toThrow(JsonException::class);
})->with([
    'invalid UTF-8' => [fn (): array => ['name' => "bad \xB1 byte", 'at' => new DateTimeImmutable()]],
    'enum without a value' => [fn (): array => ['kind' => JsonPlainEnum::One, 'at' => new DateTimeImmutable()]],
]);

it('calls jsonSerialize once, with or without a date in the result', function (string $mode, string $place): void {
    $counter = new JsonCallCounter();
    $item = new JsonCountingSerializable($mode, $counter);
    $holder = new class ($item)
    {
        public function __construct(
            public JsonCountingSerializable $child,
        ) {}
    };
    $value = match ($place) {
        'top' => $item,
        'array' => [$item],
        'property' => $holder,
    };
    $json = match ($mode) {
        'date' => '{"at":"2026-12-18T09:30:00+00:00"}',
        'plain' => '{"id":1}',
        'itself' => '{"label":"x"}',
    };
    $expected = match ($place) {
        'top' => $json,
        'array' => '[' . $json . ']',
        'property' => '{"child":' . $json . '}',
    };

    expect(JsonEncoder::encode($value))->toBe($expected)
        ->and($counter->calls)->toBe(1);
})->with(function (): Generator {
    foreach (['date', 'plain', 'itself'] as $mode) {
        foreach (['top', 'array', 'property'] as $place) {
            yield "$mode at $place" => [$mode, $place];
        }
    }
});

it('keeps an empty object for empty engine objects that can hold JSON data', function (Closure $make): void {
    expect(JsonEncoder::encode($make()))->toBe('{}');
})->with([
    'stdClass' => [fn (): object => new stdClass()],
    'ArrayObject' => [fn (): object => new ArrayObject()],
    'ArrayIterator' => [fn (): object => new ArrayIterator()],
    'RecursiveArrayIterator' => [fn (): object => new RecursiveArrayIterator()],
    'empty SimpleXMLElement' => [fn (): object => new SimpleXMLElement('<a/>')],
    'ArrayObject subclass' => [fn (): object => new JsonEmptyArrayObject()],
]);

it('keeps the form of engine objects that JSON can show', function (Closure $make, bool $datesDiffer = false): void {
    $value = $make();
    $native = json_encode($value, JSON_THROW_ON_ERROR);

    // A DatePeriod holds a date, which the encoder writes as RFC 3339 on purpose.
    expect(JsonEncoder::encode($value))->toBe(
        $datesDiffer ? str_replace(
            '{"date":"2026-01-01 00:00:00.000000","timezone_type":3,"timezone":"UTC"}',
            '"2026-01-01T00:00:00+00:00"',
            $native,
        ) : $native,
    );
})->with([
    'Duration' => [fn (): object => Duration::fromSeconds(90)],
    'BcMath Number' => [fn (): object => new Number('1.5')],
    'DateInterval' => [fn (): object => new DateInterval('P1D')],
    'DateTimeZone' => [fn (): object => new DateTimeZone('Europe/Paris')],
    'DatePeriod' => [fn (): object => new DatePeriod(
        new DateTimeImmutable('2026-01-01', new DateTimeZone('UTC')),
        new DateInterval('P1D'),
        2,
    ), true],
    'ReflectionClass' => [fn (): object => new ReflectionClass(stdClass::class)],
    'filled SimpleXMLElement' => [fn (): object => new SimpleXMLElement('<a><b>1</b></a>')],
]);

it('throws for an engine object that would be written as an empty object', function (Closure $make): void {
    expect(fn () => JsonEncoder::encode($make()))->toThrow(JsonException::class);
})->with(function (): Generator {
    $filled = new SplObjectStorage();
    $filled[new stdClass()] = 1;

    yield 'Closure' => [fn (): object => fn (): int => 1];
    yield 'Generator' => [fn (): object => (fn (): Generator => yield 1)()];
    yield 'Fiber' => [fn (): object => new Fiber(fn (): int => 1)];
    yield 'WeakMap' => [fn (): object => new WeakMap()];
    yield 'WeakReference' => [fn (): object => WeakReference::create(new stdClass())];
    yield 'SplObjectStorage filled' => [fn (): object => $filled];
    yield 'SplObjectStorage empty' => [fn (): object => new SplObjectStorage()];
    yield 'SplQueue' => [fn (): object => new SplQueue()];
    yield 'LimitIterator' => [fn (): object => new LimitIterator(new ArrayIterator([1]))];
    yield 'RuntimeException' => [fn (): object => new RuntimeException('failed')];
    yield 'app exception' => [fn (): object => new JsonAppException('failed')];
    yield 'SplFileInfo' => [fn (): object => new SplFileInfo('/tmp')];
    yield 'app class extending SplObjectStorage' => [fn (): object => new JsonAppStorage()];

    if (extension_loaded('gmp')) {
        yield 'GMP' => [fn (): object => gmp_init(5)];
    }
});

it('names the class and the path of the value it cannot write', function (Closure $make, string $expected): void {
    $message = null;

    try {
        JsonEncoder::encode($make());
    } catch (JsonException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toBe($expected);
})->with(function (): Generator {
    $link = fn (): int => 1;

    yield 'nested' => [
        fn (): array => ['account' => ['tags' => ['a', 'b', ['link' => $link]]]],
        'Closure cannot be written as JSON, at account.tags[2].link',
    ];
    yield 'the value itself' => [fn (): Closure => $link, 'Closure cannot be written as JSON'];
    yield 'inside a public property' => [
        fn (): JsonHandlerHolder => new JsonHandlerHolder($link),
        'Closure cannot be written as JSON, at handler',
    ];
    yield 'inside the result of jsonSerialize' => [
        fn (): array => ['item' => new JsonSerializesHandler()],
        'Closure cannot be written as JSON, at item.inner',
    ];
    yield 'after a deeper sibling was walked' => [
        fn (): array => ['first' => ['second' => ['third' => new stdClass()]], 'last' => $link],
        'Closure cannot be written as JSON, at last',
    ];
    yield 'a key with a dot' => [
        fn (): array => ['a.b' => $link],
        'Closure cannot be written as JSON, at ["a.b"]',
    ];
    yield 'inside a Randomizer engine' => [
        fn (): Randomizer => new Randomizer(),
        get_debug_type(new Randomizer()->engine) . ' cannot be written as JSON, at engine',
    ];
});

it('throws an exception that is a JsonException with a context and a suggestion', function (): void {
    $exception = jsonEncodeFailure(fn (): array => ['link' => fn (): int => 1]);

    expect($exception)
        ->toBeInstanceOf(UnencodableValueException::class)
        ->toBeInstanceOf(JsonException::class)
        ->toBeInstanceOf(DetailedExceptionInterface::class)
        ->and($exception->getCode())->toBe(JSON_ERROR_UNSUPPORTED_TYPE)
        ->and($exception->getContext())->toBe('JSON would hold an empty object, {}, and the data would be lost')
        ->and($exception->getSuggestion())->not->toBeEmpty()
        ->and(is_subclass_of(MarkoException::class, DetailedExceptionInterface::class))->toBeTrue();
});

it(
    'suggests how to replace a closure, an iterator and any other object',
    function (Closure $make, string $expected): void {
        expect(jsonEncodeFailure($make)?->getSuggestion())->toBe($expected);
    },
)->with([
    'closure' => [fn (): Closure => fn (): int => 1, 'Call the closure and pass its result'],
    'generator' => [
        fn (): Generator => (fn (): Generator => yield 1)(),
        'Pass an array, for example with iterator_to_array()',
    ],
    'iterator' => [
        fn (): LimitIterator => new LimitIterator(new ArrayIterator([1])),
        'Pass an array, for example with iterator_to_array()',
    ],
    'exception' => [
        fn (): RuntimeException => new RuntimeException('failed'),
        'Pass the data to send as an array, a string or a number',
    ],
]);

it('throws from normalize too', function (): void {
    expect(fn () => JsonEncoder::normalize(['account' => ['link' => fn (): int => 1]]))
        ->toThrow(UnencodableValueException::class, 'Closure cannot be written as JSON, at account.link');
});

it('keeps an empty object for a class that has nothing to lose', function (Closure $make): void {
    expect(JsonEncoder::encode($make()))->toBe('{}');
})->with([
    'no properties' => [fn (): object => new JsonNoProperties()],
    'only a static property' => [fn (): object => new JsonOnlyStatic()],
    'public typed properties that are not set' => [fn (): object => new JsonPublicNotSet()],
    'public not set, private set' => [fn (): object => new JsonPublicNotSetPrivateSet()],
    'private set, AllowDynamicProperties on the class' => [fn (): object => new JsonDynamicPrivate()],
    'private set, AllowDynamicProperties on the parent' => [fn (): object => new JsonDynamicInheritedPrivate()],
]);

it('keeps writing only the public properties of a class that also has private ones', function (): void {
    expect(JsonEncoder::encode(new JsonPublicAndPrivate()))->toBe('{"name":"Ada"}');
});

it(
    'throws for a class that keeps all its state in non-public properties',
    function (Closure $make): void {
        expect(fn () => JsonEncoder::encode(['item' => $make()]))->toThrow(UnencodableValueException::class);
    },
)->with([
    'private' => [fn (): object => new JsonPrivateOnly()],
    'protected' => [fn (): object => new JsonProtectedOnly()],
    'private in a parent' => [fn (): object => new JsonPrivateInParent()],
    'private and null' => [fn (): object => new JsonPrivateNull()],
    'private and empty' => [fn (): object => new JsonPrivateEmptyArray()],
    'anonymous class' => [fn (): object => new class ()
    {
        /** @phpstan-ignore property.onlyWritten */
        private string $secret = 'hunter2';
    }],
]);

it(
    'suggests JsonSerializable for a class with only non-public properties and never shows their values',
    function (): void {
        $exception = jsonEncodeFailure(fn (): array => ['item' => new JsonPrivateOnly()]);
        $texts = [$exception?->getMessage(), $exception?->getContext(), $exception?->getSuggestion()];

        expect($exception)
            ->toBeInstanceOf(UnencodableValueException::class)
            ->and($exception->getMessage())->toBe('JsonPrivateOnly cannot be written as JSON, at item')
            ->and($exception->getContext())->toBe('JSON would hold an empty object, {}, and the data would be lost')
            ->and($exception->getSuggestion())->toContain('JsonSerializable')
            ->and(implode(' ', $texts))->not->toContain('hunter2');
    },
);

it(
    'keeps the form of a JsonSerializable class with only private state',
    function (Closure $make, string $expected): void {
        expect(JsonEncoder::encode($make()))->toBe($expected);
    },
)->with([
    'returns an array' => [fn (): object => new JsonPrivateSerializable(), '{"id":7}'],
]);

it('throws for a class with only private state whose jsonSerialize returns the object itself', function (): void {
    $exception = jsonEncodeFailure(fn (): array => ['item' => new JsonPrivateSelfSerializable()]);

    expect($exception)
        ->toBeInstanceOf(UnencodableValueException::class)
        ->and($exception->getMessage())->toBe('JsonPrivateSelfSerializable cannot be written as JSON, at item');
});

it('writes a Uri as its string without normalizing it', function (): void {
    $uri = new Uri('HTTPS://Example.com/%7eada?q=a%20b#top');

    expect(JsonEncoder::encode($uri))->toBe('"HTTPS:\/\/Example.com\/%7eada?q=a%20b#top"');
});

it('writes a Url as its ASCII string', function (): void {
    $url = new Url('https://münchen.example/a b');

    expect(JsonEncoder::encode($url))->toBe('"https:\/\/xn--mnchen-3ya.example\/a%20b"');
});

it('replaces a Uri in normalize without changing the given object', function (): void {
    $uri = new Uri('https://example.com/a');
    $value = ['link' => $uri];

    expect(JsonEncoder::normalize($value))->toBe(['link' => 'https://example.com/a'])
        ->and($value['link'])->toBe($uri);
});

it('writes a Uri and a Url at any depth and in the result of jsonSerialize', function (): void {
    $uri = new Uri('https://example.com/a');
    $url = new Url('https://example.com/b');
    $holder = new class ($uri)
    {
        public function __construct(
            public Uri $link,
        ) {}
    };
    $resource = new readonly class ($url) implements JsonSerializable
    {
        public function __construct(
            private Url $link,
        ) {}

        /**
         * @return array<string, mixed>
         */
        public function jsonSerialize(): array
        {
            return ['link' => $this->link];
        }
    };

    $value = [
        'list' => [[$uri]],
        'holder' => $holder,
        'resource' => $resource,
        'bag' => new ArrayObject(['u' => $url]),
    ];

    expect(JsonEncoder::encode($value))->toBe(
        '{"list":[["https:\/\/example.com\/a"]],"holder":{"link":"https:\/\/example.com\/a"},'
        . '"resource":{"link":"https:\/\/example.com\/b"},"bag":{"u":"https:\/\/example.com\/b"}}',
    );
});

it('leaves a hidden property out', function (mixed $value, string $json): void {
    expect(JsonEncoder::encode($value))->toBe($json);
})->with([
    'the value itself' => [new JsonHiddenAccount(), '{"name":"Ada"}'],
    'nested in arrays and objects' => [
        ['list' => [[new JsonHiddenAccount()]], 'holder' => (object) ['account' => new JsonHiddenAccount()]],
        '{"list":[[{"name":"Ada"}]],"holder":{"account":{"name":"Ada"}}}',
    ],
    'inside the result of jsonSerialize' => [
        new readonly class (new JsonHiddenAccount()) implements JsonSerializable
        {
            public function __construct(
                private JsonHiddenAccount $account,
            ) {}

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return ['account' => $this->account];
            }
        },
        '{"account":{"name":"Ada"}}',
    ],
    'next to a date' => [
        (object) ['at' => new DateTimeImmutable('2026-12-18T09:30:00-05:00'), 'account' => new JsonHiddenAccount()],
        '{"at":"2026-12-18T09:30:00-05:00","account":{"name":"Ada"}}',
    ],
    'when jsonSerialize returns the object itself' => [
        new JsonHiddenSelfAccount(),
        '{"name":"Ada"}',
    ],
]);

it('leaves a hidden property out when normalizing', function (): void {
    $account = new JsonHiddenAccount();

    $result = JsonEncoder::normalize(['account' => $account]);

    expect($result['account'])->toEqual((object) ['name' => 'Ada'])
        ->and($account->password)->toBe('secret');
});

it('writes an empty object when every property is hidden', function (object $value): void {
    expect(JsonEncoder::encode($value))->toBe('{}');
})->with([
    'only hidden' => [new JsonHiddenOnlyPublic()],
    'with private state next to it' => [new JsonHiddenOnly()],
]);

it('throws for a misplaced hidden attribute', function (Closure $call): void {
    expect($call)->toThrow(HiddenPropertyException::class);
})->with([
    'encode' => [fn (): string => JsonEncoder::encode(new JsonHiddenMisplaced())],
    'normalize' => [fn (): mixed => JsonEncoder::normalize([new JsonHiddenMisplaced()])],
]);

it('keeps the form a class chooses in jsonSerialize, also for a hidden property', function (): void {
    expect(JsonEncoder::encode(new JsonHiddenChosen()))->toBe('{"password":"secret"}');
});
