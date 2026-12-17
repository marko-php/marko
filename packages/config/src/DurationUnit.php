<?php

declare(strict_types=1);

namespace Marko\Config;

/**
 * The unit in which a config file stores the whole number of a Duration parameter.
 */
enum DurationUnit
{
    case Seconds;
    case Minutes;
}
