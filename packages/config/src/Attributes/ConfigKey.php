<?php

declare(strict_types=1);

namespace Marko\Config\Attributes;

use Attribute;
use Marko\Config\DurationUnit;

/**
 * Names the config key of a constructor parameter, relative to its section.
 *
 * The key may contain dots ('cookie.same_site'). The unit applies to a Duration parameter (seconds when omitted).
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ConfigKey
{
    public function __construct(
        public ?string $key = null,
        public ?DurationUnit $unit = null,
    ) {}
}
