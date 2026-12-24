<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple;

use ErrorException;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsSimple\Formatters\BasicHtmlFormatter;
use Marko\ErrorsSimple\Formatters\JsonFormatter;
use Marko\ErrorsSimple\Formatters\TextFormatter;
use Psr\Clock\ClockInterface;
use Throwable;

class SimpleErrorHandler implements ErrorHandlerInterface
{
    private readonly TextFormatter $textFormatter;

    private readonly BasicHtmlFormatter $htmlFormatter;

    private readonly JsonFormatter $jsonFormatter;

    protected bool $registered = false;

    protected mixed $previousExceptionHandler = null;

    protected mixed $previousErrorHandler = null;

    protected bool $handledFatalError = false;

    public function __construct(
        private readonly Environment $environment,
        private readonly ClockInterface $clock,
        private readonly DeprecationLogInterface $deprecationLog,
        ?TextFormatter $textFormatter = null,
        ?BasicHtmlFormatter $htmlFormatter = null,
    ) {
        $extractor = new CodeSnippetExtractor();
        $this->textFormatter = $textFormatter ?? new TextFormatter(
            $this->environment,
            $extractor,
        );
        $this->htmlFormatter = $htmlFormatter ?? new BasicHtmlFormatter(
            $this->environment,
            $extractor,
        );
        $this->jsonFormatter = new JsonFormatter($this->environment);
    }

    public function handle(
        ErrorReport $report,
    ): void {
        // Clear output buffers before rendering error
        $this->clearOutputBuffers();

        try {
            if ($this->environment->isCli()) {
                echo $this->textFormatter->format($report);
            } else {
                $this->setHttpStatusCode(HttpErrorStatus::statusCode($report->throwable));

                foreach (HttpErrorStatus::headers($report->throwable) as $name => $value) {
                    $this->sendHeader($name, $value);
                }

                if ($this->environment->acceptsJson()) {
                    $this->sendHeader('Content-Type', JsonFormatter::CONTENT_TYPE);
                    echo $this->jsonFormatter->format($report);
                } else {
                    $this->sendHeader('Content-Type', BasicHtmlFormatter::CONTENT_TYPE);
                    echo $this->htmlFormatter->format($report);
                }
            }
        } catch (Throwable) {
            echo $this->fallbackOutput($report);
        }
    }

    /**
     * Plain output used when a formatter itself fails. Production never sees
     * the exception message; development sees it escaped on the web so a
     * message carrying markup cannot inject into the page.
     */
    protected function fallbackOutput(
        ErrorReport $report,
    ): string {
        if ($this->environment->isProduction()) {
            return "Server Error\n";
        }

        if ($this->environment->isCli()) {
            return "Error: $report->message\n";
        }

        return 'Error: ' . htmlspecialchars($report->message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
    }

    protected function clearOutputBuffers(): void
    {
        // Clear output buffers
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    protected function setHttpStatusCode(
        int $code,
    ): void {
        if (!headers_sent()) {
            http_response_code($code);
        }
    }

    protected function sendHeader(
        string $name,
        string $value,
    ): void {
        if (!headers_sent()) {
            header("$name: $value");
        }
    }

    public function handleException(
        Throwable $exception,
    ): void {
        $report = ErrorReport::fromThrowable($exception, Severity::Error, $this->clock->now());
        $this->handle($report);
    }

    protected function handleNonFatal(
        ErrorReport $report,
    ): void {
        $label = $report->severity->label();
        $entry = "[$label] $report->message in $report->file:$report->line";

        if ($this->environment->isCli()) {
            $color = $report->severity->color();
            $reset = "\033[0m";

            fwrite(STDERR, "$color$entry$reset\n");

            return;
        }

        // In web SAPI, report via error_log to avoid corrupting the in-progress response
        $this->writeToErrorLog($entry);
    }

    protected function writeToErrorLog(
        string $message,
    ): void {
        error_log($message);
    }

    /**
     * @throws ErrorException
     */
    public function handleError(
        int $level,
        string $message,
        string $file,
        int $line,
    ): bool {
        // Respect error_reporting level
        if (!(error_reporting() & $level)) {
            // A stock production php.ini masks deprecations. They are still recorded.
            if (
                Severity::fromErrorLevel($level) === Severity::Deprecated
                && !$this->isSuppressedWithAt()
            ) {
                $this->deprecationLog->record(ErrorReport::fromThrowable(
                    new ErrorException($message, 0, $level, $file, $line),
                    Severity::Deprecated,
                    $this->clock->now(),
                ));
            }

            return false;
        }

        $exception = new ErrorException($message, 0, $level, $file, $line);
        $severity = Severity::fromErrorLevel($level);

        // In development, a web request stops at a warning: the exception
        // handler renders the error page and nothing after the warning runs,
        // so the page never sits in front of a response that keeps going.
        if (
            $severity === Severity::Warning
            && $this->environment->throwsWarnings()
        ) {
            throw $exception;
        }

        // Non-fatal errors (deprecations, notices, warnings) are reported loudly
        // but don't clear output buffers or replace the in-progress response.
        if (
            $severity === Severity::Deprecated
            || $severity === Severity::Notice
            || $severity === Severity::Warning
        ) {
            $report = ErrorReport::fromThrowable($exception, $severity, $this->clock->now());

            if ($severity === Severity::Deprecated) {
                $this->deprecationLog->record($report);
            }

            $this->handleNonFatal($report);

            return true;
        }

        $this->handleException($exception);

        return true;
    }

    /**
     * Inside an error handler, @ leaves only the fatal levels in error_reporting().
     */
    private function isSuppressedWithAt(): bool
    {
        $fatalLevels = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

        return (error_reporting() & ~$fatalLevels) === 0;
    }

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        // PHP ends with status 0 when an exception handler returns. Keep its failure status on the
        // command line, so cron jobs and deploy scripts see that the script failed. Only the registered
        // function exits: code that calls handle() or handleException() itself keeps running.
        $this->previousExceptionHandler = set_exception_handler(function (Throwable $exception): void {
            $this->handleException($exception);

            if ($this->environment->isCli()) {
                exit(BootstrapErrorHandler::EXIT_STATUS);
            }
        });
        $this->previousErrorHandler = set_error_handler([$this, 'handleError']);
        register_shutdown_function([$this, 'handleShutdown']);
        $this->registered = true;
    }

    public function handleShutdown(): void
    {
        $error = error_get_last();

        if ($error === null) {
            return;
        }

        $fatalTypes = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR;

        if (!($error['type'] & $fatalTypes)) {
            return;
        }

        if ($this->handledFatalError) {
            return;
        }

        $this->handledFatalError = true;
        $this->handleError($error['type'], $error['message'], $error['file'], $error['line']);
    }

    public function unregister(): void
    {
        if (!$this->registered) {
            return;
        }

        // Pop our handlers off PHP's handler stacks, which reinstates whatever
        // was active before register(). Re-setting the previous handler here
        // would push a duplicate onto the stack.
        restore_exception_handler();
        restore_error_handler();

        $this->registered = false;
    }
}
