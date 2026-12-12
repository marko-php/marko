<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Pusher;

use SensitiveParameter;
use Time\Duration;

/**
 * Pusher driver settings, built from config/broadcasting-pusher.php by the module.php binding.
 */
readonly class PusherConfig
{
    private const int DEFAULT_TIMEOUT_SECONDS = 5;

    public Duration $timeout;

    public function __construct(
        public string $appId,
        public string $key,
        #[SensitiveParameter] public string $secret,
        public string $cluster = 'mt1',
        public string $host = '',
        public int $port = 443,
        public string $scheme = 'https',
        ?Duration $timeout = null,
    ) {
        $this->timeout = $timeout ?? Duration::fromSeconds(self::DEFAULT_TIMEOUT_SECONDS);
    }

    public function apiHost(): string
    {
        return $this->host !== '' ? $this->host : "api-$this->cluster.pusher.com";
    }

    public function baseUrl(): string
    {
        return "$this->scheme://{$this->apiHost()}:$this->port";
    }
}
