<?php

declare(strict_types=1);

namespace Marko\Session\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\DurationUnit;
use Time\Duration;

#[ConfigSection('session')]
readonly class SessionConfig
{
    /** @var string|null Null when the config file holds an empty string */
    public ?string $cookieDomain;

    public function __construct(
        public string $driver,
        #[ConfigKey(unit: DurationUnit::Minutes)] public Duration $lifetime,
        public bool $expireOnClose,
        public string $path,
        #[ConfigKey('cookie.name')] public string $cookieName,
        #[ConfigKey('cookie.path')] public string $cookiePath,
        #[ConfigKey('cookie.domain')] string $cookieDomain,
        #[ConfigKey('cookie.secure')] public bool $cookieSecure,
        #[ConfigKey('cookie.httponly')] public bool $cookieHttpOnly,
        #[ConfigKey('cookie.samesite')] public string $cookieSameSite,
        public int $gcProbability,
        public int $gcDivisor,
    ) {
        $this->cookieDomain = $cookieDomain !== '' ? $cookieDomain : null;
    }
}
