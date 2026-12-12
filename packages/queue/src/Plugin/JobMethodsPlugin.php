<?php

declare(strict_types=1);

namespace Marko\Queue\Plugin;

use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\JobInterface;
use Marko\Queue\JobMethods;
use Marko\Queue\QueueInterface;
use ReflectionException;
use Time\Duration;

/**
 * Refuses a job with no usable handle() or failed() when it is pushed, for every queue driver.
 *
 * JobInterface declares neither method, so PHP no longer checks them. A popped job is not checked here:
 * it is checked when it runs.
 */
#[Plugin(target: QueueInterface::class)]
class JobMethodsPlugin
{
    /**
     * Runs before the other push plugins (RetryDeadlinePlugin is 0, UniqueJobPushPlugin 100), so a refused job
     * never holds a unique-job lock.
     */
    public const int SORT_ORDER = -100;

    /**
     * @throws QueueException|ReflectionException
     */
    #[Before(sortOrder: self::SORT_ORDER, method: 'push')]
    public function beforePush(
        JobInterface $job,
        ?string $queue = null,
    ): null {
        JobMethods::validate($job);

        return null;
    }

    /**
     * @throws QueueException|ReflectionException
     */
    #[Before(sortOrder: self::SORT_ORDER, method: 'later')]
    public function beforeLater(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): null {
        JobMethods::validate($job);

        return null;
    }
}
