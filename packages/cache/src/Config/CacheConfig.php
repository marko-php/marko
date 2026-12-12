<?php

declare(strict_types=1);

namespace Marko\Cache\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Time\Durations;
use Time\Duration;

readonly class CacheConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
        private ProjectPaths $paths,
    ) {}

    public function driver(): string
    {
        return $this->config->getString('cache.driver');
    }

    /**
     * A relative cache.path resolves against the project root, never getcwd():
     * FPM, CGI and mod_php chdir into public/ before running the front controller.
     */
    public function path(): string
    {
        return $this->paths->resolve($this->config->getString('cache.path'));
    }

    /**
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    public function defaultTtl(): Duration
    {
        return Durations::ofSeconds($this->config->getInt('cache.default_ttl'), 'cache.default_ttl');
    }
}
