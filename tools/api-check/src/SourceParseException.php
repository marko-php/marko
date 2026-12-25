<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use RuntimeException;

/**
 * Source text that is not valid PHP. The message is the parser's; the caller knows which file it came from.
 */
class SourceParseException extends RuntimeException {}
