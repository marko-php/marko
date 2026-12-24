<?php

declare(strict_types=1);

namespace Marko\Testing\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class AssertionFailedException extends MarkoException
{
    public static function expectedDispatched(
        string $eventClass,
    ): self {
        return new self(
            message: "Expected [$eventClass] to be dispatched but it was not.",
            context: "Event class: $eventClass",
            suggestion: 'Ensure the event is dispatched before asserting.',
        );
    }

    public static function unexpectedDispatched(
        string $eventClass,
    ): self {
        return new self(
            message: "Expected [$eventClass] NOT to be dispatched but it was.",
            context: "Event class: $eventClass",
            suggestion: 'Remove the dispatch call or update your test expectation.',
        );
    }

    public static function expectedCount(
        string $type,
        int $expected,
        int $actual,
    ): self {
        return new self(
            message: "Expected $expected $type but got $actual.",
            context: "Expected: $expected, Actual: $actual",
            suggestion: "Ensure exactly $expected $type are created before asserting.",
        );
    }

    public static function expectedContains(
        string $type,
        string $needle,
    ): self {
        return new self(
            message: "Expected $type collection to contain $needle but it was not found.",
            context: "Looking for: $needle in $type collection",
            suggestion: "Ensure the $type is created or dispatched before asserting.",
        );
    }

    public static function unexpectedContains(
        string $type,
        string $needle,
    ): self {
        return new self(
            message: "Expected $type collection NOT to contain $needle but it was found.",
            context: "Found: $needle in $type collection",
            suggestion: "Remove the $type or update your test expectation.",
        );
    }

    public static function expectedEmpty(
        string $type,
    ): self {
        return new self(
            message: "Expected no $type but some were found.",
            context: "Type: $type",
            suggestion: "Ensure no $type are created before asserting.",
        );
    }

    public static function unexpectedEmpty(
        string $type,
    ): self {
        return new self(
            message: "Expected at least one $type but none were found.",
            context: "Type: $type",
            suggestion: "Ensure at least one $type is created before asserting.",
        );
    }

    public static function expectedAuthenticated(): self
    {
        return new self(
            message: 'Expected user to be authenticated but no user is set.',
            context: 'Guard has no authenticated user.',
            suggestion: 'Call login() or setUser() before asserting authentication.',
        );
    }

    /**
     * @param list<string> $command
     */
    public static function strayProcess(
        array $command,
    ): self {
        $quoted = self::quoteCommand($command);
        $list = '[' . implode(', ', array_map(fn (string $word): string => var_export($word, true), $command)) . ']';

        return new self(
            message: "Unexpected process: $quoted",
            context: 'FakeProcessRunner has no stub whose command is the start of this one.',
            suggestion: "Register a result with stub($list, new ProcessResult()), "
                . 'or stub([], new ProcessResult()) to answer every command.',
        );
    }

    /**
     * @param list<string> $command
     * @param array<list<string>> $ran
     */
    public static function expectedProcess(
        array $command,
        array $ran,
    ): self {
        return new self(
            message: 'Expected a process starting with ' . self::quoteCommand($command) . ' to run but none did.',
            context: $ran === []
                ? 'No process ran.'
                : 'Commands that ran: '
                    . implode('; ', array_map(fn (array $words): string => self::quoteCommand($words), $ran)),
            suggestion: 'Ensure the code under test runs the command before asserting.',
        );
    }

    /**
     * @param list<string> $command
     */
    public static function unexpectedProcess(
        array $command,
    ): self {
        return new self(
            message: 'Expected no process starting with ' . self::quoteCommand($command) . ' to run but one did.',
            context: 'Command: ' . self::quoteCommand($command),
            suggestion: 'Remove the command or update your test expectation.',
        );
    }

    public static function strayRequest(
        string $method,
        string $url,
    ): self {
        return new self(
            message: "Unexpected HTTP request: $method $url",
            context: 'FakeHttpClient has no stub matching this URL and no queued response left.',
            suggestion: 'Register a response with stub($urlPattern, $response) or queue($response), '
                . 'or call preventStrayRequests(false) to allow unmatched requests.',
        );
    }

    /**
     * A TestResponse assertion failed. The message carries the response status and the
     * start of the body, so the failure explains itself without a debugger.
     */
    public static function responseAssertion(
        string $expectation,
        int $status,
        string $body,
    ): self {
        $excerpt = self::bodyExcerpt($body);

        return new self(
            message: "$expectation\n\nResponse status: $status\nResponse body: $excerpt",
            context: "Response status: $status",
            suggestion: 'Check the route, its middleware and the controller for the request that produced this response.',
        );
    }

    /**
     * A CommandResult assertion failed. The message carries the command, its exit code and
     * both outputs, so the failure explains itself without a debugger.
     */
    public static function commandAssertion(
        string $expectation,
        string $command,
        int $exitCode,
        string $stdout,
        string $stderr,
    ): self {
        $stdoutExcerpt = self::bodyExcerpt($stdout);
        $stderrExcerpt = self::bodyExcerpt($stderr);

        return new self(
            message: "$expectation\n\nCommand: $command\nExit code: $exitCode\n"
                . "Standard output: $stdoutExcerpt\nStandard error: $stderrExcerpt",
            context: "Command: $command, exit code: $exitCode",
            suggestion: 'Check the command, its arguments and the services it uses for the run that produced this result.',
        );
    }

    /**
     * A TestClient auth assertion failed: the guard, as the next request would see it,
     * does not hold the expected user.
     */
    public static function guardAssertion(
        string $expectation,
        string $guard,
    ): self {
        return new self(
            message: $expectation,
            context: "Guard [$guard], read from the session the client's next request would carry.",
            suggestion: 'Check that the login or logout request succeeded and that the client kept the session cookie '
                . 'it was sent (see cookieJar()).',
        );
    }

    public static function invalidJsonResponse(
        int $status,
        string $body,
        string $error,
    ): self {
        return self::responseAssertion(
            expectation: "Expected the response body to be valid JSON but decoding failed: $error.",
            status: $status,
            body: $body,
        );
    }

    public static function notStreamedResponse(
        string $responseClass,
    ): self {
        return new self(
            message: "Expected a streamed response but got $responseClass.",
            context: 'TestResponse::streamedContent() runs StreamedResponseInterface::sendBody(); this response holds its body in body().',
            suggestion: 'Read body() for a regular Response, or return a StreamedResponse, FileResponse or other StreamedResponseInterface from the route.',
        );
    }

    public static function unexpectedGuest(): self
    {
        return new self(
            message: 'Expected user to be a guest but a user is authenticated.',
            context: 'Guard has an authenticated user.',
            suggestion: 'Call logout() or setUser(null) before asserting guest state.',
        );
    }

    public static function expectedPathExists(
        string $path,
    ): self {
        return new self(
            message: "Expected '$path' to exist on the fake filesystem but it does not.",
            context: "Path: $path",
            suggestion: 'Ensure the code under test writes to this path on the disk the fake replaces.',
        );
    }

    public static function unexpectedPathExists(
        string $path,
    ): self {
        return new self(
            message: "Expected '$path' to be missing from the fake filesystem but it exists.",
            context: "Path: $path",
            suggestion: 'Remove the write or update your test expectation.',
        );
    }

    public static function unexpectedContent(
        string $path,
        string $expected,
        string $actual,
    ): self {
        return new self(
            message: "Expected '$path' to contain the expected contents but they differ.",
            context: 'Expected: ' . self::bodyExcerpt($expected) . "\nActual: " . self::bodyExcerpt($actual),
            suggestion: 'Check what the code under test writes to this path.',
        );
    }

    public static function expectedDirectoryExists(
        string $path,
    ): self {
        return new self(
            message: "Expected directory '$path' to exist on the fake filesystem but it does not.",
            context: "Path: $path",
            suggestion: 'Create the directory, or write a file inside it, before asserting.',
        );
    }

    /**
     * @param list<string> $entries
     */
    public static function expectedDirectoryEmpty(
        string $path,
        array $entries,
    ): self {
        $list = implode(', ', $entries);

        return new self(
            message: "Expected directory '$path' to be empty but it contains: $list",
            context: 'Entries: ' . count($entries),
            suggestion: 'Ensure the code under test removes these entries, or update your test expectation.',
        );
    }

    public static function unknownUploadUrl(
        string $url,
    ): self {
        return new self(
            message: "The fake filesystem did not hand out the upload URL '$url'.",
            context: "URL: $url",
            suggestion: 'Send each part to the URL the code under test got from partUrl(), and enable direct uploads with capabilities: [DirectUploadInterface::class].',
        );
    }

    public static function expiredUploadUrl(
        string $url,
    ): self {
        return new self(
            message: "The upload URL '$url' has expired: a real browser would get a 403.",
            context: "URL: $url",
            suggestion: 'Ask the code under test for a new part URL, or send the part before the expiration.',
        );
    }

    /**
     * @param list<string> $paths
     */
    public static function pendingUploads(
        array $paths,
    ): self {
        $list = implode(', ', $paths);

        return new self(
            message: "Expected every upload on the fake filesystem to be completed or aborted but these are pending: $list",
            context: 'Pending uploads: ' . count($paths),
            suggestion: 'Complete or abort the uploads in the code under test, or update your test expectation.',
        );
    }

    /**
     * @param list<string> $acquired
     */
    public static function expectedLockAcquired(
        string $name,
        array $acquired,
    ): self {
        return new self(
            message: "Expected lock '$name' to be acquired but it was not.",
            context: self::acquiredLocks($acquired),
            suggestion: 'Ensure the code under test acquires this lock before asserting, and that the name is spelled the same.',
        );
    }

    public static function unexpectedLockAcquired(
        string $name,
    ): self {
        return new self(
            message: "Expected lock '$name' NOT to be acquired but it was.",
            context: "Lock: $name",
            suggestion: 'Remove the acquire call or update your test expectation.',
        );
    }

    /**
     * @param list<string> $acquired
     */
    public static function expectedLockReleased(
        string $name,
        string $problem,
        array $acquired,
    ): self {
        return new self(
            message: "Expected lock '$name' to be released but it $problem.",
            context: self::acquiredLocks($acquired),
            suggestion: 'Ensure the code under test calls release() or forceRelease() on this lock; an expired lock does not count as released.',
        );
    }

    /**
     * @param list<string> $keys
     */
    public static function expectedCacheKey(
        string $key,
        array $keys,
    ): self {
        return new self(
            message: "Expected the cache to hold '$key' but it does not.",
            context: self::cacheKeys($keys),
            suggestion: 'Ensure the code under test writes this key before asserting, and that the key is spelled the same.',
        );
    }

    /**
     * @param list<string> $keys
     */
    public static function unexpectedCacheKey(
        string $key,
        array $keys,
    ): self {
        return new self(
            message: "Expected the cache NOT to hold '$key' but it does.",
            context: self::cacheKeys($keys),
            suggestion: 'Remove the write, or delete or expire the key before asserting.',
        );
    }

    public static function unexpectedCacheValue(
        string $key,
        mixed $value,
    ): self {
        $dump = preg_replace('/\s+/', ' ', print_r($value, true));
        $excerpt = mb_strlen($dump) > 200 ? mb_substr($dump, 0, 200) . '...' : $dump;

        return new self(
            message: "The cache holds '$key' but the callback did not accept its value.",
            context: 'Value type: ' . get_debug_type($value) . ", value: $excerpt",
            suggestion: 'Check what the code under test stores under this key, or update the callback.',
        );
    }

    /**
     * @param list<string> $attempted
     */
    public static function expectedRateLimitAttempt(
        string $key,
        ?int $expected,
        int $actual,
        array $attempted,
    ): self {
        $times = $expected === null
            ? 'at least once'
            : "$expected times";

        return new self(
            message: "Expected the rate limiter to be attempted for '$key' $times but it was attempted $actual times.",
            context: self::attemptedKeys($attempted),
            suggestion: 'Ensure the code under test calls attempt() with this key, and that the key is spelled the same.',
        );
    }

    /**
     * @param list<string> $attempted
     */
    public static function unexpectedRateLimitAttempt(
        string $key,
        int $actual,
        array $attempted,
    ): self {
        return new self(
            message: "Expected the rate limiter NOT to be attempted for '$key' but it was attempted $actual times.",
            context: self::attemptedKeys($attempted),
            suggestion: 'Remove the attempt() call or update your test expectation.',
        );
    }

    /**
     * @param list<string> $attempted
     */
    private static function attemptedKeys(
        array $attempted,
    ): string {
        return $attempted === []
            ? 'No key was attempted.'
            : 'Keys attempted: ' . implode(', ', array_unique($attempted));
    }

    /**
     * @param list<string> $keys
     */
    private static function cacheKeys(
        array $keys,
    ): string {
        return $keys === []
            ? 'The cache holds no keys.'
            : 'The cache holds: ' . implode(', ', $keys);
    }

    /**
     * @param list<string> $acquired
     */
    private static function acquiredLocks(
        array $acquired,
    ): string {
        return $acquired === []
            ? 'No lock was acquired.'
            : 'Locks acquired: ' . implode(', ', array_unique($acquired));
    }

    /**
     * @param list<string> $command
     */
    private static function quoteCommand(
        array $command,
    ): string {
        return implode(' ', array_map(fn (string $word): string => "'$word'", $command));
    }

    private static function bodyExcerpt(
        string $body,
    ): string {
        $limit = 500;

        if ($body === '') {
            return '(empty)';
        }

        if (strlen($body) <= $limit) {
            return $body;
        }

        return substr($body, 0, $limit) . '... (' . (strlen($body) - $limit) . ' more bytes)';
    }
}
