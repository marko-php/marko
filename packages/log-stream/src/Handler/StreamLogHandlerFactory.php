<?php

declare(strict_types=1);

namespace Marko\Log\Stream\Handler;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Support\StreamContext;
use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\Stream\Exceptions\InvalidStreamTargetException;
use StreamException;

/**
 * Checks the target named in 'log.stream.target' and opens its stream for StreamLogHandler.
 */
readonly class StreamLogHandlerFactory
{
    public const array TARGETS = ['php://stderr', 'php://stdout'];

    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * @return resource
     * @throws ConfigNotFoundException|InvalidStreamTargetException|LogWriteException
     */
    public function open(): mixed
    {
        $target = $this->config->getString('log.stream.target');

        if (!in_array($target, self::TARGETS, true)) {
            throw InvalidStreamTargetException::unsupported(target: $target, supported: self::TARGETS);
        }

        // RoadRunner sets RR_MODE in every worker; its relay protocol owns the worker's stdout.
        if (
            $target === 'php://stdout'
            && $this->underRoadRunner()
        ) {
            throw InvalidStreamTargetException::stdoutUnderRoadRunner();
        }

        try {
            $stream = fopen($target, 'w', false, StreamContext::throwing());
        } catch (StreamException $e) {
            throw LogWriteException::forStream(stream: $target, reason: StreamContext::reason($e), previous: $e);
        }

        if ($stream === false) {
            throw LogWriteException::forStream(
                stream: $target,
                reason: StreamContext::lastReason() ?? 'the stream could not be opened',
            );
        }

        return $stream;
    }

    private function underRoadRunner(): bool
    {
        $mode = getenv('RR_MODE');

        return is_string($mode)
            && $mode !== '';
    }
}
