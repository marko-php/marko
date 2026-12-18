<?php

declare(strict_types=1);

use Marko\Core\Support\JsonEncoder;
use Time\Duration;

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
