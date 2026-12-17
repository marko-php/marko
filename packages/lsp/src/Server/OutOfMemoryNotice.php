<?php

declare(strict_types=1);

namespace Marko\Lsp\Server;

readonly class OutOfMemoryNotice
{
    private const string MEMORY_EXHAUSTED_PATTERN = '/(?:Allowed memory size|Hard memory limit) of (\d+) bytes exhausted/';

    private const int RESERVED_BYTES = 65536;

    /**
     * Writes the notice to STDERR at shutdown if the process died of memory exhaustion.
     */
    public function register(): void
    {
        $reserve = str_repeat('x', self::RESERVED_BYTES);

        register_shutdown_function(function () use (&$reserve): void {
            $reserve = null;
            $notice = $this->fromError(error_get_last());

            if ($notice !== null) {
                fwrite(STDERR, $notice);
            }
        });
    }

    /**
     * @param array{type: int, message: string, file: string, line: int}|null $error
     */
    public function fromError(
        ?array $error,
    ): ?string {
        if (
            $error === null
            || $error['type'] !== E_ERROR
            || preg_match(self::MEMORY_EXHAUSTED_PATTERN, $error['message'], $matches) !== 1
        ) {
            return null;
        }

        return sprintf(
            "marko-lsp: The language server ran out of memory (limit: %s bytes).\n"
            . "marko-lsp: Raise it with MARKO_LSP_MEMORY_LIMIT (for example 512M) when using the Claude Code plugin,\n"
            . "marko-lsp: or run `php -d memory_limit=512M vendor/bin/marko lsp:serve` from an editor config.\n",
            $matches[1],
        );
    }
}
