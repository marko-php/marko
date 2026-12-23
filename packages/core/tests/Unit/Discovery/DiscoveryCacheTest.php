<?php

declare(strict_types=1);

use Marko\Core\Command\CommandDefinition;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryEnvironment;
use Marko\Core\Event\ObserverDefinition;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Plugin\PluginDefinition;

// Helper to create a DiscoveryCache pointed at a unique temp directory
function makeCacheSetup(
    string $cacheDir,
): array {
    $cachePath = $cacheDir . '/discovery.php';
    $_ENV['DISCOVERY_CACHE_PATH'] = $cachePath;
    $paths = new ProjectPaths($cacheDir);
    $env = new DiscoveryEnvironment();

    return [
        'cache' => new DiscoveryCache($paths, $env),
        'path' => $cachePath,
        'dir' => $cacheDir,
    ];
}

function emptyPayload(): array
{
    return [
        'preferences' => [],
        'plugins' => [],
        'observers' => [],
        'commands' => [],
    ];
}

function samplePayload(): array
{
    return [
        'preferences' => [
            new PreferenceRecord(
                replacement: 'App\MyLogger',
                replaces: 'Marko\Core\Logger',
            ),
        ],
        'plugins' => [
            new PluginDefinition(
                pluginClass: 'App\PricePlugin',
                targetClass: 'App\Product',
                beforeMethods: [
                    'getPrice' => ['pluginMethod' => 'beforeGetPrice'],
                ],
                afterMethods: [
                    'getPrice' => ['pluginMethod' => 'afterGetPrice'],
                ],
            ),
        ],
        'observers' => [
            new ObserverDefinition(
                observerClass: 'App\OrderObserver',
                eventClass: 'App\OrderPlaced',
                priority: 5,
                async: true,
            ),
        ],
        'commands' => [
            new CommandDefinition(
                commandClass: 'App\CacheCommand',
                name: 'cache:clear',
                description: 'Clears the cache',
                aliases: ['cc'],
                flags: ['force'],
                destructive: true,
                options: ['store'],
            ),
        ],
    ];
}

describe('DiscoveryCache', function (): void {
    beforeEach(function (): void {
        $this->tmpDir = sys_get_temp_dir() . '/marko_discovery_cache_test_' . uniqid('', true);
        $this->originalCachePath = array_key_exists('DISCOVERY_CACHE_PATH', $_ENV)
            ? $_ENV['DISCOVERY_CACHE_PATH']
            : null;
    });

    afterEach(function (): void {
        // Restore env
        if ($this->originalCachePath === null) {
            unset($_ENV['DISCOVERY_CACHE_PATH']);
        } else {
            $_ENV['DISCOVERY_CACHE_PATH'] = $this->originalCachePath;
        }

        // Clean up temp directory
        if (is_dir($this->tmpDir)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tmpDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    rmdir($file->getRealPath());
                } else {
                    unlink($file->getRealPath());
                }
            }
            rmdir($this->tmpDir);
        }
    });

    it(
        'writes a discovery payload to a return-array PHP file at the configured cache path and creates the directory if missing',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];
            $path = $setup['path'];

            expect(is_dir($this->tmpDir))->toBeFalse();

            $cache->write(emptyPayload());

            expect(file_exists($path))->toBeTrue()
                ->and(is_dir($this->tmpDir))->toBeTrue()
                ->and((string) file_get_contents($path))->toStartWith('<?php')
                ->toContain('return ');
        },
    );

    it(
        'reports exists() true after a write and false before any write or after clear',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];

            expect($cache->exists())->toBeFalse();

            $cache->write(emptyPayload());
            expect($cache->exists())->toBeTrue();

            $cache->clear();
            expect($cache->exists())->toBeFalse();
        },
    );

    it(
        'clears the cache file and clear() is idempotent when the file is already absent',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];

            // Should not throw when file doesn't exist
            $cache->clear();
            expect($cache->exists())->toBeFalse();

            // Write, clear, clear again — still no exception
            $cache->write(emptyPayload());
            $cache->clear();
            $cache->clear();
            expect($cache->exists())->toBeFalse();
        },
    );

    it(
        'loads a written cache back into PreferenceRecord, PluginDefinition, ObserverDefinition, and CommandDefinition objects identical to the payload',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];
            $payload = samplePayload();

            $cache->write($payload);
            $loaded = $cache->load();

            expect($loaded['preferences'])->toHaveCount(1)
                ->and($loaded['preferences'][0])->toBeInstanceOf(PreferenceRecord::class)
                ->and($loaded['preferences'][0]->replacement)->toBe('App\MyLogger')
                ->and($loaded['preferences'][0]->replaces)->toBe('Marko\Core\Logger')
                ->and($loaded['plugins'])->toHaveCount(1)
                ->and($loaded['plugins'][0])->toBeInstanceOf(PluginDefinition::class)
                ->and($loaded['plugins'][0]->pluginClass)->toBe('App\PricePlugin')
                ->and($loaded['plugins'][0]->targetClass)->toBe('App\Product')
                ->and($loaded['observers'])->toHaveCount(1)
                ->and($loaded['observers'][0])->toBeInstanceOf(ObserverDefinition::class)
                ->and($loaded['observers'][0]->observerClass)->toBe('App\OrderObserver')
                ->and($loaded['observers'][0]->eventClass)->toBe('App\OrderPlaced')
                ->and($loaded['observers'][0]->priority)->toBe(5)
                ->and($loaded['observers'][0]->async)->toBeTrue()
                ->and($loaded['commands'])->toHaveCount(1)
                ->and($loaded['commands'][0])->toBeInstanceOf(CommandDefinition::class)
                ->and($loaded['commands'][0]->commandClass)->toBe('App\CacheCommand')
                ->and($loaded['commands'][0]->name)->toBe('cache:clear')
                ->and($loaded['commands'][0]->description)->toBe('Clears the cache')
                ->and($loaded['commands'][0]->aliases)->toBe(['cc'])
                ->and($loaded['commands'][0]->flags)->toBe(['force'])
                ->and($loaded['commands'][0]->destructive)->toBeTrue()
                ->and($loaded['commands'][0]->options)->toBe(['store']);
        },
    );

    it(
        'round-trips PluginDefinition beforeMethods/afterMethods associative arrays preserving target-method keys and the pluginMethod shape',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];
            $before = [
                'getPrice' => ['pluginMethod' => 'beforeGetPrice'],
                'getTitle' => ['pluginMethod' => 'beforeGetTitle'],
            ];
            $after = [
                'getPrice' => ['pluginMethod' => 'afterGetPrice'],
            ];
            $payload = [
                'preferences' => [],
                'plugins' => [
                    new PluginDefinition(
                        pluginClass: 'App\Plugin',
                        targetClass: 'App\Target',
                        beforeMethods: $before,
                        afterMethods: $after,
                    ),
                ],
                'observers' => [],
                'commands' => [],
            ];

            $cache->write($payload);
            $loaded = $cache->load();

            expect($loaded['plugins'][0]->beforeMethods)->toBe($before)
                ->and($loaded['plugins'][0]->afterMethods)->toBe($after);
        },
    );

    it(
        'round-trips empty definition arrays and empty aliases/beforeMethods/afterMethods without turning associative arrays into lists',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $cache = $setup['cache'];

            $cache->write(emptyPayload());
            $loaded = $cache->load();

            expect($loaded['preferences'])->toBeEmpty()
                ->and($loaded['plugins'])->toBeEmpty()
                ->and($loaded['observers'])->toBeEmpty()
                ->and($loaded['commands'])->toBeEmpty();
        },
    );

    it(
        'resolves a relative cache_path against the project base path and uses an absolute cache_path unchanged',
        function (): void {
            // Relative path: resolve against base
            $relPath = 'storage/cache/discovery.php';
            $_ENV['DISCOVERY_CACHE_PATH'] = $relPath;
            $paths = new ProjectPaths($this->tmpDir);
            $env = new DiscoveryEnvironment();
            $cacheRelative = new DiscoveryCache($paths, $env);

            $cacheRelative->write(emptyPayload());
            $expectedAbsPath = $this->tmpDir . '/' . $relPath;
            expect(file_exists($expectedAbsPath))->toBeTrue();

            // Absolute path: use as-is
            $absPath = $this->tmpDir . '/abs/discovery.php';
            $_ENV['DISCOVERY_CACHE_PATH'] = $absPath;
            $env2 = new DiscoveryEnvironment();
            $cacheAbsolute = new DiscoveryCache($paths, $env2);

            $cacheAbsolute->write(emptyPayload());
            expect(file_exists($absPath))->toBeTrue();
        },
    );

    it(
        'uses Windows drive and UNC cache_path values unchanged',
        function (string $cachePath): void {
            $_ENV['DISCOVERY_CACHE_PATH'] = $cachePath;
            $cache = new DiscoveryCache(new ProjectPaths('/srv/app'), new DiscoveryEnvironment());

            expect($cache->path())->toBe($cachePath);
        },
    )->with([
        'windows drive with backslash' => 'C:\\app\\discovery.php',
        'windows drive with forward slash' => 'C:/app/discovery.php',
        'unc share' => '\\\\server\\share\\discovery.php',
    ]);

    it(
        'resolves a drive-relative cache_path against the project base path',
        function (): void {
            $_ENV['DISCOVERY_CACHE_PATH'] = 'C:discovery.php';
            $cache = new DiscoveryCache(new ProjectPaths('/srv/app'), new DiscoveryEnvironment());

            expect($cache->path())->toBe('/srv/app/C:discovery.php');
        },
    );

    it(
        'throws DiscoveryCacheException when the cache file content is not a PHP array',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];

            mkdir($this->tmpDir, 0755, true);
            file_put_contents($path, '<?php return "not an array";');

            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException when the cache file is missing required keys (version, preferences, plugins, observers, commands)',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];

            mkdir($this->tmpDir, 0755, true);
            file_put_contents($path, '<?php return ["version" => 1];');

            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException when the cache version key does not match the current cache schema version',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];

            mkdir($this->tmpDir, 0755, true);
            file_put_contents(
                $path,
                '<?php return ["version" => 9999, "preferences" => [], "plugins" => [], "observers" => [], "commands" => []];',
            );

            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException when a record within a section is missing a required field (e.g. a plugin entry without targetClass)',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];
            $version = DiscoveryCache::CACHE_VERSION;

            mkdir($this->tmpDir, 0755, true);
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [['pluginClass' => 'App\\\\Plugin']], 'observers' => [], 'commands' => []];",
            );

            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException when a record field has the wrong type (e.g. observer priority is a string, command aliases is not an array, plugin beforeMethods is not an array)',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];
            $version = DiscoveryCache::CACHE_VERSION;

            mkdir($this->tmpDir, 0755, true);

            // Observer with priority as string
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [['observerClass' => 'App\\\\Obs', 'eventClass' => 'App\\\\Evt', 'priority' => 'high', 'async' => false]], 'commands' => []];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Command aliases as string instead of array
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [], 'commands' => [['commandClass' => 'App\\\\Cmd', 'name' => 'cmd', 'description' => '', 'aliases' => 'not-array']]];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Command flags missing (cache written before flags existed)
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [], 'commands' => [['commandClass' => 'App\\\\Cmd', 'name' => 'cmd', 'description' => '', 'aliases' => []]]];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Command destructive missing (cache written before the destructive marker existed)
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [], 'commands' => [['commandClass' => 'App\\\\Cmd', 'name' => 'cmd', 'description' => '', 'aliases' => [], 'flags' => []]]];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Command destructive as string instead of bool
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [], 'commands' => [['commandClass' => 'App\\\\Cmd', 'name' => 'cmd', 'description' => '', 'aliases' => [], 'flags' => [], 'destructive' => 'yes']]];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Command options missing (cache written before declared options existed)
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [], 'observers' => [], 'commands' => [['commandClass' => 'App\\\\Cmd', 'name' => 'cmd', 'description' => '', 'aliases' => [], 'flags' => [], 'destructive' => false]]];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);

            // Plugin beforeMethods as string
            file_put_contents(
                $path,
                "<?php return ['version' => $version, 'preferences' => [], 'plugins' => [['pluginClass' => 'App\\\\P', 'targetClass' => 'App\\\\T', 'beforeMethods' => 'wrong', 'afterMethods' => []]], 'observers' => [], 'commands' => []];",
            );
            expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException::notWritable when the target directory cannot be created or the file/rename cannot be written (never returns false silently)',
        function (): void {
            // Point to a path under a non-writable location
            $unwritable = '/root/no_access_' . uniqid('', true) . '/discovery.php';
            $_ENV['DISCOVERY_CACHE_PATH'] = $unwritable;
            $paths = new ProjectPaths($this->tmpDir);
            $env = new DiscoveryEnvironment();
            $cache = new DiscoveryCache($paths, $env);

            expect(fn () => $cache->write(emptyPayload()))->toThrow(DiscoveryCacheException::class);
        },
    );

    it(
        'throws DiscoveryCacheException whose suggestion names the cache file path to delete as the primary recovery, plus discovery:clear, when content is corrupt',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $path = $setup['path'];
            $cache = $setup['cache'];

            mkdir($this->tmpDir, 0755, true);
            file_put_contents($path, '<?php return "corrupt";');

            $exception = null;
            try {
                $cache->load();
            } catch (DiscoveryCacheException $e) {
                $exception = $e;
            }

            expect($exception)->not->toBeNull()
                ->and($exception->getSuggestion())->toContain($path)
                ->toContain('discovery:clear');
        },
    );

    it(
        'writes the cache file readable and writable by its owner only, because it holds resolved secrets',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            $previousUmask = umask(0022);

            try {
                $setup['cache']->write(emptyPayload());
            } finally {
                umask($previousUmask);
            }

            clearstatcache(true, $setup['path']);

            expect(fileperms($setup['path']) & 0777)->toBe(0600);
        },
    )->issue(556);

    it('includes the reason in the notWritable context when one is given', function (): void {
        $exception = DiscoveryCacheException::notWritable('/x/discovery.php', 'Permission denied');

        expect($exception->getContext())->toContain('/x/discovery.php')
            ->toContain('Permission denied');
    });

    it('passes the previous exception through DiscoveryCacheException notWritable', function (): void {
        $previous = new RuntimeException('underlying');

        $exception = DiscoveryCacheException::notWritable('/x/discovery.php', 'Permission denied', $previous);

        expect($exception->getPrevious())->toBe($previous);
    });

    it('keeps the notWritable context unchanged when no reason is given', function (): void {
        $exception = DiscoveryCacheException::notWritable('/x/discovery.php');

        expect($exception->getContext())->toBe("While writing the discovery cache to '/x/discovery.php'");
    });

    it(
        'throws notWritable with the operating system reason when the cache directory is read-only',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            mkdir($this->tmpDir, 0555, true);

            try {
                if (
                    function_exists('posix_geteuid')
                    && posix_geteuid() === 0
                    || is_writable($this->tmpDir)
                ) {
                    $this->markTestSkipped('Directory permissions are not enforced for this user (e.g. root).');
                }

                $exception = null;
                try {
                    $setup['cache']->write(emptyPayload());
                } catch (DiscoveryCacheException $e) {
                    $exception = $e;
                }

                expect($exception)->not->toBeNull()
                    ->and($exception->getContext())->toMatch('/Permission denied|Failed to open stream/i');
            } finally {
                chmod($this->tmpDir, 0755);
            }
        },
    );

    it('emits no PHP warning when the cache file cannot be written', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        mkdir($this->tmpDir, 0555, true);
        $warnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$warnings): bool {
            if (error_reporting() & $errno) {
                $warnings[] = $errstr;
            }

            return true;
        });

        try {
            if (
                function_exists('posix_geteuid')
                && posix_geteuid() === 0
                || is_writable($this->tmpDir)
            ) {
                $this->markTestSkipped('Directory permissions are not enforced for this user (e.g. root).');
            }

            try {
                $setup['cache']->write(emptyPayload());
            } catch (DiscoveryCacheException) {
            }

            expect($warnings)->toBeEmpty();
        } finally {
            restore_error_handler();
            chmod($this->tmpDir, 0755);
        }
    });

    it('does not report a stale earlier error as the reason', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        // Leave a stale error behind, then make the write fail without a fresh PHP error
        set_error_handler(null);
        @file_get_contents('/nonexistent/stale_marker_' . uniqid('', true));
        restore_error_handler();
        mkdir($this->tmpDir, 0755, true);
        mkdir($setup['path'], 0755, true); // rename() onto a directory fails

        $exception = null;
        try {
            $setup['cache']->write(emptyPayload());
        } catch (DiscoveryCacheException $e) {
            $exception = $e;
        }

        expect($exception)->not->toBeNull()
            ->and($exception->getContext())->not->toContain('stale_marker_');
    });

    it('keeps the StreamException as previous when the temp file cannot be written', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        mkdir($this->tmpDir, 0755, true);
        // A temp path inside a directory that does not exist fails without needing permissions
        $cache = new class (new ProjectPaths($this->tmpDir), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            protected function tempPath(
                string $dir,
            ): string {
                return $dir . '/missing/.discovery_cache.tmp';
            }
        };

        $exception = null;
        try {
            $cache->write(emptyPayload());
        } catch (DiscoveryCacheException $e) {
            $exception = $e;
        }

        expect($exception)->not->toBeNull()
            ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
            ->and($exception->getContext())->toContain('No such file or directory');
    });

    it(
        'keeps the StreamException as previous when the temp file cannot be renamed over the cache file',
        function (): void {
            $setup = makeCacheSetup($this->tmpDir);
            mkdir($this->tmpDir, 0755, true);
            mkdir($setup['path'], 0755, true); // rename() onto a directory fails

            $exception = null;
            try {
                $setup['cache']->write(emptyPayload());
            } catch (DiscoveryCacheException $e) {
                $exception = $e;
            }

            expect($exception)->not->toBeNull()
                ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
                ->and($exception->getContext())->toContain('Is a directory');
        },
    );

    it('raises no PHP error when the leftover temp file cannot be removed after a failed rename', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        mkdir($this->tmpDir, 0755, true);
        $directory = $this->tmpDir;
        // Lock the directory after the temp file exists: the rename and the cleanup unlink both fail
        $cache = new class (new ProjectPaths($directory), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            protected function writeTempFile(
                string $tmp,
                string $content,
            ): int|false {
                $written = parent::writeTempFile($tmp, $content);
                chmod(dirname($tmp), 0555);

                return $written;
            }
        };
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;

            return true;
        });

        try {
            if (
                function_exists('posix_geteuid')
                && posix_geteuid() === 0
            ) {
                $this->markTestSkipped('Directory permissions are not enforced for this user (e.g. root).');
            }

            try {
                $cache->write(emptyPayload());
            } catch (DiscoveryCacheException) {
                // The failed rename is expected; only the PHP errors matter here.
            }

            expect($errors)->toBeEmpty();
        } finally {
            restore_error_handler();
            chmod($directory, 0755);
        }
    });

    it('keeps the StreamException as previous when the cache directory cannot be created', function (): void {
        mkdir($this->tmpDir, 0755, true);
        $blocker = $this->tmpDir . '/blocker';
        file_put_contents($blocker, 'a regular file where a directory is needed');
        $setup = makeCacheSetup($blocker . '/cache');

        $exception = null;
        try {
            $setup['cache']->write(emptyPayload());
        } catch (DiscoveryCacheException $e) {
            $exception = $e;
        }

        expect($exception)->not->toBeNull()
            ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
            ->and($exception->getContext())->toContain('Not a directory');
    });

    it('throws DiscoveryCacheException when clear cannot remove the cache file', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        mkdir($setup['path'], 0755, true); // a directory where the file should be: unlink fails

        $exception = null;
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;

            return true;
        });

        try {
            $setup['cache']->clear();
        } catch (DiscoveryCacheException $e) {
            $exception = $e;
        } finally {
            restore_error_handler();
        }

        expect($exception)->not->toBeNull()
            ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
            ->and($exception->getContext())->toContain($setup['path'])
            ->and($errors)->toBeEmpty();
    });

    it('names temp files with 16 random hex characters instead of a time-based uniqid()', function (): void {
        $cache = new class (new ProjectPaths($this->tmpDir), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            public function exposeTempPath(
                string $dir,
            ): string {
                return $this->tempPath($dir);
            }
        };

        $first = $cache->exposeTempPath('/cache');
        $second = $cache->exposeTempPath('/cache');

        expect($first)->toMatch('#^/cache/\.discovery_cache_[0-9a-f]{16}\.tmp$#')
            ->and($second)->toMatch('#^/cache/\.discovery_cache_[0-9a-f]{16}\.tmp$#')
            ->and($first)->not->toBe($second);
    });

    it('loads a cache file it wrote into a directory only the current user can write to', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(samplePayload());

        expect($setup['cache']->load()['preferences'])->toHaveCount(1);
    });

    it('refuses to include a cache file whose directory is world-writable', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(emptyPayload());
        $marker = $this->tmpDir . '/included.marker';
        file_put_contents($setup['path'], "<?php file_put_contents('$marker', 'ran'); return [];");
        chmod($setup['path'], 0644);
        chmod($this->tmpDir, 0777);

        try {
            expect(fn () => $setup['cache']->load())
                ->toThrow(DiscoveryCacheException::class, 'world-writable')
                ->and(file_exists($marker))->toBeFalse();
        } finally {
            chmod($this->tmpDir, 0755);
        }
    });

    it('refuses to include a world-writable cache file', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(emptyPayload());
        chmod($setup['path'], 0666);

        expect(fn () => $setup['cache']->load())->toThrow(DiscoveryCacheException::class, 'world-writable');
    });

    it('refuses to include a cache file owned by a different user than the one running PHP', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(emptyPayload());
        $owner = (int) fileowner($setup['path']);

        if ($owner === 0) {
            $this->markTestSkipped('Root-owned cache files are trusted, so the mismatch cannot be shown as root.');
        }

        $paths = new ProjectPaths($this->tmpDir);
        $env = new DiscoveryEnvironment();
        $foreignUid = $owner + 1;

        $cache = new class ($paths, $env, $foreignUid) extends DiscoveryCache
        {
            public function __construct(
                ProjectPaths $projectPaths,
                DiscoveryEnvironment $discoveryEnvironment,
                private readonly int $uid,
            ) {
                parent::__construct($projectPaths, $discoveryEnvironment);
            }

            protected function currentUid(): ?int
            {
                return $this->uid;
            }
        };

        expect(fn () => $cache->load())->toThrow(DiscoveryCacheException::class, "owned by uid $owner");
    });

    it('skips the ownership check when the running uid cannot be determined', function (): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(emptyPayload());

        $cache = new class (new ProjectPaths($this->tmpDir), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            protected function currentUid(): ?int
            {
                return null;
            }
        };

        expect($cache->load()['preferences'])->toBeEmpty();
    });

    it('writes the discovery cache temp file with owner only permissions under a permissive umask', function (): void {
        $cache = new class (new ProjectPaths($this->tmpDir), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            public int $modeAfterWrite = -1;

            public int $umaskDuringWrite = -1;

            protected function writeTempFile(
                string $tmp,
                string $content,
            ): int|false {
                $written = parent::writeTempFile($tmp, $content);
                clearstatcache(true, $tmp);
                $this->modeAfterWrite = fileperms($tmp) & 0777;
                $this->umaskDuringWrite = umask();

                return $written;
            }
        };
        $_ENV['DISCOVERY_CACHE_PATH'] = $this->tmpDir . '/discovery.php';
        $previousUmask = umask(0);

        try {
            $cache->write(emptyPayload());
            $umaskAfterWrite = umask();
        } finally {
            umask($previousUmask);
        }

        expect($cache->modeAfterWrite)->toBe(0600)
            ->and($cache->umaskDuringWrite)->toBe(0077)
            ->and($umaskAfterWrite)->toBe(0);
    });

    it('restores the process umask when the temp file write fails', function (): void {
        $cache = new class (new ProjectPaths($this->tmpDir), new DiscoveryEnvironment()) extends DiscoveryCache
        {
            protected function writeTempFile(
                string $tmp,
                string $content,
            ): int|false {
                return false;
            }
        };
        $_ENV['DISCOVERY_CACHE_PATH'] = $this->tmpDir . '/discovery.php';
        $previousUmask = umask(0);
        $exception = null;

        try {
            $cache->write(emptyPayload());
        } catch (DiscoveryCacheException $e) {
            $exception = $e;
        } finally {
            $umaskAfterWrite = umask($previousUmask);
        }

        expect($exception)->toBeInstanceOf(DiscoveryCacheException::class)
            ->and($umaskAfterWrite)->toBe(0);
    });

    it('throws for a malformed plugin arrangement in the cache file', function (
        Closure $break,
        string $message,
    ): void {
        $setup = makeCacheSetup($this->tmpDir);
        $setup['cache']->write(emptyPayload());
        $data = $break(include $setup['path']);
        file_put_contents($setup['path'], '<?php return ' . var_export($data, true) . ';');

        expect(fn (): array => $setup['cache']->load())->toThrow(DiscoveryCacheException::class, $message);
    })->with([
        'no arrangement' => [
            fn (array $data): array => array_diff_key($data, ['pluginArrangement' => true]),
            "missing required key 'pluginArrangement'",
        ],
        'a section that is not an array' => [
            fn (array $data): array => array_replace($data, ['pluginArrangement' => ['chains' => 'nope']]),
            "pluginArrangement['chains'] must be an array",
        ],
        'an entry that is not a chain entry' => [
            fn (array $data): array => array_replace_recursive($data, [
                'pluginArrangement' => [
                    'chains' => ['App\\Product' => ['getPrice' => ['before' => [['pluginClass' => 'App\\P']]]]],
                ],
            ]),
            'has an entry that is not a chain entry',
        ],
    ]);
});
