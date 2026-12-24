<?php

declare(strict_types=1);

// Rector prints the exception below on stdout, and a PHP warning or crash goes to stderr
fwrite(STDERR, 'rector-stderr-marker' . PHP_EOL);

throw new RuntimeException('The copied rector.php is broken on purpose');
