<?php

declare(strict_types=1);

namespace Marko\Cache\Memory\Lock;

use Marko\Cache\Lock\InMemoryLockStore;

/**
 * The array driver's lock store. The locking itself is in marko/cache, so
 * marko/testing can use it without requiring this driver.
 */
class ArrayLockStore extends InMemoryLockStore {}
