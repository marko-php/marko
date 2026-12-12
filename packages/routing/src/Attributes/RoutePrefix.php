<?php

declare(strict_types=1);

namespace Marko\Routing\Attributes;

use Attribute;

/**
 * Prefixes the path (and optionally the name) of every route declared in a
 * controller class:
 *
 *     #[RoutePrefix('/api/v1', namePrefix: 'api.v1.')]
 *
 * The prefix can come from a config key, so an app chooses where the routes live:
 *
 *     #[RoutePrefix(config: 'admin.route_prefix')]
 *
 * With both, the config value comes first: `config: 'admin.route_prefix'` set to
 * '/admin' and `prefix: '/api/v1'` give '/admin/api/v1'. A config value of '/'
 * adds no prefix. The config value must be an absolute static path, without
 * route parameters. The resolved path is stored in the discovery cache, so run
 * `discovery:cache` again after changing the value.
 *
 * The prefix applies to the methods its class declares. A subclass, such as a
 * #[Preference], without its own prefix keeps the parent's prefix; inherited
 * methods always keep the prefix of the class that declares them.
 */
#[Attribute(Attribute::TARGET_CLASS)]
readonly class RoutePrefix
{
    public function __construct(
        public string $prefix = '',
        public string $namePrefix = '',
        public ?string $config = null,
    ) {}
}
