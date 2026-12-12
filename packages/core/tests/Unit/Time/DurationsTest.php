<?php

declare(strict_types=1);

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

describe('Durations', function (): void {
    it('builds a duration from whole seconds and minutes', function (): void {
        expect(Durations::ofSeconds(90, 'cache.default_ttl'))->toEqual(Duration::fromSeconds(90))
            ->and(Durations::ofMinutes(2, 'session.lifetime'))->toEqual(Duration::fromMinutes(2));
    });

    it('throws InvalidDurationException naming the source when the value is negative', function (): void {
        $seconds = null;
        $minutes = null;

        try {
            Durations::ofSeconds(-5, 'cache.default_ttl');
        } catch (InvalidDurationException $seconds) {
        }

        try {
            Durations::ofMinutes(-2, '--timeout');
        } catch (InvalidDurationException $minutes) {
        }

        expect($seconds)->toBeInstanceOf(InvalidDurationException::class)
            ->and($seconds->getMessage())->toContain('cache.default_ttl')
            ->toContain('-5')
            ->and($seconds->getSuggestion())->not->toBeEmpty()
            ->and($minutes)->toBeInstanceOf(InvalidDurationException::class)
            ->and($minutes->getMessage())->toContain('--timeout')
            ->toContain('-2');
    });

    it(
        'throws InvalidDurationException naming the source when the value is beyond the representable range',
        function (): void {
            $seconds = null;
            $minutes = null;

            try {
                Durations::ofSeconds(9_223_372_036, 'cache.default_ttl');
            } catch (InvalidDurationException $seconds) {
            }

            try {
                Durations::ofMinutes(PHP_INT_MAX, '--timeout');
            } catch (InvalidDurationException $minutes) {
            }

            expect($seconds)->toBeInstanceOf(InvalidDurationException::class)
                ->and($seconds->getMessage())->toContain('cache.default_ttl')
                ->toContain('9223372036')
                ->and($seconds->getSuggestion())->not->toBeEmpty()
                ->and($minutes)->toBeInstanceOf(InvalidDurationException::class)
                ->and($minutes->getMessage())->toContain('--timeout')
                ->toContain((string) PHP_INT_MAX);
        },
    );

    it('converts a duration to whole seconds, rounding a fraction up', function (): void {
        expect(Durations::toSeconds(Duration::fromSeconds(90)))->toBe(90)
            ->and(Durations::toSeconds(Duration::fromMilliseconds(1500)))->toBe(2)
            ->and(Durations::toSeconds(Duration::fromNanoseconds(1)))->toBe(1)
            ->and(Durations::toSeconds(Duration::fromSeconds(0)))->toBe(0);
    });

    it('converts a duration to whole milliseconds, rounding a fraction up', function (): void {
        expect(Durations::toMilliseconds(Duration::fromSeconds(2)))->toBe(2000)
            ->and(Durations::toMilliseconds(Duration::fromMilliseconds(1500)))->toBe(1500)
            ->and(Durations::toMilliseconds(Duration::fromNanoseconds(1_500_001)))->toBe(2)
            ->and(Durations::toMilliseconds(Duration::fromNanoseconds(1)))->toBe(1)
            ->and(Durations::toMilliseconds(Duration::fromSeconds(9_223_372_035)))->toBe(9_223_372_035_000);
    });

    it('converts a duration to float seconds', function (): void {
        expect(Durations::toFloatSeconds(Duration::fromMilliseconds(1500)))->toBe(1.5)
            ->and(Durations::toFloatSeconds(Duration::fromSeconds(3)))->toBe(3.0);
    });

    it('throws InvalidDurationException when asked to convert a negative duration', function (): void {
        $negative = Duration::fromSeconds(5)->negate();
        $messages = [];

        foreach (['toSeconds', 'toMilliseconds', 'toFloatSeconds'] as $method) {
            try {
                Durations::$method($negative);
            } catch (InvalidDurationException $exception) {
                $messages[$method] = $exception->getMessage();
            }
        }

        expect($messages)->toHaveKeys(['toSeconds', 'toMilliseconds', 'toFloatSeconds'])
            ->and($messages['toSeconds'])->toContain('toSeconds');
    });

    it('returns the instant a duration after the given instant, keeping microseconds and timezone', function (): void {
        $instant = new DateTimeImmutable('2026-03-01 10:00:00.250000', new DateTimeZone('Europe/Amsterdam'));

        $result = Durations::after($instant, Duration::fromMilliseconds(90_500));

        expect($result->format('Y-m-d H:i:s.u'))->toBe('2026-03-01 10:01:30.750000')
            ->and($result->getTimezone()->getName())->toBe('Europe/Amsterdam')
            ->and(Durations::after($instant, Duration::fromMilliseconds(750))->format('H:i:s.u'))
            ->toBe('10:00:01.000000')
            ->and(Durations::after($instant, Duration::fromNanoseconds(999))->format('H:i:s.u'))
            ->toBe('10:00:00.250000')
            ->and(Durations::after(
                new DateTimeImmutable('1969-12-31 23:59:59.750000 UTC'),
                Duration::fromMilliseconds(500),
            )->format('Y-m-d H:i:s.u'))->toBe('1970-01-01 00:00:00.250000')
            ->and(Durations::after(
                new DateTimeImmutable('1969-12-31 23:59:58.250000 UTC'),
                Duration::fromSeconds(1),
            )->format('Y-m-d H:i:s.u'))->toBe('1969-12-31 23:59:59.250000');
    });

    it('returns the instant a duration before the given instant', function (): void {
        $instant = new DateTimeImmutable('2026-03-01 10:01:30.750000', new DateTimeZone('Europe/Amsterdam'));

        expect(Durations::before($instant, Duration::fromMilliseconds(90_500))->format('Y-m-d H:i:s.u'))
            ->toBe('2026-03-01 10:00:00.250000')
            ->and(Durations::before($instant, Duration::fromMilliseconds(750))->format('H:i:s.u'))
            ->toBe('10:01:30.000000')
            ->and(Durations::before($instant, Duration::fromMilliseconds(1_000))->format('H:i:s.u'))
            ->toBe('10:01:29.750000')
            ->and(Durations::before($instant, Duration::fromMilliseconds(900))->format('H:i:s.u'))
            ->toBe('10:01:29.850000')
            ->and(Durations::before($instant, Duration::fromNanoseconds(999))->format('H:i:s.u'))
            ->toBe('10:01:30.750000')
            ->and(Durations::before(
                new DateTimeImmutable('1970-01-01 00:00:00.250000 UTC'),
                Duration::fromMilliseconds(500),
            )->format('Y-m-d H:i:s.u'))->toBe('1969-12-31 23:59:59.750000')
            ->and(Durations::before($instant, Duration::fromSeconds(0))->format('H:i:s.u'))
            ->toBe('10:01:30.750000');
    });

    it('counts elapsed time across a daylight saving change in both directions', function (): void {
        $newYork = new DateTimeZone('America/New_York');
        $beforeChange = (new DateTimeImmutable('2026-11-01T05:30:00Z'))->setTimezone($newYork);
        $afterChange = (new DateTimeImmutable('2026-11-01T06:30:00Z'))->setTimezone($newYork);

        $later = Durations::after($beforeChange, Duration::fromMinutes(60));
        $earlier = Durations::before($afterChange, Duration::fromMinutes(60));
        $ninetySecondsBack = Durations::before($afterChange, Duration::fromSeconds(90));

        expect($beforeChange->format('H:i T'))->toBe('01:30 EDT')
            ->and($afterChange->format('H:i T'))->toBe('01:30 EST')
            ->and($later->format('H:i:s T'))->toBe('01:30:00 EST')
            ->and($later->getTimestamp())->toBe($afterChange->getTimestamp())
            ->and($earlier->format('H:i:s T'))->toBe('01:30:00 EDT')
            ->and($earlier->getTimestamp())->toBe($beforeChange->getTimestamp())
            ->and($ninetySecondsBack->format('H:i:s T'))->toBe('01:28:30 EST')
            ->and($later->getTimezone()->getName())->toBe('America/New_York');
    });

    it('throws InvalidDurationException when adding or subtracting a negative duration', function (): void {
        $instant = new DateTimeImmutable('2026-03-01 10:00:00 UTC');
        $negative = Duration::fromSeconds(5)->negate();
        $messages = [];

        foreach (['after', 'before'] as $method) {
            try {
                Durations::$method($instant, $negative);
            } catch (InvalidDurationException $exception) {
                $messages[$method] = $exception->getMessage();
            }
        }

        expect($messages)->toHaveKeys(['after', 'before'])
            ->and($messages['after'])->toContain('after')
            ->and($messages['before'])->toContain('before');
    });

    it('returns the duration between two instants', function (): void {
        $from = new DateTimeImmutable('2026-03-01 10:00:00.900000 UTC');

        expect(Durations::between($from, new DateTimeImmutable('2026-03-01 10:01:30.400000 UTC')))
            ->toEqual(Duration::fromMilliseconds(89_500))
            ->and(Durations::between(
                new DateTimeImmutable('1969-12-31 23:59:59.750000 UTC'),
                new DateTimeImmutable('1970-01-01 00:00:00.250000 UTC'),
            ))->toEqual(Duration::fromMilliseconds(500))
            ->and(Durations::between(
                new DateTimeImmutable('2026-03-01 10:00:00 Europe/Amsterdam'),
                new DateTimeImmutable('2026-03-01 09:00:05 UTC'),
            ))->toEqual(Duration::fromSeconds(5));
    });

    it('returns a zero duration when the second instant is not after the first', function (): void {
        $instant = new DateTimeImmutable('2026-03-01 10:00:00.500000 UTC');

        expect(Durations::between($instant, $instant))->toEqual(Duration::fromSeconds(0))
            ->and(Durations::between($instant, new DateTimeImmutable('2026-03-01 10:00:00.499999 UTC')))
            ->toEqual(Duration::fromSeconds(0))
            ->and(Durations::between($instant, new DateTimeImmutable('2026-02-01 00:00:00 UTC')))
            ->toEqual(Duration::fromSeconds(0));
    });

    it('describes whole and fractional durations in seconds with the right plural', function (): void {
        expect(Durations::describe(Duration::fromSeconds(90)))->toBe('90 seconds')
            ->and(Durations::describe(Duration::fromSeconds(1)))->toBe('1 second')
            ->and(Durations::describe(Duration::fromSeconds(0)))->toBe('0 seconds')
            ->and(Durations::describe(Duration::fromMilliseconds(1500)))->toBe('1.5 seconds')
            ->and(Durations::describe(Duration::fromMilliseconds(250)))->toBe('0.25 seconds')
            ->and(Durations::describe(Duration::fromMilliseconds(1001)))->toBe('1.001 seconds')
            ->and(Durations::describe(Duration::fromMinutes(2)))->toBe('120 seconds');
    });

    it('rounds a describe fraction to milliseconds, carrying into the whole seconds', function (): void {
        expect(Durations::describe(Duration::fromMicroseconds(1_999_900)))->toBe('2 seconds')
            ->and(Durations::describe(Duration::fromMicroseconds(1_000_400)))->toBe('1 second')
            ->and(Durations::describe(Duration::fromMicroseconds(1_000_500)))->toBe('1.001 seconds')
            ->and(Durations::describe(Duration::fromMicroseconds(59_999_600)))->toBe('60 seconds');
    });

    it('describes a nonzero duration below half a millisecond as one millisecond, never as zero', function (): void {
        expect(Durations::describe(Duration::fromNanoseconds(1)))->toBe('0.001 seconds')
            ->and(Durations::describe(Duration::fromMicroseconds(400)))->toBe('0.001 seconds')
            ->and(Durations::describe(Duration::fromMicroseconds(500)))->toBe('0.001 seconds');
    });

    it('describes a negative duration with a leading minus', function (): void {
        expect(Durations::describe(Duration::fromSeconds(5)->negate()))->toBe('-5 seconds')
            ->and(Durations::describe(Duration::fromSeconds(1)->negate()))->toBe('-1 second')
            ->and(Durations::describe(Duration::fromMilliseconds(1500)->negate()))->toBe('-1.5 seconds')
            ->and(Durations::describe(Duration::fromMicroseconds(1_999_900)->negate()))->toBe('-2 seconds')
            ->and(Durations::describe(Duration::fromNanoseconds(1)->negate()))->toBe('-0.001 seconds')
            ->and(Durations::describe(Duration::fromSeconds(0)->negate()))->toBe('0 seconds');
    });
});
