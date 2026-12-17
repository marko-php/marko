<?php

declare(strict_types=1);

// The real marko/encryption-openssl wiring.
//
// encryption-openssl/ -> marko/ -> vendor/ -> keys-app/ -> fixtures/ -> tests/ -> testing/ -> packages/
return require dirname(__DIR__, 7) . '/encryption-openssl/module.php';
