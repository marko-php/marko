<?php

declare(strict_types=1);

use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleManifest;

/**
 * Creates a temp module directory with composer.json and returns the path.
 *
 * @param array<string, string> $require
 */
function createTempModuleDir(
    array $require,
): string {
    $tmpDir = sys_get_temp_dir() . '/marko-test-manifest-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/composer.json', json_encode([
        'name' => 'vendor/test-module',
        'require' => $require,
    ]));

    return $tmpDir;
}

function removeTempModuleDir(
    string $tmpDir,
): void {
    array_map('unlink', glob($tmpDir . '/*'));
    rmdir($tmpDir);
}

function parseModuleRequire(
    array $require,
): ModuleManifest {
    $tmpDir = createTempModuleDir($require);
    $manifest = (new ManifestParser())->parse($tmpDir);
    removeTempModuleDir($tmpDir);

    return $manifest;
}

/**
 * Parses a module whose module.php holds the given body, and returns the exception it throws.
 *
 * @return array{exception: ?ModuleException, path: string}
 */
function parseModulePhpBody(
    string $body,
): array {
    $tmpDir = createTempModuleDir([]);
    file_put_contents($tmpDir . '/module.php', $body);

    try {
        (new ManifestParser())->parse($tmpDir);
        $exception = null;
    } catch (ModuleException $e) {
        $exception = $e;
    } finally {
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);
    }

    return ['exception' => $exception, 'path' => $tmpDir . '/module.php'];
}

describe('ManifestParser unknown module.php keys', function (): void {
    it(
        'throws when module.php contains an unknown key and names the key and the module.php path in the message',
        function (): void {
            ['exception' => $exception, 'path' => $path] = parseModulePhpBody("<?php return ['widgets' => []];");

            expect($exception)->toBeInstanceOf(ModuleException::class)
                ->and($exception->getMessage())->toContain("'widgets'")
                ->and($exception->getMessage())->toContain($path);
        },
    );

    it('lists fallbacks among the valid keys and suggests it for a misspelled key', function (): void {
        ['exception' => $exception] = parseModulePhpBody("<?php return ['widgets' => []];");
        ['exception' => $misspelled] = parseModulePhpBody("<?php return ['fallback' => []];");

        expect($exception->getSuggestion())->toContain(
            'enabled, sequence, bindings, fallbacks, singletons, boot, globalMiddleware, discovery, shutdown, arguments',
        )
            ->and($misspelled->getMessage())->toContain("did you mean 'fallbacks'?");
    });

    it('suggests the closest valid key in the message for a misspelled key', function (): void {
        ['exception' => $exception] = parseModulePhpBody("<?php return ['binding' => []];");
        ['exception' => $unrelated] = parseModulePhpBody("<?php return ['widgets' => []];");

        expect($exception->getMessage())->toContain("did you mean 'bindings'?")
            ->and($unrelated->getMessage())->not->toContain('did you mean');
    });

    it(
        'points to bindings and the Preference attribute when module.php contains a preferences key',
        function (): void {
            ['exception' => $exception] = parseModulePhpBody("<?php return ['preferences' => []];");

            expect($exception->getMessage())->toContain("'preferences'")
                ->and($exception->getMessage())->toContain('bindings')
                ->and($exception->getMessage())->toContain('#[Preference(replaces: ...)]');
        },
    );

    it('throws a ModuleException when module.php contains an entry without a key', function (): void {
        ['exception' => $exception, 'path' => $path] = parseModulePhpBody('<?php return [stdClass::class];');

        expect($exception)->toBeInstanceOf(ModuleException::class)
            ->and($exception->getMessage())->toContain($path)
            ->and($exception->getMessage())->toContain('without a key');
    });

    it('accepts a module.php that uses every known key', function (): void {
        $tmpDir = createTempModuleDir([]);
        file_put_contents($tmpDir . '/module.php', <<<'PHP'
            <?php return [
                'enabled' => true,
                'sequence' => ['after' => ['acme/core']],
                'bindings' => [],
                'fallbacks' => [],
                'singletons' => [],
                'boot' => fn (): null => null,
                'globalMiddleware' => [],
                'discovery' => [],
                'shutdown' => fn (): null => null,
                'arguments' => [],
            ];
            PHP);

        $manifest = (new ManifestParser())->parse($tmpDir);
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);

        expect($manifest->enabled)->toBeTrue()
            ->and($manifest->after)->toBe(['acme/core']);
    });
});

describe('ManifestParser fallbacks', function (): void {
    it('reads fallbacks from module.php', function (): void {
        $tmpDir = createTempModuleDir([]);
        file_put_contents(
            $tmpDir . '/module.php',
            "<?php return ['fallbacks' => ['A' => 'B', 'C' => fn (): string => 'd']];",
        );

        $manifest = (new ManifestParser())->parse($tmpDir);
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);

        expect($manifest->fallbacks['A'])->toBe('B')
            ->and($manifest->fallbacks['C'])->toBeInstanceOf(Closure::class);
    });

    it('has no fallbacks when module.php does not declare any', function (): void {
        $tmpDir = createTempModuleDir([]);
        file_put_contents($tmpDir . '/module.php', "<?php return ['bindings' => []];");

        $manifest = (new ManifestParser())->parse($tmpDir);
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);

        expect($manifest->fallbacks)->toBeEmpty();
    });
});

describe('ManifestParser', function (): void {
    it('does not drop a phpunit/phpunit requirement', function (): void {
        $manifest = parseModuleRequire(['phpunit/phpunit' => '^11.0']);

        expect($manifest->require)->toHaveKey('phpunit/phpunit');
    });

    it('does not drop a phpstan/phpstan requirement', function (): void {
        $manifest = parseModuleRequire(['phpstan/phpstan' => '^2.0']);

        expect($manifest->require)->toHaveKey('phpstan/phpstan');
    });

    it('drops the exact php platform requirement', function (): void {
        $manifest = parseModuleRequire(['php' => '>=8.5']);

        expect($manifest->require)->not->toHaveKey('php');
    });

    it('drops the php-64bit platform requirement', function (): void {
        $manifest = parseModuleRequire(['php-64bit' => '>=8.5']);

        expect($manifest->require)->not->toHaveKey('php-64bit');
    });

    it('drops ext-* requirements', function (): void {
        $manifest = parseModuleRequire(['ext-json' => '*', 'ext-mbstring' => '*']);

        expect($manifest->require)->not->toHaveKey('ext-json')
            ->and($manifest->require)->not->toHaveKey('ext-mbstring');
    });

    it('drops lib-* requirements', function (): void {
        $manifest = parseModuleRequire(['lib-curl' => '*', 'lib-openssl' => '*']);

        expect($manifest->require)->not->toHaveKey('lib-curl')
            ->and($manifest->require)->not->toHaveKey('lib-openssl');
    });

    it('keeps marko/* module requirements', function (): void {
        $manifest = parseModuleRequire([
            'php' => '>=8.5',
            'ext-json' => '*',
            'lib-curl' => '*',
            'marko/core' => '^1.0',
            'marko/routing' => '^1.0',
            'psr/log' => '^3.0',
        ]);

        expect($manifest->require)->toHaveKey('marko/core')
            ->and($manifest->require)->toHaveKey('marko/routing')
            ->and($manifest->require)->toHaveKey('psr/log')
            ->and($manifest->require)->not->toHaveKey('php')
            ->and($manifest->require)->not->toHaveKey('ext-json')
            ->and($manifest->require)->not->toHaveKey('lib-curl');
    });
});

it(
    'names the stream reason and keeps the StreamException as previous when the manifest file cannot be read',
    function (): void {
        $dir = sys_get_temp_dir() . '/marko-manifest-unreadable-' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $composerPath = $dir . '/composer.json';
        file_put_contents($composerPath, '{"name": "vendor/test-module"}');
        chmod($composerPath, 0000);
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;

            return true;
        });

        try {
            (new ManifestParser())->parse($dir);
            $caught = null;
        } catch (ModuleException $e) {
            $caught = $e;
        } finally {
            restore_error_handler();
            chmod($composerPath, 0644);
            unlink($composerPath);
            rmdir($dir);
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain('Permission denied')
            ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class)
            ->and($errors)->toBeEmpty();
    },
)->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');
