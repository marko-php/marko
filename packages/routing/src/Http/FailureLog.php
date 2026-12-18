<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Error\LoggedExceptions;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Throwable;

/**
 * Writes why a reporter, a rendering or a whole handler failed to PHP's error log.
 *
 * The original exception is written in full only once, and only when nothing else has logged it.
 */
readonly class FailureLog
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * @param list<array{string, Throwable}> $failures what failed, and the failure
     * @param bool $writesOriginal false when something else still writes the original: it is then only named
     */
    public function write(
        array $failures,
        Throwable $original,
        bool $writesOriginal = true,
    ): void {
        $logged = $this->loggedExceptions();
        $originalLogged = !$writesOriginal
            || ($logged?->has($original) ?? false);

        foreach ($failures as [$what, $failure]) {
            error_log("$what: " . $this->text($failure, $original, $originalLogged));

            if (!$originalLogged) {
                $logged?->add($original);
                $originalLogged = true;
            }

            // Whatever replaces the original further up is a record now too.
            $logged?->add($failure);
        }
    }

    private function text(
        Throwable $failure,
        Throwable $original,
        bool $originalLogged,
    ): string {
        $carriesOriginal = $this->carries($failure, $original);

        if ($originalLogged) {
            return $carriesOriginal
                ? $this->byName($failure)
                : "$failure\nOriginal exception: " . $this->byName($original);
        }

        return $carriesOriginal ? (string) $failure : "$failure\nOriginal exception: $original";
    }

    /**
     * Write an exception in full, because nothing else will, unless it is logged already.
     */
    public function writeOriginal(
        string $what,
        Throwable $original,
    ): void {
        $logged = $this->loggedExceptions();

        if ($logged?->has($original) ?? false) {
            return;
        }

        error_log("$what: $original");
        $logged?->add($original);
    }

    /**
     * Whether the failure holds the original in its chain of previous exceptions, so `(string) $failure` has it in full.
     */
    private function carries(
        Throwable $failure,
        Throwable $original,
    ): bool {
        if ($failure === $original) {
            return true;
        }

        for ($previous = $failure->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if ($previous === $original) {
                return true;
            }
        }

        return false;
    }

    private function byName(
        Throwable $throwable,
    ): string {
        $line = $throwable::class . ': ' . $throwable->getMessage() . ' in ' . $throwable->getFile() . ':' . $throwable->getLine();

        if ($throwable instanceof DetailedExceptionInterface) {
            $line .= "\nContext: {$throwable->getContext()}\nSuggestion: {$throwable->getSuggestion()}";
        }

        return $line;
    }

    /**
     * The registry of what is logged, or null when the container has none. The lookup must never lose a line,
     * so a container that fails or answers with something else counts as "nothing logged yet".
     */
    private function loggedExceptions(): ?LoggedExceptions
    {
        try {
            if (!$this->container->has(LoggedExceptions::class)) {
                return null;
            }

            $logged = $this->container->get(LoggedExceptions::class);
        } catch (Throwable) {
            return null;
        }

        return $logged instanceof LoggedExceptions ? $logged : null;
    }
}
