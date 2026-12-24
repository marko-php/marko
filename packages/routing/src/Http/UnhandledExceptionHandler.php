<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Container\ContainerInterface;
use Marko\Errors\Contracts\ErrorReporterInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\RequestContext;
use Marko\Errors\Severity;
use Marko\Routing\Exceptions\ErrorReporterException;
use Marko\Routing\RoutingConfig;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerExceptionInterface;
use Throwable;

/**
 * Hands every unexpected exception to the reporters in routing.error_reporters and renders nothing.
 *
 * An app that wants an error page extends this class and overrides render().
 */
class UnhandledExceptionHandler implements UnhandledExceptionHandlerInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly RoutingConfig $routingConfig,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * @throws ErrorReporterException
     */
    public function report(
        Throwable $exception,
        Request $request,
    ): void {
        try {
            $reporterClasses = $this->routingConfig->errorReporters();
        } catch (ConfigException $failure) {
            throw ErrorReporterException::invalidMap(failure: $failure, previous: $exception);
        }

        if ($reporterClasses === []) {
            return;
        }

        // Before any use of a marko/errors class: a missing class would be an Error the pipeline only logs.
        if (!$this->errorsPackageInstalled()) {
            throw ErrorReporterException::errorsPackageMissing($exception);
        }

        $report = ErrorReport::fromThrowable(
            $exception,
            Severity::Error,
            $this->clock->now(),
            new RequestContext(
                $request->method(),
                $request->path(),
                $this->route($request),
            ),
        );

        $firstCannotRun = null;
        $failures = [];

        foreach ($reporterClasses as $name => $entry) {
            // Every entry runs, so a bad one never keeps the others from reporting.
            $cannotRun = is_int($name)
                ? ErrorReporterException::reporterWithoutName(entry: $entry, previous: $exception)
                : $this->reportTo($entry, $report, $exception, $failures);
            $firstCannotRun ??= $cannotRun;
        }

        new FailureLog($this->container)->write($failures, $exception);

        if ($firstCannotRun !== null) {
            throw $firstCannotRun;
        }
    }

    /**
     * Give the report to one configured entry.
     *
     * @param list<array{string, Throwable}> $failures collects the failures to write once every entry has run
     * @return ErrorReporterException|null why the entry cannot run at all (a mistake in the app), or null
     */
    private function reportTo(
        mixed $entry,
        ErrorReport $report,
        Throwable $exception,
        array &$failures,
    ): ?ErrorReporterException {
        if (!is_string($entry)) {
            return ErrorReporterException::notAReporter(class: get_debug_type($entry), previous: $exception);
        }

        if (
            !class_exists($entry)
            && !interface_exists($entry)
        ) {
            return ErrorReporterException::unknownReporter(class: $entry, previous: $exception);
        }

        if (!is_a($entry, ErrorReporterInterface::class, true)) {
            return ErrorReporterException::notAReporter(class: $entry, previous: $exception);
        }

        try {
            /** @var ErrorReporterInterface $reporter */
            $reporter = $this->container->get($entry);
        } catch (ContainerExceptionInterface $failure) {
            // The original is the previous exception, so what stopped the wiring is logged now.
            $failures[] = ["Error reporter $entry cannot be built", $failure];

            return ErrorReporterException::reporterNotBuilt(class: $entry, failure: $failure, previous: $exception);
        } catch (Throwable $failure) {
            // The reporter's own constructor failed, e.g. its service is down: it ran and failed.
            $failures[] = ["Error reporter $entry failed", $failure];

            return null;
        }

        try {
            if ($reporter->shouldReport($report)) {
                $reporter->report($report);
            }
        } catch (Throwable $failure) {
            // A reporter that ran and failed must not hide the original or stop the others.
            $failures[] = ["Error reporter $entry failed", $failure];
        }

        return null;
    }

    /**
     * The matched route as Controller::action, or null when no route matched.
     */
    private function route(
        Request $request,
    ): ?string {
        if ($request->controller() === null) {
            return null;
        }

        return $request->controller() . '::' . $request->action();
    }

    /**
     * Overridable so a test can stand in for an app without marko/errors.
     */
    protected function errorsPackageInstalled(): bool
    {
        return interface_exists(ErrorReporterInterface::class);
    }

    public function render(
        Throwable $exception,
        Request $request,
    ): ?Response {
        return null;
    }
}
