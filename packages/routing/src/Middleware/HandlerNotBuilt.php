<?php

declare(strict_types=1);

namespace Marko\Routing\Middleware;

/**
 * Marks an exception whose handler could not be built: the pipeline writes the
 * original in full only if it leaves the pipeline, because a middleware further
 * out may catch and log it.
 */
readonly class HandlerNotBuilt {}
