<?php

declare(strict_types=1);

namespace Marko\Core\Error;

use Closure;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Http\JsonNegotiation;
use Throwable;

/**
 * A minimal, safe exception handler for the boot phase.
 *
 * Application::initialize() registers it before anything else runs (.env
 * loading, discovery, module.php requires, boot callbacks), so an exception
 * thrown before an errors module has registered its own handler never reaches
 * PHP's native "Uncaught ... Stack trace" output.
 *
 * Outside development (an unset environment counts as production) it answers
 * with a generic 500 and no details, turns display_errors off, and writes the
 * full exception to error_log(). In development it shows the exception's
 * class and message as plain text, escaped only when the headers were already
 * sent, since the output may then land in HTML. For a
 * DetailedExceptionInterface exception (a MarkoException is one), development
 * also shows its context and suggestion (when not empty), and the log includes
 * them in every environment. The logged trace follows php.ini
 * (zend.exception_ignore_args): arguments appear only when PHP captured them,
 * and #[SensitiveParameter] arguments are always masked.
 *
 * The environment is resolved when an exception is handled, so a value set by
 * the .env file is honoured once it has been loaded.
 *
 * While registered it also collects the deprecations raised, which the errors
 * module records once its own handler has taken over (takeDeprecations()).
 * Every error is still passed on to the error handler that was active before.
 *
 * An errors module's handler replaces it: the module calls unregister() before
 * registering its own handler, so the bootstrap handler is not left underneath.
 */
class BootstrapErrorHandler
{
    public const string GENERIC_MESSAGE = 'Server Error';

    public const int EXIT_STATUS = 255;

    private ?Closure $handler = null;

    private ?Closure $errorHandler = null;

    private string|false|null $originalDisplayErrors = null;

    /** @var array<string, array{level: int, message: string, file: string, line: int}> */
    private array $deprecations = [];

    public function __construct(
        private readonly AppEnvironment $appEnvironment = new AppEnvironment(),
    ) {}

    /**
     * Install the handler and the deprecation collector, and turn display_errors off outside development.
     */
    public function register(): void
    {
        if ($this->handler !== null) {
            return;
        }

        // A handled uncaught exception would otherwise end the process with status 0;
        // keep PHP's failure status so CLI callers and deploy scripts see the boot failed.
        $this->handler = function (Throwable $throwable): void {
            $this->handle($throwable);

            exit(self::EXIT_STATUS);
        };
        set_exception_handler($this->handler);
        $this->registerDeprecationCollector();
        $this->applyDisplayErrors();
    }

    /**
     * PHP calls only the top error handler, so the collector registers for every level and passes
     * each error on to the handler that was active before it.
     */
    private function registerDeprecationCollector(): void
    {
        $previous = get_error_handler();
        $this->errorHandler = function (int $level, string $message, string $file, int $line) use ($previous): bool {
            $this->collectDeprecation($level, $message, $file, $line);

            return $previous !== null
                && $previous($level, $message, $file, $line) !== false;
        };
        set_error_handler($this->errorHandler);
    }

    private function removeDeprecationCollector(): void
    {
        if ($this->errorHandler === null) {
            return;
        }

        if (get_error_handler() === $this->errorHandler) {
            restore_error_handler();
        }

        // A collector left underneath another handler only passes errors on from now
        $this->errorHandler = null;
    }

    /**
     * Keep a deprecation, whether error_reporting masks it or not, unless @ suppressed it.
     */
    private function collectDeprecation(
        int $level,
        string $message,
        string $file,
        int $line,
    ): void {
        if (
            $this->errorHandler === null
            || !in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)
            || $this->isSuppressedWithAt()
        ) {
            return;
        }

        $this->deprecations["$message in $file:$line"] = [
            'level' => $level,
            'message' => $message,
            'file' => $file,
            'line' => $line,
        ];
    }

    /**
     * Inside an error handler, @ leaves only the fatal levels in error_reporting().
     */
    private function isSuppressedWithAt(): bool
    {
        $fatalLevels = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

        return (error_reporting() & ~$fatalLevels) === 0;
    }

    /**
     * The deprecations raised while the handler was registered. The list is emptied.
     *
     * @return array<int, array{level: int, message: string, file: string, line: int}>
     */
    public function takeDeprecations(): array
    {
        $deprecations = array_values($this->deprecations);
        $this->deprecations = [];

        return $deprecations;
    }

    /**
     * Remove the handler when it is still the active exception handler.
     *
     * A handler installed on top of it afterwards is left untouched, so this
     * never removes another component's handler. The error handler is removed on
     * the same terms, independently of the exception handler. The collected
     * deprecations are kept.
     */
    public function unregister(): void
    {
        $this->removeDeprecationCollector();

        if (!$this->isActive()) {
            return;
        }

        restore_exception_handler();
        $this->handler = null;
    }

    /**
     * Whether this handler is the currently active exception handler.
     */
    public function isActive(): bool
    {
        if ($this->handler === null) {
            return false;
        }

        // PHP has no getter for the active handler: push a placeholder to read
        // the current one back, then pop the placeholder.
        $current = set_exception_handler(null);
        restore_exception_handler();

        return $current === $this->handler;
    }

    /**
     * Re-apply the display_errors setting for the current environment.
     *
     * Called again after .env has been loaded, since the environment may only
     * be known from that file.
     */
    public function applyDisplayErrors(): void
    {
        if (!$this->appEnvironment->isDevelopment()) {
            $this->originalDisplayErrors ??= ini_get('display_errors');
            ini_set('display_errors', '0');

            return;
        }

        if (is_string($this->originalDisplayErrors)) {
            ini_set('display_errors', $this->originalDisplayErrors);
            $this->originalDisplayErrors = null;
        }
    }

    public function handle(
        Throwable $throwable,
    ): void {
        $fixLines = $this->fixLines($throwable);

        error_log(
            'Uncaught exception during application boot: ' . $throwable
            . ($fixLines === '' ? '' : "\n" . substr($fixLines, 0, -1)),
        );

        $development = $this->appEnvironment->isDevelopment();
        $json = JsonNegotiation::serverWantsJson($_SERVER);

        $cli = PHP_SAPI === 'cli';
        $canSendHeaders = !$cli
            && !headers_sent();
        $plainText = $cli
            || $canSendHeaders;

        if ($canSendHeaders) {
            http_response_code(500);
            header('Content-Type: ' . ($json ? 'application/json' : 'text/plain; charset=UTF-8'));
            header('X-Content-Type-Options: nosniff');
        }

        echo $this->render($throwable, $development, $json, $plainText);
    }

    private function render(
        Throwable $throwable,
        bool $development,
        bool $json,
        bool $plainText,
    ): string {
        if (!$development) {
            return $json
                ? (string) json_encode(['message' => self::GENERIC_MESSAGE])
                : self::GENERIC_MESSAGE . "\n";
        }

        $detail = $throwable::class . ': ' . $throwable->getMessage();

        if ($json) {
            return (string) json_encode(
                ['message' => self::GENERIC_MESSAGE, 'exception' => $detail] + $this->fixDetails($throwable),
                JSON_UNESCAPED_SLASHES
                | JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_INVALID_UTF8_SUBSTITUTE,
            );
        }

        $text = self::GENERIC_MESSAGE . ': ' . $detail . "\n" . $this->fixLines($throwable);

        return $plainText
            ? $text
            : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The non-empty context and suggestion of a DetailedExceptionInterface exception, keyed 'context' and 'suggestion'.
     *
     * @return array<string, string>
     */
    private function fixDetails(
        Throwable $throwable,
    ): array {
        if (!$throwable instanceof DetailedExceptionInterface) {
            return [];
        }

        return array_filter(
            ['context' => $throwable->getContext(), 'suggestion' => $throwable->getSuggestion()],
            fn (string $value): bool => $value !== '',
        );
    }

    private function fixLines(
        Throwable $throwable,
    ): string {
        $lines = '';

        foreach ($this->fixDetails($throwable) as $label => $value) {
            $lines .= ucfirst($label) . ': ' . $value . "\n";
        }

        return $lines;
    }
}
