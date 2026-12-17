<?php

declare(strict_types=1);

// The real defaults of marko/routing: the signing key comes from URL_SIGNING_KEY and is empty without it.
//
// config/ -> keys-app/ -> fixtures/ -> tests/ -> testing/ -> packages/
return require dirname(__DIR__, 5) . '/routing/config/routing.php';
