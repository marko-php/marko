<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\InvalidBindingException;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Tests\Query\BracketDialectQueryBuilder;
use Marko\Database\Tests\Query\RecordingQueryConnection;

enum ValueConversionStatus: string
{
    case Published = 'published';
}

enum ValueConversionPriority: int
{
    case Low = 1;
    case High = 3;
}

enum ValueConversionPure
{
    case Draft;
}

function valueBuilder(
    RecordingQueryConnection $connection,
    ?DatabaseTimezoneConfig $databaseTimezoneConfig = null,
): BracketDialectQueryBuilder {
    $factory = new readonly class ($connection, $databaseTimezoneConfig) implements QueryBuilderFactoryInterface
    {
        public function __construct(
            private ConnectionInterface $connection,
            private ?DatabaseTimezoneConfig $databaseTimezoneConfig,
        ) {}

        public function create(): QueryBuilderInterface
        {
            return new BracketDialectQueryBuilder($this->connection, $this, $this->databaseTimezoneConfig);
        }
    };

    return new BracketDialectQueryBuilder($connection, $factory, $databaseTimezoneConfig);
}

describe('SqlQueryBuilder value conversion', function (): void {
    it('binds a date in where() in the database timezone, whatever the PHP default timezone', function (): void {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');

        try {
            $connection = new RecordingQueryConnection();
            $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

            valueBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))
                ->table('posts')
                ->where('created_at', '>', $date)
                ->get();
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        expect($connection->lastQueryBindings)->toBe(['2026-03-02 02:00:00']);
    });

    it('binds the backing value of an enum in where() and whereIn()', function (): void {
        $connection = new RecordingQueryConnection();

        valueBuilder($connection)
            ->table('posts')
            ->where('status', '=', ValueConversionStatus::Published)
            ->whereIn('priority', [ValueConversionPriority::High, ValueConversionPriority::Low])
            ->get();

        expect($connection->lastQueryBindings)->toBe(['published', 3, 1]);
    });

    it('converts dates and enums in orWhere() and whereNotIn()', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        valueBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))
            ->table('posts')
            ->where('id', '=', 1)
            ->orWhere('created_at', '<', $date)
            ->orWhere('status', '=', ValueConversionStatus::Published)
            ->whereNotIn('priority', [ValueConversionPriority::High])
            ->get();

        expect($connection->lastQueryBindings)->toBe([1, '2026-03-01 21:00:00', 'published', 3]);
    });

    it('converts dates and enums in raw expression bindings', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));
        $timezoneConfig = DatabaseTimezoneConfig::fromName('Asia/Tokyo');

        valueBuilder($connection, $timezoneConfig)
            ->table('posts')
            ->selectRaw('? AS day', [$date])
            ->whereRaw('created_at > ?', [$date])
            ->having('MAX(status) = ?', [ValueConversionStatus::Published])
            ->get();
        $builtBindings = $connection->lastQueryBindings;

        valueBuilder($connection, $timezoneConfig)->raw('SELECT ?, ?', [$date, ValueConversionStatus::Published]);

        expect($builtBindings)->toBe(['2026-03-01 21:00:00', '2026-03-01 21:00:00', 'published'])
            ->and($connection->lastQueryBindings)->toBe(['2026-03-01 21:00:00', 'published']);
    });

    it('keeps the names of named bindings in raw()', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

        valueBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))
            ->raw('SELECT :id, :day, :status', [
                'id' => 1,
                'day' => $date,
                'status' => ValueConversionStatus::Published,
            ]);

        expect($connection->lastQueryBindings)->toBe([
            'id' => 1,
            'day' => '2026-03-01 21:00:00',
            'status' => 'published',
        ]);
    });

    it('binds strings, ints, bools, null, arrays and Stringable objects as before', function (): void {
        $connection = new RecordingQueryConnection();
        $stringable = new class () implements Stringable
        {
            public function __toString(): string
            {
                return 'text';
            }
        };
        $values = ['text', 42, 1.5, true, false, null, ['a' => 1], $stringable];

        valueBuilder($connection)->table('posts')->whereRaw('x = ?', $values)->get();

        expect($connection->lastQueryBindings)->toBe($values);
    });

    it('binds a date that is also Stringable in the database timezone', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new class ('2026-03-01 12:00:00', new DateTimeZone(
            'UTC',
        )) extends DateTimeImmutable implements Stringable
        {
            public function __toString(): string
            {
                return $this->format('c');
            }
        };

        valueBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))
            ->table('posts')
            ->where('created_at', '>', $date)
            ->get();

        expect($connection->lastQueryBindings)->toBe(['2026-03-01 21:00:00']);
    });

    it('formats dates in UTC when no timezone config is given', function (): void {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $connection = new RecordingQueryConnection();
            $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

            valueBuilder($connection)->table('posts')->where('created_at', '>', $date)->get();
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        expect($connection->lastQueryBindings)->toBe(['2026-03-01 17:00:00']);
    });

    it('throws for a pure enum and names the column', function (): void {
        $connection = new RecordingQueryConnection();

        try {
            valueBuilder($connection)->table('posts')->where('status', '=', ValueConversionPure::Draft);
            $exception = null;
        } catch (InvalidBindingException $exception) {
        }

        expect($exception)->toBeInstanceOf(InvalidBindingException::class)
            ->and($exception->getMessage())->toContain('status')
            ->toContain(ValueConversionPure::class)
            ->and($exception->getSuggestion())->toContain('backed enum');
    });

    it('converts dates and enums in insert(), update() and upsert()', function (): void {
        $connection = new RecordingQueryConnection();
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));
        $builder = valueBuilder($connection, DatabaseTimezoneConfig::fromName('Asia/Tokyo'))->table('posts');

        $builder->insert(['created_at' => $date, 'status' => ValueConversionStatus::Published]);
        $insertBindings = $connection->lastExecuteBindings;

        $builder->where('id', '=', 1)->update(['created_at' => $date, 'status' => ValueConversionStatus::Published]);
        $updateBindings = $connection->lastExecuteBindings;

        $builder->upsert(
            [
                ['id' => 1, 'created_at' => $date, 'status' => ValueConversionStatus::Published],
                ['id' => 2, 'created_at' => $date, 'status' => ValueConversionStatus::Published],
            ],
            ['id'],
        );

        expect($insertBindings)->toBe(['2026-03-01 21:00:00', 'published'])
            ->and($updateBindings)->toBe(['2026-03-01 21:00:00', 'published', 1])
            ->and($connection->lastExecuteBindings)->toBe([
                1,
                '2026-03-01 21:00:00',
                'published',
                2,
                '2026-03-01 21:00:00',
                'published',
            ]);
    });
});
