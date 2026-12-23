<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Event\AsyncObserverDispatcherInterface;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\FailedJobHandlerInterface;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Queue\JobRunnerInterface;
use Marko\Queue\PcntlProcessControl;
use Marko\Queue\Plugin\JobMethodsPlugin;
use Marko\Queue\Plugin\UniqueJobPushPlugin;
use Marko\Queue\ProcessControlInterface;
use Marko\Queue\QueueAsyncObserverDispatcher;
use Marko\Queue\QueueInterface;
use Marko\Queue\RestartSignalFactory;
use Marko\Queue\RestartSignalInterface;
use Marko\Queue\Worker;
use Marko\Queue\WorkerInterface;

return [
    'bindings' => [
        AsyncObserverDispatcherInterface::class => QueueAsyncObserverDispatcher::class,
        FailedJobHandlerInterface::class => FailedJobHandler::class,
        JobEnvelope::class => JobEnvelope::class,
        JobRunnerInterface::class => JobRunner::class,
        ProcessControlInterface::class => PcntlProcessControl::class,
        // queue.restart_signal_driver picks the implementation: file or cache
        RestartSignalInterface::class => fn (ContainerInterface $container): RestartSignalInterface => $container
            ->get(RestartSignalFactory::class)
            ->create(),
        WorkerInterface::class => Worker::class,
    ],
    'plugins' => [
        QueueInterface::class => [
            // JobMethodsPlugin runs first, so no other plugin sees a job the queue would refuse.
            // UniqueJobPushPlugin runs last, right before the driver stores the job, so a plugin that
            // throws never leaves the unique-job lock held. A list that replaces this one should keep
            // both positions.
            'push' => [
                'before' => [
                    JobMethodsPlugin::class,
                    OtherPlugins::class,
                    UniqueJobPushPlugin::class,
                ],
            ],
            'later' => [
                'before' => [
                    JobMethodsPlugin::class,
                    OtherPlugins::class,
                    UniqueJobPushPlugin::class,
                ],
            ],
        ],
    ],
];
