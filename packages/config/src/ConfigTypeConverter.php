<?php

declare(strict_types=1);

namespace Marko\Config;

use BackedEnum;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use ReflectionEnum;
use SensitiveParameter;
use Time\Duration;

/**
 * Converts one stored config value to the type a constructor parameter or a list entry asks for.
 *
 * Scalars follow ConfigValue, so the hydrator accepts what the typed getters accept. An enum takes its backing
 * value and a Duration a whole number of the given unit.
 */
readonly class ConfigTypeConverter
{
    /**
     * @param string $type A scalar type name, 'array', a backed enum class or Duration; anything else passes through
     *
     * @throws ConfigException|InvalidDurationException
     */
    public function convert(
        string $type,
        string $key,
        #[SensitiveParameter] mixed $value,
        ?DurationUnit $unit = null,
    ): mixed {
        if (is_subclass_of($type, BackedEnum::class)) {
            return $this->toEnum($type, $key, $value);
        }

        return match ($type) {
            'string' => ConfigValue::toString($key, $value),
            'int' => ConfigValue::toInt($key, $value),
            'float' => ConfigValue::toFloat($key, $value),
            'bool' => ConfigValue::toBool($key, $value),
            'array' => ConfigValue::toArray($key, $value),
            Duration::class => $this->toDuration($key, $value, $unit),
            default => $value,
        };
    }

    /**
     * @param class-string<BackedEnum> $enum
     *
     * @throws ConfigException
     */
    private function toEnum(
        string $enum,
        string $key,
        #[SensitiveParameter] mixed $value,
    ): BackedEnum {
        $backing = (string) new ReflectionEnum($enum)->getBackingType();

        return $enum::tryFrom(
            $backing === 'int'
                ? ConfigValue::toInt($key, $value)
                : ConfigValue::toString($key, $value),
        ) ?? throw ConfigSectionException::unknownEnumValue(
            key: $key,
            enum: $enum,
            allowed: array_column($enum::cases(), 'value'),
        );
    }

    /**
     * @throws ConfigException|InvalidDurationException
     */
    private function toDuration(
        string $key,
        #[SensitiveParameter] mixed $value,
        ?DurationUnit $unit,
    ): Duration {
        $amount = ConfigValue::toInt($key, $value);

        return $unit === DurationUnit::Minutes
            ? Durations::ofMinutes($amount, $key)
            : Durations::ofSeconds($amount, $key);
    }
}
