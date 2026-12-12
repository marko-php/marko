<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Path\ProjectPaths;
use Marko\Vite\Exceptions\ViteConfigurationException;
use Marko\Vite\Exceptions\ViteManifestException;
use Marko\Vite\Vite;

beforeEach(function () {
    $this->basePath = dirname(__DIR__);
    $this->paths = new ProjectPaths($this->basePath);
});

function makeProjectPathsWithManifest(
    array|string $manifest,
): ProjectPaths {
    $basePath = sys_get_temp_dir().'/marko-vite-test-'.bin2hex(random_bytes(6));
    $manifestDirectory = $basePath.'/public/build/.vite';

    mkdir($manifestDirectory, 0777, true);
    file_put_contents(
        $manifestDirectory.'/manifest.json',
        is_array($manifest) ? json_encode($manifest, JSON_THROW_ON_ERROR) : $manifest,
    );

    return new ProjectPaths($basePath);
}

it('reads the manifest from build_directory and manifest_filename', function (): void {
    $basePath = sys_get_temp_dir().'/marko-vite-test-'.bin2hex(random_bytes(6));

    mkdir("$basePath/public/assets-out/meta", 0777, true);
    file_put_contents(
        "$basePath/public/assets-out/meta/entries.json",
        json_encode(['app.js' => ['file' => 'app.123.js']], JSON_THROW_ON_ERROR),
    );

    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app.js',
            'build_directory' => 'assets-out',
            'manifest_filename' => 'meta/entries.json',
            'use_dev_server' => false,
        ],
    ]);

    expect((new Vite($config, new ProjectPaths($basePath)))->headTags())
        ->toBe('<script type="module" src="/assets-out/app.123.js"></script>');
});

it('builds dev server tags from dev_server_url and dev_server_stylesheets', function (): void {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5199/',
            'dev_server_stylesheets' => ['/resources/css/site.css'],
            'use_dev_server' => true,
        ],
    ]);

    expect((new Vite($config, $this->paths))->headTags('app.js'))
        ->toContain('<link rel="stylesheet" href="http://localhost:5199/resources/css/site.css">')
        ->toContain('<script type="module" src="http://localhost:5199/app.js"></script>');
});

/**
 * @return array<string, mixed>
 */
function validViteConfig(): array
{
    return [
        'entry' => 'app.js',
        'build_directory' => 'build',
        'manifest_filename' => '.vite/manifest.json',
        'dev_server_url' => 'http://localhost:5173',
        'dev_server_stylesheets' => [],
        'use_dev_server' => true,
    ];
}

dataset('renamed vite keys', [
    'buildDirectory' => ['buildDirectory', 'build_directory'],
    'manifestFilename' => ['manifestFilename', 'manifest_filename'],
    'devServerUrl' => ['devServerUrl', 'dev_server_url'],
    'devServerStylesheets' => ['devServerStylesheets', 'dev_server_stylesheets'],
    'useDevServer' => ['useDevServer', 'use_dev_server'],
]);

it('rejects each old key and names the new key and the config file', function (
    string $old,
    string $new,
): void {
    $vite = new Vite(new ConfigRepository(['vite' => [...validViteConfig(), $old => 'x']]), $this->paths);

    foreach ([fn (): string => $vite->headTags('app.js'), $vite->useDevServer(...)] as $call) {
        expect($call)->toThrow(
            ViteConfigurationException::class,
            "config/vite.php uses renamed configuration keys: \"vite.$old\" is now \"vite.$new\".",
        );
    }
})->with('renamed vite keys');

it('names every old key it finds in one error', function (): void {
    $config = new ConfigRepository(['vite' => [
        ...validViteConfig(),
        'useDevServer' => false,
        'devServerUrl' => 'http://localhost:5173',
    ]]);

    expect((new Vite($config, $this->paths))->useDevServer(...))->toThrow(
        ViteConfigurationException::class,
        'config/vite.php uses renamed configuration keys: "vite.devServerUrl" is now "vite.dev_server_url", '
            . '"vite.useDevServer" is now "vite.use_dev_server".',
    );
});

it('rejects an old key whose value is null', function (): void {
    $config = new ConfigRepository(['vite' => [...validViteConfig(), 'buildDirectory' => null]]);

    expect((new Vite($config, $this->paths))->useDevServer(...))->toThrow(
        ViteConfigurationException::class,
        '"vite.buildDirectory" is now "vite.build_directory"',
    );
});

it('reports an old key before an empty entry', function (): void {
    $config = new ConfigRepository(['vite' => [...validViteConfig(), 'entry' => '', 'useDevServer' => true]]);

    expect((new Vite($config, $this->paths))->headTags(...))->toThrow(
        ViteConfigurationException::class,
        '"vite.useDevServer" is now "vite.use_dev_server"',
    );
});

it('ignores a key it does not know', function (): void {
    $config = new ConfigRepository(['vite' => [...validViteConfig(), 'somethingElse' => true]]);

    expect((new Vite($config, $this->paths))->useDevServer())->toBeTrue();
});

test('vite throws when the production manifest is missing', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/nonexistent.json',
            'use_dev_server' => false,
        ],
    ]);

    $vite = new Vite($config, $this->paths);

    expect(fn () => $vite->headTags())
        ->toThrow(ViteManifestException::class, 'Vite manifest not found');
});

test('vite detects dev server from config', function () {
    $config = new ConfigRepository([
        'vite' => [
            'use_dev_server' => true,
        ],
    ]);

    $vite = new Vite($config, $this->paths);

    expect($vite->useDevServer())->toBeTrue();
});

test('vite uses the configured default entry when no entry is provided', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/nonexistent.json',
            'use_dev_server' => false,
        ],
    ]);

    $vite = new Vite($config, $this->paths);

    expect(fn () => $vite->headTags())
        ->toThrow(ViteManifestException::class, 'Vite manifest not found');
});

test('vite throws when no default entry is configured', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => '',
            'use_dev_server' => false,
        ],
    ]);

    $vite = new Vite($config, $this->paths);

    expect(fn () => $vite->headTags())
        ->toThrow(ViteConfigurationException::class, 'vite.entry');
});

test('vite throws when dev server config is missing', function () {
    $config = new ConfigRepository([
        'vite' => [],
    ]);

    $vite = new Vite($config, $this->paths);

    expect(fn () => $vite->useDevServer())
        ->toThrow(ViteConfigurationException::class, 'vite.use_dev_server');
});

test('vite dev server tags include vite client and entry', function () {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5173',
            'dev_server_stylesheets' => [
                'app/web/resources/css/app.css',
            ],
            'use_dev_server' => true,
        ],
    ]);

    $vite = new Vite($config, $this->paths);
    $tags = $vite->headTags('app/web/resources/js/app.js');

    expect($tags)->toContain('@vite/client');
    expect($tags)->toContain('app/web/resources/js/app.js');
    expect($tags)->toContain('rel="stylesheet"');
    expect($tags)->toContain('app/web/resources/css/app.css');
    expect($tags)->not->toContain('@react-refresh');
});

test('vite throws when the dev server url is missing in dev mode', function () {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => '',
            'use_dev_server' => true,
            'dev_server_stylesheets' => [],
        ],
    ]);

    $vite = new Vite($config, $this->paths);

    expect(fn () => $vite->headTags('app/web/resources/js/app.js'))
        ->toThrow(ViteConfigurationException::class, 'vite.dev_server_url');
});

test('vite dev server tags use the configured dev server url', function () {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5174',
            'dev_server_stylesheets' => [],
            'use_dev_server' => true,
        ],
    ]);

    $vite = new Vite($config, $this->paths);
    $tags = $vite->headTags('app/react-web/resources/js/app.jsx');

    expect($tags)->toContain('http://localhost:5174/@vite/client');
    expect($tags)->toContain('http://localhost:5174/app/react-web/resources/js/app.jsx');
    expect($tags)->toContain('http://localhost:5174/@react-refresh');
    expect($tags)->toContain('window.$RefreshReg$');
    expect($tags)->not->toContain('localhost:5173');
});

test('vite dev server tags skip react refresh preamble for svelte entries', function () {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5173',
            'dev_server_stylesheets' => [],
            'use_dev_server' => true,
        ],
    ]);

    $vite = new Vite($config, $this->paths);
    $tags = $vite->headTags('app/svelte-web/resources/js/app.js');

    expect($tags)->toContain('app/svelte-web/resources/js/app.js');
    expect($tags)->not->toContain('@react-refresh');
    expect($tags)->not->toContain('window.$RefreshReg$');
});

test('vite returns css and js tags from a production manifest', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/manifest.json',
            'use_dev_server' => false,
        ],
    ]);

    $paths = makeProjectPathsWithManifest([
        'app/web/resources/js/app.js' => [
            'file' => 'assets/app.123.js',
            'css' => ['assets/app.456.css'],
        ],
    ]);

    $tags = (new Vite($config, $paths))->headTags();

    expect($tags)->toContain('<link rel="stylesheet" href="/build/assets/app.456.css">');
    expect($tags)->toContain('<script type="module" src="/build/assets/app.123.js"></script>');
});

test('vite includes imported chunk css and modulepreload tags from a production manifest', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/manifest.json',
            'use_dev_server' => false,
        ],
    ]);

    $paths = makeProjectPathsWithManifest([
        'app/web/resources/js/app.js' => [
            'file' => 'assets/app.123.js',
            'css' => ['assets/app.456.css'],
            'imports' => ['_shared.js', '_nested.js'],
        ],
        '_shared.js' => [
            'file' => 'assets/shared.789.js',
            'css' => ['assets/shared.789.css'],
            'imports' => ['_nested.js'],
        ],
        '_nested.js' => [
            'file' => 'assets/nested.999.js',
            'css' => ['assets/nested.999.css'],
        ],
    ]);

    $tags = (new Vite($config, $paths))->headTags();

    expect($tags)->toContain('<link rel="stylesheet" href="/build/assets/app.456.css">');
    expect($tags)->toContain('<link rel="stylesheet" href="/build/assets/shared.789.css">');
    expect($tags)->toContain('<link rel="stylesheet" href="/build/assets/nested.999.css">');
    expect($tags)->toContain('<script type="module" src="/build/assets/app.123.js"></script>');
    expect($tags)->toContain('<link rel="modulepreload" href="/build/assets/shared.789.js">');
    expect($tags)->toContain('<link rel="modulepreload" href="/build/assets/nested.999.js">');
    expect(substr_count($tags, 'assets/nested.999.css'))->toBe(1);
});

test('vite throws when the production manifest is invalid json', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/manifest.json',
            'use_dev_server' => false,
        ],
    ]);

    $vite = new Vite($config, makeProjectPathsWithManifest('not-json'));

    expect(fn () => $vite->headTags())
        ->toThrow(ViteManifestException::class, 'is not valid JSON');
});

test('vite throws when the configured entry is not in the manifest', function () {
    $config = new ConfigRepository([
        'vite' => [
            'entry' => 'app/web/resources/js/app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/manifest.json',
            'use_dev_server' => false,
        ],
    ]);

    $vite = new Vite($config, makeProjectPathsWithManifest([]));

    expect(fn () => $vite->headTags())
        ->toThrow(ViteManifestException::class, 'app/web/resources/js/app.js');
});
