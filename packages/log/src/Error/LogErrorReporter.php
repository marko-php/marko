<?php

declare(strict_types=1);

namespace Marko\Log\Error;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Error\LoggedExceptions;
use Marko\Errors\Contracts\ErrorReporterInterface;
use Marko\Errors\ErrorReport;
use Marko\Log\Config\LogConfig;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\Exceptions\InvalidLogLevelException;
use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\LogLevel;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Writes every unexpected exception to the app's log, at level error.
 *
 * The logger is resolved in report(), not injected: it cannot be built until a log handler is
 * installed, and this reporter must still be built (and decline) when the setting is off.
 */
readonly class LogErrorReporter implements ErrorReporterInterface
{
    public function __construct(
        private ContainerInterface $container,
        private LogConfig $logConfig,
        private LoggedExceptions $loggedExceptions,
    ) {}

    /**
     * @throws ContainerExceptionInterface|LogWriteException|NotFoundExceptionInterface
     */
    #[Override]
    public function report(
        ErrorReport $report,
    ): void {
        $request = $report->request;

        $this->container->get(LoggerInterface::class)->error(
            $report->throwable::class . ': ' . $report->message,
            [
                'exception' => $report->throwable,
                'request' => $request === null ? null : [
                    'method' => $request->method,
                    'path' => $request->path,
                    'route' => $request->route,
                ],
            ],
        );

        $this->loggedExceptions->add($report->throwable);
    }

    /**
     * The level check comes last: a record the logger would drop must not mark the exception as logged.
     *
     * @throws ConfigNotFoundException|InvalidLogLevelException
     */
    #[Override]
    public function shouldReport(
        ErrorReport $report,
    ): bool {
        return $this->logConfig->unhandledExceptions()
            && !$this->loggedExceptions->has($report->throwable)
            && LogLevel::Error->meetsThreshold($this->logConfig->level());
    }
}
