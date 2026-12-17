<?php

declare(strict_types=1);

use Marko\Testing\Database\RefreshDatabase;

// The database project is built by the parent test, which passes its path in this variable.
RefreshDatabase::perTest((string) getenv('MARKO_REFRESH_FIXTURE_BASE'))->in('Feature');
