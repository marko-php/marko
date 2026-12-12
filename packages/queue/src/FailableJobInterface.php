<?php

declare(strict_types=1);

namespace Marko\Queue;

/**
 * A job that cleans up after itself when it fails for the last time.
 *
 * It marks a job that has a public failed() method. The first parameter of failed() is the Throwable that
 * failed the job, whatever it is called, and every other parameter is resolved from the container. The
 * interface does not declare the method, so a job type-hints the services it needs.
 *
 * FailedJobHandler calls failed() once, after the job is stored as failed and before
 * JobFailedEvent is dispatched: on the last attempt, on a timeout, on an invalid backoff,
 * when the database driver finds the job's attempts used up by crashed workers, and when
 * the sync driver runs a job that throws. queue:retry does not call it.
 *
 * Undo or flag whatever the job left half-done. Keep failed() short: on a timeout it runs inside
 * the alarm signal handler just before the worker process exits.
 */
interface FailableJobInterface {}
