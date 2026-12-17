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
            throw ErrorReporterException::invalidList($failure, $exception);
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

        foreach ($reporterClasses as $entry) {
            // Every entry runs, so a bad one never keeps the others from reporting.
            $cannotRun = $this->reportTo($entry, $report, $exception);
            $firstCannotRun ??= $cannotRun;
        }

        if ($firstCannotRun !== null) {
            throw $firstCannotRun;
        }
    }

    /**
     * Give the report to one configured entry.
     *
     * @return ErrorReporterException|null why the entry cannot run at all (a mistake in the app), or null
     */
    private function reportTo(
        mixed $entry,
        ErrorReport $report,
        Throwable $exception,
    ): ?ErrorReporterException {
        if (!is_string($entry)) {
            return ErrorReporterException::notAReporter(get_debug_type($entry), $exception);
        }

        if (
            !class_exists($entry)
            && !interface_exists($entry)
        ) {
            return ErrorReporterException::unknownReporter($entry, $exception);
        }

        if (!is_a($entry, ErrorReporterInterface::class, true)) {
            return ErrorReporterException::notAReporter($entry, $exception);
        }

        try {
            /** @var ErrorReporterInterface $reporter */
            $reporter = $this->container->get($entry);
        } catch (ContainerExceptionInterface $failure) {
            // The original is the previous exception, so what stopped the wiring is logged now.
            $this->logFailure($entry, 'cannot be built', $failure, $exception);

            return ErrorReporterException::reporterNotBuilt($entry, $failure, $exception);
        } catch (Throwable $failure) {
            // The reporter's own constructor failed, e.g. its service is down: it ran and failed.
            $this->logFailure($entry, 'failed', $failure, $exception);

            return null;
        }

        try {
            if ($reporter->shouldReport($report)) {
                $reporter->report($report);
            }
        } catch (Throwable $failure) {
            // A reporter that ran and failed must not hide the original or stop the others.
            $this->logFailure($entry, 'failed', $failure, $exception);
        }

        return null;
    }

    private function logFailure(
        string $reporterClass,
        string $what,
        Throwable $failure,
        Throwable $original,
    ): void {
        error_log("Error reporter $reporterClass $what: $failure\nOriginal exception: $original");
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
