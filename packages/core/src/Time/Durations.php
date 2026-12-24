<?php

declare(strict_types=1);

namespace Marko\Core\Time;

use DateTimeImmutable;
use Marko\Core\Exceptions\InvalidDurationException;
use Time\Duration;
use Time\TimeException;
use ValueError;

class Durations
{
    /**
     * @throws InvalidDurationException
     */
    public static function ofSeconds(
        int $seconds,
        string $source,
    ): Duration {
        try {
            return Duration::fromSeconds($seconds);
        } catch (ValueError) {
            throw InvalidDurationException::negative(source: $source, value: $seconds, unit: 'seconds');
        } catch (TimeException) {
            throw InvalidDurationException::outOfRange(source: $source, value: $seconds, unit: 'seconds');
        }
    }

    /**
     * @throws InvalidDurationException
     */
    public static function ofMinutes(
        int $minutes,
        string $source,
    ): Duration {
        try {
            return Duration::fromMinutes($minutes);
        } catch (ValueError) {
            throw InvalidDurationException::negative(source: $source, value: $minutes, unit: 'minutes');
        } catch (TimeException) {
            throw InvalidDurationException::outOfRange(source: $source, value: $minutes, unit: 'minutes');
        }
    }

    /**
     * @throws InvalidDurationException
     */
    public static function toSeconds(
        Duration $duration,
    ): int {
        self::assertNotNegative($duration, __FUNCTION__);

        return $duration->seconds + ($duration->nanoseconds > 0 ? 1 : 0);
    }

    /**
     * @throws InvalidDurationException
     */
    public static function toMilliseconds(
        Duration $duration,
    ): int {
        self::assertNotNegative($duration, __FUNCTION__);

        return $duration->seconds * 1000 + intdiv($duration->nanoseconds + 999_999, 1_000_000);
    }

    /**
     * @throws InvalidDurationException
     */
    public static function toFloatSeconds(
        Duration $duration,
    ): float {
        self::assertNotNegative($duration, __FUNCTION__);

        return $duration->seconds + $duration->nanoseconds / 1_000_000_000;
    }

    /**
     * @throws InvalidDurationException
     */
    public static function after(
        DateTimeImmutable $instant,
        Duration $duration,
    ): DateTimeImmutable {
        self::assertNotNegative($duration, __FUNCTION__);

        $microsecond = (int) $instant->format('u') + intdiv($duration->nanoseconds, 1000);
        $second = (int) $instant->format('U') + $duration->seconds + intdiv($microsecond, 1_000_000);

        return $instant->setTimestamp($second)->setMicrosecond($microsecond % 1_000_000);
    }

    /**
     * @throws InvalidDurationException
     */
    public static function before(
        DateTimeImmutable $instant,
        Duration $duration,
    ): DateTimeImmutable {
        self::assertNotNegative($duration, __FUNCTION__);

        $microsecond = (int) $instant->format('u') - intdiv($duration->nanoseconds, 1000);
        $second = (int) $instant->format('U') - $duration->seconds;

        if ($microsecond < 0) {
            $second--;
            $microsecond += 1_000_000;
        }

        return $instant->setTimestamp($second)->setMicrosecond($microsecond);
    }

    /**
     * @throws TimeException
     */
    public static function between(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): Duration {
        $microseconds = ((int) $to->format('U') - (int) $from->format('U')) * 1_000_000
            + (int) $to->format('u') - (int) $from->format('u');

        return Duration::fromMicroseconds(max(0, $microseconds));
    }

    public static function describe(
        Duration $duration,
    ): string {
        $totalMilliseconds = $duration->seconds * 1000 + intdiv($duration->nanoseconds + 500_000, 1_000_000);

        if (
            $totalMilliseconds === 0
            && $duration->nanoseconds > 0
        ) {
            $totalMilliseconds = 1;
        }

        $number = (string) intdiv($totalMilliseconds, 1000);
        $milliseconds = $totalMilliseconds % 1000;

        if ($milliseconds > 0) {
            $number .= '.' . rtrim(str_pad((string) $milliseconds, 3, '0', STR_PAD_LEFT), '0');
        }

        $text = $number . ($number === '1' ? ' second' : ' seconds');

        return $duration->negative ? "-$text" : $text;
    }

    /**
     * @throws InvalidDurationException
     */
    private static function assertNotNegative(
        Duration $duration,
        string $operation,
    ): void {
        if ($duration->negative) {
            throw InvalidDurationException::negativeDuration($operation);
        }
    }
}
