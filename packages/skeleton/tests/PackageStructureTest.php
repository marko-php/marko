<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Routing\Http\Request;

it('has a valid composer.json with type project', function (): void {
    $composerPath = __DIR__ . '/../composer.json';

    expect(file_exists($composerPath))->toBeTrue();

    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['name'])->toBe('marko/skeleton')
        ->and($composer['type'])->toBe('project');
});

it('requires marko/framework', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->toHaveKey('marko/framework');
});

it('requires marko/env', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->toHaveKey('marko/env');
});

it('requires marko/log with both the file and stream handlers', function (): void {
    // marko/queue requires marko/log, and marko/log writes nowhere without a
    // handler package, so a fresh app ships logging out of the box. The two
    // handlers coexist: LOG_HANDLERS picks which ones receive records.
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->toHaveKey('marko/log')
        ->and($composer['require'])->toHaveKey('marko/log-file')
        ->and($composer['require'])->toHaveKey('marko/log-stream');
});

it('defaults LOG_HANDLERS to file in .env.example and explains stream for containers', function (): void {
    $content = file_get_contents(__DIR__ . '/../.env.example');

    expect($content)
        ->toMatch('/^LOG_HANDLERS=file$/m')
        ->toContain('stream')
        ->toContain('file,stream');
});

it('requires marko/devserver as a dev dependency', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require-dev'])->toHaveKey('marko/devserver');
});

it('requires marko/testing as a dev dependency', function (): void {
    // The testing package (fakes + Pest expectations) is dev-only tooling and
    // must live in require-dev of the skeleton (the generated app's root), not
    // in require — a dependency's require-dev is never installed transitively,
    // so it cannot be delivered via marko/framework. See require check below.
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require-dev'])->toHaveKey('marko/testing');
});

it('does not add marko/testing to require (dev-only, must not ship to production)', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->not->toHaveKey('marko/testing');
});

it('has public/index.php using Application::boot() API', function (): void {
    $indexPath = __DIR__ . '/../public/index.php';

    expect(file_exists($indexPath))->toBeTrue();

    $content = file_get_contents($indexPath);

    expect($content)
        ->toContain("require __DIR__ . '/../vendor/autoload.php'")
        ->toContain('Application::boot(dirname(__DIR__))')
        ->toContain('$app->handleRequest()');
});

it('has .env.example with placeholder values', function (): void {
    $envPath = __DIR__ . '/../.env.example';

    expect(file_exists($envPath))->toBeTrue();

    $content = file_get_contents($envPath);

    expect($content)
        ->toContain('APP_ENV=')
        ->toContain('APP_DEBUG=')
        ->toContain('APP_URL=');
});

it('lists an empty ENCRYPTION_KEY in .env.example with the command that generates it', function (): void {
    $content = file_get_contents(__DIR__ . '/../.env.example');

    expect($content)
        ->toMatch('/^ENCRYPTION_KEY=$/m')
        ->toContain('Generate with: marko encryption:key --write');
});

it('lists an empty URL_SIGNING_KEY in .env.example with the command that generates it', function (): void {
    $content = file_get_contents(__DIR__ . '/../.env.example');

    expect($content)
        ->toMatch('/^URL_SIGNING_KEY=$/m')
        ->toContain('Generate with: marko routing:signing-key --write');
});

it('ships app/hello as a discoverable Marko module', function (): void {
    $modules = new ModuleDiscovery(new ManifestParser())->discoverInApp(__DIR__ . '/../app');

    expect($modules)->toHaveCount(1)
        ->and($modules[0]->name)->toBe('app/hello')
        ->and($modules[0]->autoload)->toBe(['App\\Hello\\' => 'src/']);
});

it('serves Hello from Marko on GET / from the starter module', function (): void {
    $root = dirname(__DIR__, 3);
    $base = sys_get_temp_dir() . '/marko-skeleton-starter-' . bin2hex(random_bytes(8));
    $vendor = "$base/vendor";

    mkdir("$vendor/marko", 0755, true);
    mkdir("$base/modules");
    symlink("$root/packages/core", "$vendor/marko/core");
    symlink("$root/packages/routing", "$vendor/marko/routing");

    try {
        $app = new Application(
            vendorPath: $vendor,
            modulesPath: "$base/modules",
            appPath: dirname(__DIR__) . '/app',
        );
        $app->initialize();

        $response = $app->router->handle(
            new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/']),
        );

        expect($response->statusCode())->toBe(200)
            ->and($response->body())->toBe('Hello from Marko!');
    } finally {
        unlink("$vendor/marko/core");
        unlink("$vendor/marko/routing");
        rmdir("$vendor/marko");
        rmdir($vendor);
        rmdir("$base/modules");
        rmdir($base);
    }
});

it('keeps app/.gitkeep so the folder survives deleting the starter module', function (): void {
    $gitkeepPath = __DIR__ . '/../app/.gitkeep';

    expect(file_exists($gitkeepPath))->toBeTrue();
});

it('has empty modules/ directory with .gitkeep', function (): void {
    $gitkeepPath = __DIR__ . '/../modules/.gitkeep';

    expect(file_exists($gitkeepPath))->toBeTrue();
});

it('has empty config/ directory with .gitkeep', function (): void {
    $gitkeepPath = __DIR__ . '/../config/.gitkeep';

    expect(file_exists($gitkeepPath))->toBeTrue();
});

it('has empty storage/ directory with .gitkeep', function (): void {
    $gitkeepPath = __DIR__ . '/../storage/.gitkeep';

    expect(file_exists($gitkeepPath))->toBeTrue();
});

it('ships a .gitignore to generated projects', function (): void {
    $gitignorePath = __DIR__ . '/../.gitignore';

    expect(file_exists($gitignorePath))->toBeTrue();

    // The .gitignore must NOT be export-ignored, otherwise composer
    // create-project strips it from the dist archive and generated
    // projects ship without one (vendor/, .env, etc. left untracked).
    $gitattributes = file_get_contents(__DIR__ . '/../.gitattributes');

    expect($gitattributes)->not->toMatch('/^\s*\/?\.gitignore\s+export-ignore/m');
});

it('keeps composer.lock tracked in generated projects', function (): void {
    // Application projects must commit composer.lock for reproducible,
    // repeatable installs across the team. It must not be gitignored.
    $gitignore = file_get_contents(__DIR__ . '/../.gitignore');

    expect($gitignore)->not->toMatch('/^\s*composer\.lock\s*$/m');
});

it('ignores generated dependency and build directories', function (): void {
    $gitignore = file_get_contents(__DIR__ . '/../.gitignore');

    expect($gitignore)
        ->toContain('/vendor/')        // composer install output
        ->toContain('/node_modules/')  // npm/pnpm install output
        ->toContain('/.marko/')        // framework runtime state
        ->toContain('/public/build')   // vite production assets
        ->toContain('/public/hot')     // vite dev-server HMR marker
        ->toContain('/public/storage') // marko storage:link symlink
        ->toContain('.env')            // secrets
        ->toContain('.env.*.tmp');     // left behind when a command that writes .env is killed
});

it('ignores storage runtime contents but keeps the directory', function (): void {
    // storage/ holds runtime output (cache, logs, debugbar) that must be
    // ignored, while .gitkeep preserves the directory on a fresh clone.
    $gitignore = file_get_contents(__DIR__ . '/../.gitignore');

    expect($gitignore)
        ->toMatch('/^\s*\/storage\/\*\s*$/m')
        ->toMatch('/^\s*!\/storage\/\.gitkeep\s*$/m')
        ->and(file_exists(__DIR__ . '/../storage/.gitkeep'))->toBeTrue();
});

it('lists marko/view-twig in the skeleton composer suggest block', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['suggest'])->toHaveKey('marko/view-twig');
});

it('lists marko/view-latte in the skeleton composer suggest block', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['suggest'])->toHaveKey('marko/view-latte');
});

it('does not add marko/view-twig to require', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->not->toHaveKey('marko/view-twig');
});

it('does not add marko/view-latte to require', function (): void {
    $composer = json_decode(file_get_contents(__DIR__ . '/../composer.json'), true);

    expect($composer['require'])->not->toHaveKey('marko/view-latte');
});

it('keeps the suggest entries valid JSON', function (): void {
    $composerPath = __DIR__ . '/../composer.json';
    $content = file_get_contents($composerPath);
    $composer = json_decode($content, true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE)
        ->and($composer['suggest'])->toBeArray();
});

it('ships a root phpunit.xml in the skeleton', function (): void {
    $phpunitPath = __DIR__ . '/../phpunit.xml';

    expect(file_exists($phpunitPath))->toBeTrue();
});

it('runs the tests of a new project in the testing environment', function (): void {
    $xml = simplexml_load_string(file_get_contents(__DIR__ . '/../phpunit.xml'));
    $environment = [];

    foreach ($xml->php->env ?? [] as $variable) {
        $environment[(string) $variable['name']] = (string) $variable['value'];
    }

    expect($environment)->toHaveKey('APP_ENV')
        ->and($environment['APP_ENV'])->toBe('testing');
});

it('keeps the testing environment when APP_ENV is exported', function (): void {
    $xml = simplexml_load_string(file_get_contents(__DIR__ . '/../phpunit.xml'));
    $forced = array_filter(
        iterator_to_array($xml->php->env ?? [], false),
        fn (SimpleXMLElement $variable): bool => (string) $variable['name'] === 'APP_ENV'
            && (string) $variable['force'] === 'true',
    );

    expect($forced)->toHaveCount(1);
});

it('configures testsuites that discover app and modules test directories', function (): void {
    $phpunitPath = __DIR__ . '/../phpunit.xml';
    $xml = simplexml_load_string(file_get_contents($phpunitPath));

    $directories = [];
    foreach ($xml->testsuites->testsuite as $suite) {
        foreach ($suite->directory as $dir) {
            $directories[] = (string) $dir;
        }
    }

    expect($directories)->toContain('app')
        ->and($directories)->toContain('modules')
        ->and($directories)->toContain('tests');
});

it('ships a root tests/Pest.php that references Marko\Testing\TestCase', function (): void {
    $pestPath = __DIR__ . '/../tests/Pest.php';

    expect(file_exists($pestPath))->toBeTrue();

    $content = file_get_contents($pestPath);

    expect($content)->toContain('Marko\Testing\TestCase');
});

it(
    'ships placeholders so every directory the phpunit.xml testsuites reference exists (app, modules, tests)',
    function (): void {
        $base = __DIR__ . '/..';

        expect(is_dir($base . '/app'))->toBeTrue()
            ->and(is_dir($base . '/modules'))->toBeTrue()
            ->and(is_dir($base . '/tests'))->toBeTrue();
    },
);

it('runs pest successfully on a freshly scaffolded skeleton with no added test files', function (): void {
    // Simulate a fresh skeleton install: copy the files a release ships into a
    // temporary project and run pest in it. Zero tests should exit 0 (green).
    $root = dirname(__DIR__, 3);
    $project = sys_get_temp_dir() . '/marko-skeleton-test-' . bin2hex(random_bytes(8));

    try {
        foreach (releasedSkeletonFiles() as $file) {
            if ($file === 'README.md') {
                continue;
            }

            if (!is_dir(dirname("$project/$file"))) {
                mkdir(dirname("$project/$file"), 0755, true);
            }

            copy(dirname(__DIR__) . "/$file", "$project/$file");
        }

        mkdir("$project/vendor/bin", 0755, true);
        file_put_contents(
            "$project/vendor/autoload.php",
            '<?php return require ' . var_export("$root/vendor/autoload.php", true) . ';' . "\n",
        );
        file_put_contents(
            "$project/vendor/bin/pest",
            "#!/usr/bin/env php\n<?php\n"
            . '$GLOBALS[\'_composer_bin_dir\'] = __DIR__;' . "\n"
            . '$GLOBALS[\'_composer_autoload_path\'] = dirname(__DIR__) . \'/autoload.php\';' . "\n"
            . 'include ' . var_export("$root/vendor/pestphp/pest/bin/pest", true) . ';' . "\n",
        );
        chmod("$project/vendor/bin/pest", 0755);
        copy("$root/vendor/pest-plugins.json", "$project/vendor/pest-plugins.json");

        $result = runSkeletonProcess(
            [PHP_BINARY, '-d', 'memory_limit=512M', "$project/vendor/bin/pest"],
            $project,
            skeletonChildEnvironment(),
        );

        expect($result['exitCode'])->toBe(0, $result['output']);
    } finally {
        removeSkeletonDirectory($project);
    }
});

it('ships tests/Pest.php in the released package', function (): void {
    expect(releasedSkeletonFiles())->toContain('tests/Pest.php');
});

it('ships every directory phpunit.xml lists', function (): void {
    $xml = simplexml_load_string(file_get_contents(dirname(__DIR__) . '/phpunit.xml'));
    $directories = array_map(
        strval(...),
        [
            ...$xml->xpath('/phpunit/testsuites/testsuite/directory'),
            ...$xml->xpath('/phpunit/source/include/directory'),
        ],
    );
    $released = releasedSkeletonFiles();

    expect($directories)->not->toBeEmpty();

    foreach ($directories as $directory) {
        expect(array_any(
            $released,
            fn (string $file): bool => str_starts_with($file, "$directory/"),
        ))->toBeTrue("No released file is inside the directory $directory that phpunit.xml lists");
    }
});

it('leaves the repository\'s own tests out of the released package', function (): void {
    $testsDirectory = dirname(__DIR__) . '/tests';
    $repositoryTests = [];

    foreach (
        new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($testsDirectory, FilesystemIterator::SKIP_DOTS),
        ) as $file
    ) {
        if (str_ends_with($file->getFilename(), 'Test.php')) {
            $repositoryTests[] = 'tests' . substr($file->getPathname(), strlen($testsDirectory));
        }
    }

    expect($repositoryTests)->not->toBeEmpty()
        ->and(array_intersect($repositoryTests, releasedSkeletonFiles()))->toBeEmpty();
});

it('has a composer test script that runs pest', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['scripts']['test'] ?? null)->toBe('pest');
});

it('ignores the cache folder a test run leaves behind', function (): void {
    // Git decides, using only the skeleton's own .gitignore: the repository root
    // may ignore the same folder, and a new project has no such root.
    $xml = simplexml_load_string(file_get_contents(dirname(__DIR__) . '/phpunit.xml'));
    $cacheDirectory = (string) $xml['cacheDirectory'] ?: '.phpunit.cache';
    $repository = sys_get_temp_dir() . '/marko-skeleton-ignore-' . bin2hex(random_bytes(8));

    mkdir($repository, 0755, true);

    try {
        copy(dirname(__DIR__) . '/.gitignore', "$repository/.gitignore");

        $init = runSkeletonProcess(['git', 'init', '--quiet'], $repository, skeletonChildEnvironment());
        $check = runSkeletonProcess(
            ['git', '-c', 'core.excludesFile=/dev/null', 'check-ignore', '--quiet', "$cacheDirectory/test-results"],
            $repository,
            skeletonChildEnvironment(),
        );

        expect($init['exitCode'])->toBe(0, $init['output'])
            ->and($check['exitCode'])->toBe(0, "git does not ignore $cacheDirectory: " . $check['output']);
    } finally {
        removeSkeletonDirectory($repository);
    }
});

/**
 * Lists the files of the skeleton that a release ships, the way git decides it:
 * every tracked or new file with no `export-ignore` on it or on a parent folder.
 * Git runs once and every test in this file reads the same list.
 *
 * @return list<string> paths relative to the skeleton
 * @throws RuntimeException when git fails or nothing is released
 */
function releasedSkeletonFiles(): array
{
    static $released = [];

    if ($released !== []) {
        return $released;
    }

    $skeleton = dirname(__DIR__);
    $listing = runSkeletonProcess(
        ['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'],
        $skeleton,
        skeletonChildEnvironment(),
    );

    if ($listing['exitCode'] !== 0) {
        throw new RuntimeException("git ls-files failed in $skeleton: " . $listing['output']);
    }

    $files = array_values(array_unique(array_filter(
        explode("\0", $listing['output']),
        fn (string $path): bool => $path !== ''
            && file_exists("$skeleton/$path"),
    )));

    $paths = [];

    foreach ($files as $file) {
        $folders = explode('/', $file);

        while ($folders !== []) {
            $paths[implode('/', $folders)] = true;
            array_pop($folders);
        }
    }

    $attributes = runSkeletonProcess(
        ['git', 'check-attr', '-z', '--stdin', 'export-ignore'],
        $skeleton,
        skeletonChildEnvironment(),
        implode("\0", array_keys($paths)) . "\0",
    );

    if ($attributes['exitCode'] !== 0) {
        throw new RuntimeException("git check-attr failed in $skeleton: " . $attributes['output']);
    }

    $ignored = [];

    foreach (array_chunk(explode("\0", $attributes['output']), 3) as $result) {
        if (($result[2] ?? null) === 'set') {
            $ignored[$result[0]] = true;
        }
    }

    $released = array_values(array_filter(
        $files,
        function (string $file) use ($ignored): bool {
            $folders = explode('/', $file);

            while ($folders !== []) {
                if (isset($ignored[implode('/', $folders)])) {
                    return false;
                }

                array_pop($folders);
            }

            return true;
        },
    ));

    if ($released === []) {
        throw new RuntimeException("git lists no released files in $skeleton");
    }

    return $released;
}

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return array{exitCode: int, output: string}
 * @throws RuntimeException
 */
function runSkeletonProcess(
    array $command,
    string $directory,
    array $environment,
    string $input = '',
): array {
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $directory,
        $environment,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . implode(' ', $command));
    }

    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [
        'exitCode' => proc_close($process),
        'output' => $output,
    ];
}

/**
 * The parent environment minus the paratest variables (the child must not act as a
 * worker of the parent run) and the git variables (an inherited GIT_DIR makes git
 * treat the skeleton as the top of the repository).
 *
 * @return array<string, string>
 */
function skeletonChildEnvironment(): array
{
    return array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL')
            && !str_starts_with($name, 'GIT_'),
        ARRAY_FILTER_USE_KEY,
    );
}

function removeSkeletonDirectory(
    string $directory,
): void {
    if (!is_dir($directory)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        if (
            $item->isDir()
            && !$item->isLink()
        ) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($directory);
}
