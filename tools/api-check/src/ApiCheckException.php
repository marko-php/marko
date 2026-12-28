<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use RuntimeException;

/**
 * Why the check could not run. The message is written for the person who ran it.
 */
class ApiCheckException extends RuntimeException {}
