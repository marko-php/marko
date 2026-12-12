<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Config;

use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\Core\Support\StreamContext;
use PhpParser\Error;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

class ConfigScanner
{
    private Parser $parser;

    /** @var list<array{file: string, error: string}> */
    private array $diagnostics = [];

    public function __construct()
    {
        $factory = new ParserFactory();
        $this->parser = $factory->createForHostVersion();
    }

    /** @return list<ConfigKeyEntry> */
    public function scan(
        ModuleInfo $module,
    ): array {
        return $this->scanDirectory($module->path . '/config', $module->name);
    }

    /**
     * Scan every `*.php` file directly inside a config directory. Used for module
     * config dirs and for the project-root `config/` dir, which belongs to no module.
     *
     * @return list<ConfigKeyEntry>
     */
    public function scanDirectory(
        string $configDir,
        string $moduleName,
    ): array {
        if (!is_dir($configDir)) {
            return [];
        }

        $entries = [];
        foreach (glob($configDir . '/*.php') ?: [] as $file) {
            $entries = [...$entries, ...$this->scanFile($file, $moduleName)];
        }

        return $entries;
    }

    /**
     * One entry per config file of a module, also for files that could not be read.
     *
     * @return list<ConfigFileEntry>
     */
    public function scanFiles(
        ModuleInfo $module,
    ): array {
        return $this->scanFilesInDirectory($module->path . '/config', $module->name);
    }

    /**
     * One entry per `*.php` file directly inside a config directory.
     *
     * @return list<ConfigFileEntry>
     */
    public function scanFilesInDirectory(
        string $configDir,
        string $moduleName,
    ): array {
        return array_map(
            fn (string $file): ConfigFileEntry => new ConfigFileEntry(
                name: basename($file, '.php'),
                module: $moduleName,
                file: $file,
                openPrefixes: $this->readFile($file, $moduleName)['openPrefixes'],
            ),
            glob($configDir . '/*.php') ?: [],
        );
    }

    /** @return list<array{file: string, error: string}> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /** @return list<ConfigKeyEntry> */
    private function scanFile(
        string $file,
        string $moduleName,
    ): array {
        $read = $this->readFile($file, $moduleName);

        if ($read['error'] !== null) {
            $this->diagnostics[] = ['file' => $file, 'error' => $read['error']];
        }

        return $read['entries'];
    }

    /**
     * Reads one config file without recording anything: its keys, the prefixes below which the keys
     * cannot be listed, and the error to report when the file is not static.
     *
     * @return array{entries: list<ConfigKeyEntry>, openPrefixes: list<string>, error: ?string}
     */
    private function readFile(
        string $file,
        string $moduleName,
    ): array {
        $code = file_get_contents($file, context: StreamContext::silent());
        if ($code === false) {
            return $this->openFile($file);
        }

        try {
            $stmts = $this->parser->parse($code);
        } catch (Error $e) {
            return $this->openFile($file, $e->getMessage());
        }

        $prefix = basename($file, '.php');

        $mayReturnEarlier = false;

        foreach ($stmts ?? [] as $stmt) {
            if (!$stmt instanceof Return_) {
                $mayReturnEarlier = $mayReturnEarlier
                    || !$this->isHarmlessBeforeReturn($stmt);

                continue;
            }

            $expr = $stmt->expr;

            if (!$expr instanceof Array_) {
                return $this->openFile($file, 'Dynamic config: return value is not a static array');
            }

            return [
                'entries' => $this->flattenArray($expr, $prefix, $file, $moduleName),
                'openPrefixes' => $mayReturnEarlier
                    ? [$prefix]
                    : $this->openSections($expr, $prefix),
                'error' => null,
            ];
        }

        return $this->openFile($file);
    }

    /**
     * Whether a statement in front of the first top-level return cannot make the file return something
     * else. Anything not listed here, such as an `if`, a `switch`, a `try` or a loop, might.
     */
    private function isHarmlessBeforeReturn(
        Stmt $stmt,
    ): bool {
        return $stmt instanceof Declare_
            || $stmt instanceof Use_
            || $stmt instanceof GroupUse
            || $stmt instanceof Expression
            || $stmt instanceof Nop;
    }

    /**
     * The result for a file whose keys cannot be listed at all.
     *
     * @return array{entries: list<ConfigKeyEntry>, openPrefixes: list<string>, error: ?string}
     */
    private function openFile(
        string $file,
        ?string $error = null,
    ): array {
        return ['entries' => [], 'openPrefixes' => [basename($file, '.php')], 'error' => $error];
    }

    /**
     * The prefixes of the array at $prefix and of the arrays inside it that have an item whose key
     * cannot be read from the file.
     *
     * @return list<string>
     */
    private function openSections(
        Array_ $array,
        string $prefix,
    ): array {
        $open = [];

        foreach ($array->items as $item) {
            $key = $this->literalKey($item->key);

            if (
                $item->unpack
                || $key === null
            ) {
                $open[] = $prefix;

                continue;
            }

            if ($item->value instanceof Array_) {
                $open = [...$open, ...$this->openSections($item->value, $prefix . '.' . $key)];
            }
        }

        return array_values(array_unique($open));
    }

    private function literalKey(
        ?Expr $key,
    ): ?string {
        return match (true) {
            $key instanceof String_ => $key->value,
            $key instanceof Int_ => (string) $key->value,
            default => null,
        };
    }

    /** @return list<ConfigKeyEntry> */
    private function flattenArray(
        Array_ $array,
        string $prefix,
        string $file,
        string $moduleName,
    ): array {
        $entries = [];

        foreach ($array->items as $item) {
            if (!$item instanceof ArrayItem) {
                continue;
            }

            $keyStr = $this->literalKey($item->key);
            if ($keyStr === null) {
                continue;
            }

            $fullKey = $prefix . '.' . $keyStr;
            $valueNode = $item->value;

            if ($valueNode instanceof String_) {
                $entries[] = new ConfigKeyEntry(
                    key: $fullKey,
                    type: 'string',
                    defaultValue: $valueNode->value,
                    module: $moduleName,
                    file: $file,
                    line: $valueNode->getLine(),
                );
            } elseif ($valueNode instanceof Int_) {
                $entries[] = new ConfigKeyEntry(
                    key: $fullKey,
                    type: 'int',
                    defaultValue: $valueNode->value,
                    module: $moduleName,
                    file: $file,
                    line: $valueNode->getLine(),
                );
            } elseif ($valueNode instanceof Float_) {
                $entries[] = new ConfigKeyEntry(
                    key: $fullKey,
                    type: 'float',
                    defaultValue: $valueNode->value,
                    module: $moduleName,
                    file: $file,
                    line: $valueNode->getLine(),
                );
            } elseif ($valueNode instanceof ConstFetch) {
                $name = strtolower($valueNode->name->toString());
                if ($name === 'true') {
                    $entries[] = new ConfigKeyEntry(
                        key: $fullKey,
                        type: 'bool',
                        defaultValue: true,
                        module: $moduleName,
                        file: $file,
                        line: $valueNode->getLine(),
                    );
                } elseif ($name === 'false') {
                    $entries[] = new ConfigKeyEntry(
                        key: $fullKey,
                        type: 'bool',
                        defaultValue: false,
                        module: $moduleName,
                        file: $file,
                        line: $valueNode->getLine(),
                    );
                } elseif ($name === 'null') {
                    $entries[] = new ConfigKeyEntry(
                        key: $fullKey,
                        type: 'null',
                        defaultValue: null,
                        module: $moduleName,
                        file: $file,
                        line: $valueNode->getLine(),
                    );
                } else {
                    $entries[] = new ConfigKeyEntry(
                        key: $fullKey,
                        type: 'dynamic',
                        defaultValue: null,
                        module: $moduleName,
                        file: $file,
                        line: $valueNode->getLine(),
                    );
                }
            } elseif ($valueNode instanceof Array_) {
                // The value is not recorded, as for `dynamic`: readers print the default with
                // var_export(), and an array would spread over several lines.
                $entries[] = new ConfigKeyEntry(
                    key: $fullKey,
                    type: 'array',
                    defaultValue: null,
                    module: $moduleName,
                    file: $file,
                    line: $valueNode->getLine(),
                );
                $entries = [...$entries, ...$this->flattenArray($valueNode, $fullKey, $file, $moduleName)];
            } else {
                $entries[] = new ConfigKeyEntry(
                    key: $fullKey,
                    type: 'dynamic',
                    defaultValue: null,
                    module: $moduleName,
                    file: $file,
                    line: $valueNode->getLine(),
                );
            }
        }

        return $entries;
    }
}
