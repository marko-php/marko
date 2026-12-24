<?php

declare(strict_types=1);

namespace Marko\Routing\Discovery;

use Marko\Core\Discovery\DiscoveryCacheContributorInterface;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Exceptions\HttpExceptionResponderException;
use Marko\Routing\Http\HttpExceptionResponderInterface;

/**
 * Stores the discovered HTTP exception responders in the discovery cache, in
 * priority order, so a cached boot builds the responder list without scanning
 * the modules.
 */
readonly class HttpExceptionResponderCacheContributor implements DiscoveryCacheContributorInterface
{
    public const string KEY = 'http_exception_responders';

    public function __construct(
        private HttpExceptionResponderDiscovery $discovery,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @param array<ModuleManifest> $modules
     * @return array<int, array{className: string, priority: int, exceptions: list<string>, methods: list<string>, paths: list<string>}>
     * @throws HttpExceptionResponderException|ModuleException
     */
    public function compile(
        array $modules,
    ): array {
        return array_map(
            fn (HttpExceptionResponderDefinition $definition): array => [
                'className' => $definition->className,
                'priority' => $definition->priority,
                'exceptions' => $definition->exceptions,
                'methods' => $definition->methods,
                'paths' => $definition->paths,
            ],
            $this->discovery->discoverAll($modules),
        );
    }

    /**
     * Rebuild the responder definitions from a cached section, keeping its order.
     *
     * @param array<mixed> $section
     * @return array<int, HttpExceptionResponderDefinition>
     * @throws DiscoveryCacheException
     */
    public function hydrate(
        array $section,
    ): array {
        $definitions = [];

        foreach ($section as $index => $record) {
            if (!is_array($record)) {
                throw DiscoveryCacheException::malformedSection(
                    key: self::KEY,
                    reason: "responder $index must be an array",
                );
            }

            $className = $record['className'] ?? null;
            $priority = $record['priority'] ?? null;

            if (!is_string($className)) {
                throw DiscoveryCacheException::malformedSection(
                    key: self::KEY,
                    reason: "responder $index.className must be a string",
                );
            }

            if (!is_int($priority)) {
                throw DiscoveryCacheException::malformedSection(
                    key: self::KEY,
                    reason: "responder $index.priority must be an int",
                );
            }

            /** @var class-string<HttpExceptionResponderInterface> $className */
            $definitions[] = new HttpExceptionResponderDefinition(
                $className,
                $priority,
                $this->stringListField($record, $index, 'exceptions'),
                $this->stringListField($record, $index, 'methods'),
                $this->stringListField($record, $index, 'paths'),
            );
        }

        return $definitions;
    }

    /**
     * A filter list of a cached record. A missing key is malformed, never "no filter".
     *
     * @param array<mixed> $record
     * @return list<string>
     * @throws DiscoveryCacheException
     */
    private function stringListField(
        array $record,
        int|string $index,
        string $field,
    ): array {
        if (
            !isset($record[$field])
            || !is_array($record[$field])
            || !array_all($record[$field], is_string(?))
        ) {
            throw DiscoveryCacheException::malformedSection(
                key: self::KEY,
                reason: "responder $index.$field must be a list of strings",
            );
        }

        return array_values($record[$field]);
    }
}
