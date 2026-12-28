<?php

declare(strict_types=1);

namespace Marko\Routing\Discovery;

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Attributes\HttpExceptionResponder;
use Marko\Routing\Exceptions\HttpExceptionResponderException;
use Marko\Routing\Http\HttpExceptionResponderInterface;
use Marko\Routing\RouteCollection;
use ReflectionClass;

/**
 * Discovers #[HttpExceptionResponder] classes in every module's src/ directory.
 */
readonly class HttpExceptionResponderDiscovery
{
    public function __construct(
        private ClassFileParser $classFileParser = new ClassFileParser(),
    ) {}

    /**
     * Every #[HttpExceptionResponder] class across the given modules, highest
     * priority first.
     *
     * Responders with the same priority keep module load order, then file order.
     *
     * @param array<ModuleManifest> $modules
     * @return array<int, HttpExceptionResponderDefinition>
     * @throws HttpExceptionResponderException|ModuleException
     */
    public function discoverAll(
        array $modules,
    ): array {
        $definitions = [];

        foreach ($modules as $module) {
            foreach ($this->discoverInModule($module) as $definition) {
                $definitions[] = $definition;
            }
        }

        usort(
            $definitions,
            fn (HttpExceptionResponderDefinition $a, HttpExceptionResponderDefinition $b): int => $b->priority <=> $a->priority,
        );

        return $definitions;
    }

    /**
     * Every #[HttpExceptionResponder] class in one module's src/ directory, in file order.
     *
     * A cheap text match selects candidate files (they must contain "#[" and
     * mention "HttpExceptionResponder"); each class a candidate declares is then
     * loaded and confirmed with reflection, so a mention in a comment or a
     * longer attribute name is skipped.
     *
     * @return array<int, HttpExceptionResponderDefinition>
     * @throws HttpExceptionResponderException|ModuleException
     */
    public function discoverInModule(
        ModuleManifest $module,
    ): array {
        $srcPath = $module->path . '/src';

        if (!is_dir($srcPath)) {
            return [];
        }

        $definitions = [];

        foreach ($this->classFileParser->findPhpFilesWithAttributes($srcPath) as $file) {
            $filePath = $file->getPathname();
            $content = $this->classFileParser->readSource($filePath);

            if (
                !str_contains($content, '#[')
                || !str_contains($content, 'HttpExceptionResponder')
            ) {
                continue;
            }

            foreach ($this->classFileParser->extractClassNames($filePath) as $className) {
                $definition = $this->definitionFor($filePath, $className);

                if ($definition !== null) {
                    $definitions[] = $definition;
                }
            }
        }

        return $definitions;
    }

    /**
     * @throws HttpExceptionResponderException|ModuleException
     */
    private function definitionFor(
        string $filePath,
        string $className,
    ): ?HttpExceptionResponderDefinition {
        if (!$this->classFileParser->loadClass($filePath, $className)) {
            return null;
        }

        /** @var class-string $className */
        $reflection = new ReflectionClass($className);
        $attributes = $reflection->getAttributes(HttpExceptionResponder::class);

        if ($attributes === []) {
            return null;
        }

        if (!$reflection->implementsInterface(HttpExceptionResponderInterface::class)) {
            throw HttpExceptionResponderException::notAResponder($className);
        }

        $attribute = $attributes[0]->newInstance();
        $exceptions = $this->asList($className, 'exception', $attribute->exception);

        foreach ($exceptions as $exceptionClass) {
            $this->assertHttpException($className, $exceptionClass);
        }

        $methods = $this->asList($className, 'method', $attribute->method);

        foreach ($methods as $method) {
            if (!in_array($method, RouteCollection::METHOD_ORDER, true)) {
                throw HttpExceptionResponderException::unknownMethod(className: $className, method: $method);
            }
        }

        /** @var class-string<HttpExceptionResponderInterface> $className */
        return new HttpExceptionResponderDefinition(
            $className,
            $attribute->priority,
            $exceptions,
            $methods,
            $this->asList($className, 'path', $attribute->path),
        );
    }

    /**
     * @throws HttpExceptionResponderException
     */
    private function assertHttpException(
        string $className,
        string $exceptionClass,
    ): void {
        if (
            !class_exists($exceptionClass)
            && !interface_exists($exceptionClass)
        ) {
            throw HttpExceptionResponderException::unknownExceptionClass(
                className: $className,
                exceptionClass: $exceptionClass,
            );
        }

        if (!is_a($exceptionClass, HttpExceptionInterface::class, true)) {
            throw HttpExceptionResponderException::notAnHttpException(
                className: $className,
                exceptionClass: $exceptionClass,
            );
        }
    }

    /**
     * A filter as a list: `null` is no filter, an empty list or an empty string is a mistake.
     *
     * @param string|array<mixed>|null $value
     * @return list<string>
     * @throws HttpExceptionResponderException
     */
    private function asList(
        string $className,
        string $filter,
        string|array|null $value,
    ): array {
        if ($value === null) {
            return [];
        }

        $list = array_values((array) $value);

        if (
            $list === []
            || in_array('', $list, true)
        ) {
            throw HttpExceptionResponderException::emptyFilter(className: $className, filter: $filter);
        }

        /** @var list<string> $list */
        return $list;
    }
}
