<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Amphp;

use Marko\Broadcasting\Amphp\Exceptions\AmphpBroadcastException;
use SensitiveParameter;
use Time\Duration;

/**
 * Amphp broadcasting settings, built from config/broadcasting-amphp.php by the module.php binding.
 */
readonly class AmphpBroadcastingConfig
{
    public const int DEFAULT_HEARTBEAT_SECONDS = 15;

    public const int DEFAULT_REPLAY_TTL_SECONDS = 300;

    public const int DEFAULT_TOKEN_TTL_SECONDS = 3600;

    public const int DEFAULT_LOG_INTERVAL_SECONDS = 60;

    public const int DEFAULT_IDLE_TIMEOUT_SECONDS = 10;

    public Duration $heartbeat;

    public Duration $replayTtl;

    public Duration $tokenTtl;

    public Duration $logInterval;

    public Duration $idleTimeout;

    /**
     * @param list<string> $allowedOrigins
     * @param list<non-empty-string> $trustedProxies
     * @param Duration|null $heartbeat Null means 15 seconds
     * @param Duration|null $replayTtl Null means 300 seconds
     * @param Duration|null $tokenTtl Null means 3600 seconds
     * @param Duration|null $logInterval Null means 60 seconds; zero disables the stats log
     * @param Duration|null $idleTimeout Null means 10 seconds
     * @throws AmphpBroadcastException When health detail is enabled without a health secret, or the idle timeout is below one second
     */
    public function __construct(
        public string $host = '0.0.0.0',
        public int $port = 8085,
        public string $path = '/stream',
        public string $healthPath = '/health',
        public bool $healthDetail = false,
        #[SensitiveParameter] public string $healthSecret = '',
        public string $publicUrl = 'http://localhost:8085',
        public string $channelPrefix = 'broadcast.',
        public string $appKey = '',
        ?Duration $heartbeat = null,
        public int $replayBuffer = 100,
        ?Duration $replayTtl = null,
        public int $maxConnections = 10000,
        public int $maxConnectionsPerIp = 100,
        public array $allowedOrigins = ['*'],
        public array $trustedProxies = [],
        ?Duration $tokenTtl = null,
        ?Duration $logInterval = null,
        ?Duration $idleTimeout = null,
    ) {
        $this->heartbeat = $heartbeat ?? Duration::fromSeconds(self::DEFAULT_HEARTBEAT_SECONDS);
        $this->replayTtl = $replayTtl ?? Duration::fromSeconds(self::DEFAULT_REPLAY_TTL_SECONDS);
        $this->tokenTtl = $tokenTtl ?? Duration::fromSeconds(self::DEFAULT_TOKEN_TTL_SECONDS);
        $this->logInterval = $logInterval ?? Duration::fromSeconds(self::DEFAULT_LOG_INTERVAL_SECONDS);
        $this->idleTimeout = $idleTimeout ?? Duration::fromSeconds(self::DEFAULT_IDLE_TIMEOUT_SECONDS);

        if (
            $this->healthDetail
            && $this->healthSecret === ''
        ) {
            throw AmphpBroadcastException::missingHealthSecret();
        }

        if ($this->idleTimeout < Duration::fromSeconds(1)) {
            throw AmphpBroadcastException::invalidIdleTimeout($this->idleTimeout);
        }
    }
}
