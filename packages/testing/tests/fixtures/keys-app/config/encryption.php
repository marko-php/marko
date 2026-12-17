<?php

declare(strict_types=1);

// The real defaults of marko/encryption: the key comes from ENCRYPTION_KEY and is empty without it.
//
// config/ -> keys-app/ -> fixtures/ -> tests/ -> testing/ -> packages/
return require dirname(__DIR__, 5) . '/encryption/config/encryption.php';
