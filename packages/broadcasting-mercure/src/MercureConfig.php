<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Mercure;

use Time\Duration;

/**
 * Mercure driver settings, built from config/broadcasting-mercure.php by the module.php binding.
 */
readonly class MercureConfig
{
    private const int DEFAULT_SUBSCRIBER_JWT_TTL_SECONDS = 3600;

    private const int DEFAULT_TIMEOUT_SECONDS = 5;

    public Duration $subscriberJwtTtl;

    public Duration $timeout;

    public function __construct(
        public string $hubUrl,
        public string $publicUrl,
        public string $publisherJwtKey = '',
        public string $publisherJwt = '',
        public string $subscriberJwtKey = '',
        ?Duration $subscriberJwtTtl = null,
        public string $topicPrefix = '',
        public string $cookieDomain = '',
        public bool $cookieSecure = true,
        ?Duration $timeout = null,
    ) {
        $this->subscriberJwtTtl = $subscriberJwtTtl ?? Duration::fromSeconds(self::DEFAULT_SUBSCRIBER_JWT_TTL_SECONDS);
        $this->timeout = $timeout ?? Duration::fromSeconds(self::DEFAULT_TIMEOUT_SECONDS);
    }
}
