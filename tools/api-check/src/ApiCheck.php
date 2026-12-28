<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use RuntimeException;
use StreamException;
use Throwable;
use UnexpectedValueException;

/**
 * Compares the API of `packages/*\/src` at two git refs and reports the breaking changes.
 */
readonly class ApiCheck
{
    private const string ALLOW_BREAKING = '--allow-breaking';

    private const string USAGE = 'Usage: php tools/api-check.php [--allow-breaking] <base ref> [<head ref>]';

    private const string LIMITS = 'This check reads signatures only, so a pass is not proof. Out of reach: behaviour, '
        . 'values of defaults, constants and enum cases, property hooks, config keys, `module.php` keys, '
        . "CLI commands and options, events, templates, and stored data formats.\n";

    public function __construct(
        private SurfaceReader $surfaceReader = new SurfaceReader(),
        private SurfaceComparison $comparison = new SurfaceComparison(),
    ) {}

    /**
     * @param list<string> $arguments the command line, without the script name
     * @param string $directory a directory of the repository to check
     * @param resource $output
     * @param resource $errors
     *
     * @return int the exit code
     */
    public function run(
        array $arguments,
        string $directory,
        $output,
        $errors,
    ): int {
        try {
            return $this->check($arguments, $directory, $output);
        } catch (ApiCheckException $exception) {
            fwrite($errors, $exception->getMessage() . "\n");

            return 2;
        } catch (Throwable $exception) {
            // Exit code 1 means breaking changes, so nothing that went wrong may end with it.
            fwrite($errors, $exception::class . ': ' . $exception->getMessage() . "\n");

            return 2;
        }
    }

    /**
     * @param list<string> $arguments
     * @param resource $output
     * @throws ApiCheckException|RuntimeException|StreamException|UnexpectedValueException
     */
    private function check(
        array $arguments,
        string $directory,
        $output,
    ): int {
        $refs = array_values(array_diff($arguments, [self::ALLOW_BREAKING]));

        if (
            $refs === []
            || count($refs) > 2
            || array_any($refs, str_starts_with(?, '-'))
        ) {
            throw new ApiCheckException(self::USAGE);
        }

        $repository = GitRepository::containing($directory);
        $base = $repository->commit($refs[0]);
        $head = isset($refs[1]) ? $repository->commit($refs[1]) : null;
        // From the merge base, so what the base ref gained since the branches split is not reported as removed.
        $mergeBase = $repository->mergeBase($base, $head ?? 'HEAD');
        $old = $this->surface($repository->sources($mergeBase), "at $mergeBase");
        $new = $head === null
            ? $this->surface($repository->workingTreeSources(), 'in the working tree')
            : $this->surface($repository->sources($head), "at $refs[1]");
        $changes = $this->comparison->compare($old, $new);

        if ($changes === []) {
            fwrite($output, 'No breaking changes. Class-likes compared: ' . count($old) . "\n");

            return 0;
        }

        fwrite($output, $this->report($changes));

        if (in_array(self::ALLOW_BREAKING, $arguments, true)) {
            fwrite($output, "\nThese breaking changes are accepted because the change is marked as breaking.\n");

            return 0;
        }

        return 1;
    }

    /**
     * @param list<BreakingChange> $changes
     */
    private function report(
        array $changes,
    ): string {
        $lines = array_map(fn (BreakingChange $change): string => "$change->symbol: $change->message\n", $changes);

        return 'Breaking changes: ' . count($changes) . "\n\n" . implode('', $lines) . "\n" . self::LIMITS;
    }

    /**
     * @param array<string, string> $sources keyed by path
     * @param string $where where the files were read from, for the error message
     *
     * @return list<ClassSurface>
     * @throws ApiCheckException
     */
    private function surface(
        array $sources,
        string $where,
    ): array {
        $classes = [];

        foreach ($sources as $path => $source) {
            try {
                $classes[] = $this->surfaceReader->read($source);
            } catch (SourceParseException $exception) {
                throw new ApiCheckException("Cannot parse $path $where: {$exception->getMessage()}", 0, $exception);
            }
        }

        return array_merge([], ...$classes);
    }
}
