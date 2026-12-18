<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Exceptions\IndexCacheException;
use Marko\CodeIndexer\ValueObject\MiddlewareEntry;
use Marko\CodeIndexer\ValueObject\ObserverEntry;
use Marko\CodeIndexer\ValueObject\PluginEntry;

readonly class AttributeFeature
{
    private const string COMMAND_NAME_PATTERN = '/^[a-z][a-z0-9-]*(:[a-z][a-z0-9-]*)*$/';

    private const string CLASS_NAME_PATTERN = '/^[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/';

    private const array ROUTE_ATTRIBUTES = [
        AttributeArgumentReader::ATTRIBUTES['Get'],
        AttributeArgumentReader::ATTRIBUTES['Post'],
        AttributeArgumentReader::ATTRIBUTES['Put'],
        AttributeArgumentReader::ATTRIBUTES['Patch'],
        AttributeArgumentReader::ATTRIBUTES['Delete'],
        AttributeArgumentReader::ATTRIBUTES['Head'],
        AttributeArgumentReader::ATTRIBUTES['Options'],
    ];

    public function __construct(
        private IndexCache $index,
        private AttributeArgumentReader $argumentReader = new AttributeArgumentReader(),
        private ClassReference $classReference = new ClassReference(),
    ) {}

    /**
     * Returns LSP completion items.
     *
     * @return list<array<string, mixed>>
     * @throws IndexCacheException
     */
    public function complete(
        string $text,
        int $line,
        int $character,
    ): array {
        $positions = new DocumentPositions($text);
        $argument = $this->argumentReader->read($text, $positions->offsetAt($line, $character));

        if ($argument === null) {
            return [];
        }

        if (
            $argument->attribute === AttributeArgumentReader::ATTRIBUTES['Middleware']
            && $this->isArgument($argument, 'middleware')
        ) {
            return $this->classItems(
                array_map(fn (MiddlewareEntry $entry): string => $entry->class, $this->index->getMiddleware()),
                $argument,
                $text,
                $positions,
            );
        }

        if (
            $argument->attribute === AttributeArgumentReader::ATTRIBUTES['Observer']
            && $this->isArgument($argument, 'event')
            && !$argument->inArray
        ) {
            return $this->classItems(
                $this->classNames(array_map(
                    fn (ObserverEntry $entry): string => $entry->event,
                    $this->index->getObservers(),
                )),
                $argument,
                $text,
                $positions,
            );
        }

        if (
            $argument->attribute === AttributeArgumentReader::ATTRIBUTES['Plugin']
            && $this->isArgument($argument, 'target')
            && !$argument->inArray
        ) {
            return $this->classItems(
                $this->classNames(array_map(
                    fn (PluginEntry $entry): string => $entry->target,
                    $this->index->getPlugins(),
                )),
                $argument,
                $text,
                $positions,
            );
        }

        if (
            in_array($argument->attribute, self::ROUTE_ATTRIBUTES, true)
            && $this->isArgument($argument, 'path')
            && !$argument->inArray
            && $argument->quote !== null
        ) {
            return $this->pathItems($argument, $positions);
        }

        return [];
    }

    /**
     * The next segment of the known paths, like a directory listing.
     *
     * @return list<array<string, mixed>>
     * @throws IndexCacheException
     */
    private function pathItems(
        AttributeArgument $argument,
        DocumentPositions $positions,
    ): array {
        $partial = $argument->partial;
        $paths = [];

        foreach ($this->index->getRoutes() as $route) {
            if (
                $route->path === ''
                || !str_starts_with($route->path, $partial)
                || strlen($route->path) <= strlen($partial)
            ) {
                continue;
            }

            $slash = strpos($route->path, '/', strlen($partial) + 1);
            $paths[] = $slash === false ? $route->path : substr($route->path, 0, $slash);
        }

        $paths = array_unique($paths);
        sort($paths, SORT_STRING);
        $range = [
            'start' => $positions->positionAt($argument->start),
            'end' => $positions->positionAt($argument->end),
        ];

        return array_map(
            fn (string $path): array => [
                'label' => $path,
                'kind' => 14,
                'filterText' => $path,
                'textEdit' => ['range' => $range, 'newText' => $path],
            ],
            $paths,
        );
    }

    /**
     * Names as written in the source of the attributes: drop a leading backslash, keep only valid class names.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function classNames(
        array $names,
    ): array {
        return array_values(array_unique(array_filter(
            array_map(fn (string $name): string => ltrim($name, '\\'), $names),
            fn (string $name): bool => preg_match(self::CLASS_NAME_PATTERN, $name) === 1,
        )));
    }

    /**
     * @param list<string> $classes
     * @return list<array<string, mixed>>
     */
    private function classItems(
        array $classes,
        AttributeArgument $argument,
        string $text,
        DocumentPositions $positions,
    ): array {
        $range = [
            'start' => $positions->positionAt($argument->start),
            'end' => $positions->positionAt($argument->end),
        ];

        if ($argument->quote !== null) {
            return $this->quotedClassItems(array_unique($classes), $argument, $range);
        }

        $partial = strtolower(ltrim($argument->partial, '\\'));
        $qualified = str_contains($argument->partial, '\\');
        $matching = array_values(array_filter(
            array_unique($classes),
            fn (string $class): bool => str_contains(
                strtolower($qualified ? $class : $this->shortName($class)),
                $partial,
            ),
        ));
        $decisions = $this->classReference->forClasses($matching, $text, $argument->start, $argument->end);

        return array_map(
            fn (string $class): array => [
                'label' => $this->shortName($class),
                'kind' => 7,
                'detail' => $class,
                'filterText' => $qualified
                    ? (str_starts_with($argument->partial, '\\') ? '\\' : '') . $class
                    : $this->shortName($class),
                'textEdit' => ['range' => $range, 'newText' => $decisions[$class]['newText']],
                ...($decisions[$class]['additionalTextEdits'] === []
                    ? []
                    : ['additionalTextEdits' => $decisions[$class]['additionalTextEdits']]),
            ],
            $matching,
        );
    }

    /**
     * A class name written inside a string: the full name, with the backslashes the string needs.
     *
     * @param array<int, string> $classes
     * @param array{start: array{line: int, character: int}, end: array{line: int, character: int}} $range
     * @return list<array<string, mixed>>
     */
    private function quotedClassItems(
        array $classes,
        AttributeArgument $argument,
        array $range,
    ): array {
        $partial = strtolower(str_replace('\\\\', '\\', ltrim($argument->partial, '\\')));
        $doubled = $argument->quote === '"'
            || str_contains($argument->partial, '\\\\');
        $leading = str_repeat('\\', strlen($argument->partial) - strlen(ltrim($argument->partial, '\\')));

        return array_values(array_map(
            function (string $class) use ($doubled, $leading, $range): array {
                $written = $doubled
                    ? str_replace('\\', '\\\\', $class)
                    : $class;

                return [
                    'label' => $class,
                    'kind' => 7,
                    'filterText' => $leading . $written,
                    'textEdit' => ['range' => $range, 'newText' => $written],
                ];
            },
            array_filter(
                $classes,
                fn (string $class): bool => str_contains(strtolower($class), $partial),
            ),
        ));
    }

    private function isArgument(
        AttributeArgument $argument,
        string $name,
    ): bool {
        return $argument->name === $name
            || (
                $argument->name === null
                && $argument->position === 0
            );
    }

    private function shortName(
        string $class,
    ): string {
        return array_last(explode('\\', $class));
    }

    /**
     * Returns diagnostics for invalid Command names in the document.
     *
     * @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, severity: int, message: string, code: string}>
     */
    public function diagnostics(
        string $documentText,
    ): array {
        $diagnostics = [];
        $lines = explode("\n", $documentText);

        foreach ($lines as $lineNum => $line) {
            if (preg_match('/#\[\s*Command\s*\(\s*name\s*:\s*[\'"]([^\'"]+)[\'"]/', $line, $m, PREG_OFFSET_CAPTURE)) {
                $name = $m[1][0];

                if (!preg_match(self::COMMAND_NAME_PATTERN, $name)) {
                    $diagnostics[] = [
                        'range' => [
                            'start' => ['line' => $lineNum, 'character' => $m[1][1]],
                            'end' => ['line' => $lineNum, 'character' => $m[1][1] + strlen($name)],
                        ],
                        'severity' => 1,
                        'message' => "Invalid command name format: $name (expected lowercase 'name' or 'group:command')",
                        'code' => 'marko.command.invalid_name',
                    ];
                }
            }
        }

        return $diagnostics;
    }
}
