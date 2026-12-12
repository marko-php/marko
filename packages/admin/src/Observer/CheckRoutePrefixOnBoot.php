<?php

declare(strict_types=1);

namespace Marko\Admin\Observer;

use Marko\Admin\Config\AdminConfigInterface;
use Marko\Admin\Exceptions\InvalidAdminConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Observer;
use Marko\Core\Event\ApplicationBooted;

/**
 * Fails the boot when `admin.route_prefix` is invalid.
 *
 * The admin routes read the config key directly and treat `/` as "no prefix", which would
 * put the admin area on the app's own `/`. Reading the prefix through AdminConfigInterface
 * applies the one rule everything else uses.
 *
 * A cached boot runs this too: it costs one string check, and an invalid prefix never
 * reaches a cache because `marko discovery:cache` always boots live.
 */
#[Observer(event: ApplicationBooted::class)]
readonly class CheckRoutePrefixOnBoot
{
    public function __construct(
        private AdminConfigInterface $adminConfig,
    ) {}

    /**
     * @throws InvalidAdminConfigException|ConfigNotFoundException
     */
    public function handle(
        ApplicationBooted $event,
    ): void {
        $this->adminConfig->getRoutePrefix();
    }
}
