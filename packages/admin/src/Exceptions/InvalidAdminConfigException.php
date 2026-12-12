<?php

declare(strict_types=1);

namespace Marko\Admin\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class InvalidAdminConfigException extends MarkoException
{
    public static function routePrefixMustStartWithSlash(
        string $prefix,
    ): self {
        return new self(
            message: "Admin route prefix must start with '/', got: '$prefix'",
            context: 'While validating admin configuration',
            suggestion: "Update the 'admin.route_prefix' config to start with '/'",
        );
    }

    public static function routePrefixIsOnlySlashes(
        string $prefix,
    ): self {
        return new self(
            message: "Admin route prefix must name a path, got: '$prefix'. "
                . "A prefix of only slashes would put the admin area on the app's own '/', "
                . "and '/' followed by '/login' gives '//login', which a browser reads as another host",
            context: 'While validating admin configuration',
            suggestion: "Set the 'admin.route_prefix' config to a path such as '/admin'",
        );
    }
}
