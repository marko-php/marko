<?php

declare(strict_types=1);

namespace Marko\Admin\Exceptions;

/**
 * No admin section is registered under the requested id. Other failures of a
 * section lookup, such as a section that cannot be built, are a plain AdminException.
 */
class AdminSectionNotFoundException extends AdminException {}
