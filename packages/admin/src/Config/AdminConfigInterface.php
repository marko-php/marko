<?php

declare(strict_types=1);

namespace Marko\Admin\Config;

use Marko\Admin\Exceptions\InvalidAdminConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;

interface AdminConfigInterface
{
    /**
     * The path under which the admin area lives: an absolute path without a trailing slash, never `/`.
     *
     * @throws InvalidAdminConfigException|ConfigNotFoundException
     */
    public function getRoutePrefix(): string;

    /**
     * @throws ConfigNotFoundException
     */
    public function getName(): string;
}
