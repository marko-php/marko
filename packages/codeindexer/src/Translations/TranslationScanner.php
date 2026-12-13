<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Translations;

use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\TranslationEntry;
use Marko\Core\Support\StreamContext;
use PhpParser\Error;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

class TranslationScanner
{
    private Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    /**
     * Every key of the module's `lang/` folder twice: plain, and under the
     * module's short name (`blog::posts.title`).
     *
     * @return list<TranslationEntry>
     */
    public function scan(
        ModuleInfo $module,
    ): array {
        $plain = $this->scanDirectory($module->path . '/lang', $module->name);

        return [
            ...$plain,
            ...array_map(
                fn (TranslationEntry $entry): TranslationEntry => new TranslationEntry(
                    key: $entry->key,
                    group: $entry->group,
                    locale: $entry->locale,
                    namespace: $module->shortName(),
                    file: $entry->file,
                    line: $entry->line,
                    module: $entry->module,
                ),
                $plain,
            ),
        ];
    }

    /**
     * The entries of a `lang/` folder (`{locale}/{group}.php`), without a namespace.
     *
     * @return list<TranslationEntry>
     */
    public function scanDirectory(
        string $langDir,
        string $moduleName,
    ): array {
        if (!is_dir($langDir)) {
            return [];
        }

        $entries = [];
        foreach (glob($langDir . '/*', GLOB_ONLYDIR) ?: [] as $localeDir) {
            $locale = basename($localeDir);
            foreach (glob($localeDir . '/*.php') ?: [] as $file) {
                $group = basename($file, '.php');
                $entries = [...$entries, ...$this->scanFile($file, $group, $locale, $moduleName)];
            }
        }

        return $entries;
    }

    /** @return list<TranslationEntry> */
    private function scanFile(
        string $file,
        string $group,
        string $locale,
        string $moduleName,
    ): array {
        $code = file_get_contents($file, context: StreamContext::silent());
        if ($code === false) {
            return [];
        }

        try {
            $stmts = $this->parser->parse($code);
        } catch (Error) {
            return [];
        }

        if ($stmts === null) {
            return [];
        }

        foreach ($stmts as $stmt) {
            if (!$stmt instanceof Return_) {
                continue;
            }

            if (!$stmt->expr instanceof Array_) {
                return [];
            }

            return $this->flattenArray($stmt->expr, '', $group, $locale, $moduleName, $file);
        }

        return [];
    }

    /** @return list<TranslationEntry> */
    private function flattenArray(
        Array_ $array,
        string $prefix,
        string $group,
        string $locale,
        string $moduleName,
        string $file,
    ): array {
        $entries = [];
        $nextIndex = 0;
        $indexKnown = true;

        foreach ($array->items as $item) {
            if (!$item instanceof ArrayItem) {
                continue;
            }

            $keyNode = $item->key;

            if ($item->unpack) {
                $indexKnown = false;

                continue;
            }

            if ($keyNode === null) {
                if (!$indexKnown) {
                    continue;
                }

                $keyStr = (string) $nextIndex++;
            } elseif ($keyNode instanceof Int_) {
                $keyStr = (string) $keyNode->value;
                $nextIndex = max($nextIndex, $keyNode->value + 1);
            } elseif ($keyNode instanceof String_) {
                // The translator splits keys on dots, so it never finds this one.
                if (str_contains($keyNode->value, '.')) {
                    continue;
                }

                $keyStr = $keyNode->value;

                // PHP stores a decimal string such as '5' as the integer 5.
                if ((string) (int) $keyStr === $keyStr) {
                    $nextIndex = max($nextIndex, (int) $keyStr + 1);
                }
            } else {
                $indexKnown = false;

                continue;
            }

            $fullKey = $prefix === '' ? $keyStr : $prefix . '.' . $keyStr;

            if ($item->value instanceof Array_) {
                $entries = [...$entries, ...$this->flattenArray(
                    $item->value,
                    $fullKey,
                    $group,
                    $locale,
                    $moduleName,
                    $file,
                )];
            } else {
                $entries[] = new TranslationEntry(
                    key: $group . '.' . $fullKey,
                    group: $group,
                    locale: $locale,
                    namespace: null,
                    file: $file,
                    line: $item->getStartLine(),
                    module: $moduleName,
                );
            }
        }

        return $entries;
    }
}
