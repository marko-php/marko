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

it('emits the dev client, the dev stylesheets and the react preamble once for several entries', function (): void {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5173',
            'dev_server_stylesheets' => ['/resources/css/site.css'],
            'use_dev_server' => true,
        ],
    ]);

    expect((new Vite($config, $this->paths))->tags('app.jsx', 'admin.tsx', 'site.js'))
        ->toBe(<<<'HTML'
<link rel="stylesheet" href="http://localhost:5173/resources/css/site.css">
<script type="module">
import { injectIntoGlobalHook } from "http://localhost:5173/@react-refresh";
injectIntoGlobalHook(window);
window.$RefreshReg$ = () => {};
window.$RefreshSig$ = () => (type) => type;
</script>
<script type="module" src="http://localhost:5173/@vite/client"></script>
<script type="module" src="http://localhost:5173/app.jsx"></script>
<script type="module" src="http://localhost:5173/admin.tsx"></script>
<script type="module" src="http://localhost:5173/site.js"></script>
HTML);
});

/**
 * @return array<string, mixed>
 */
function productionViteConfig(): array
{
    return [
        'vite' => [
            'entry' => 'app.js',
            'build_directory' => 'build',
            'manifest_filename' => '.vite/manifest.json',
            'use_dev_server' => false,
        ],
    ];
}

it(
    'emits a stylesheet and a chunk shared by two production entries once, in the order stylesheets, entries, preloads',
    function (): void {
        $paths = makeProjectPathsWithManifest([
            'a.js' => [
                'file' => 'assets/a.1.js',
                'css' => ['assets/a.css'],
                'imports' => ['_shared.js'],
            ],
            'b.js' => [
                'file' => 'assets/b.2.js',
                'css' => ['assets/b.css'],
                'imports' => ['_shared.js'],
            ],
            '_shared.js' => [
                'file' => 'assets/shared.3.js',
                'css' => ['assets/shared.css'],
            ],
        ]);

        expect((new Vite(new ConfigRepository(productionViteConfig()), $paths))->tags('a.js', 'b.js'))
            ->toBe(<<<'HTML'
<link rel="stylesheet" href="/build/assets/a.css">
<link rel="stylesheet" href="/build/assets/shared.css">
<link rel="stylesheet" href="/build/assets/b.css">
<script type="module" src="/build/assets/a.1.js"></script>
<script type="module" src="/build/assets/b.2.js"></script>
<link rel="modulepreload" href="/build/assets/shared.3.js">
HTML);
    },
);

it('does not preload a chunk that already has an entry tag', function (): void {
    $paths = makeProjectPathsWithManifest([
        'a.js' => ['file' => 'assets/a.1.js'],
        'b.js' => [
            'file' => 'assets/b.2.js',
            'imports' => ['a.js'],
        ],
    ]);
    $vite = new Vite(new ConfigRepository(productionViteConfig()), $paths);

    expect($vite->tags('a.js', 'b.js'))
        ->toBe(<<<'HTML'
<script type="module" src="/build/assets/a.1.js"></script>
<script type="module" src="/build/assets/b.2.js"></script>
HTML)
        ->and($vite->tags('b.js', 'a.js'))
        ->toBe(<<<'HTML'
<script type="module" src="/build/assets/b.2.js"></script>
<script type="module" src="/build/assets/a.1.js"></script>
HTML);
});

it('emits a repeated entry once', function (): void {
    $dev = new Vite(
        new ConfigRepository(['vite' => validViteConfig()]),
        $this->paths,
    );
    $production = new Vite(
        new ConfigRepository(productionViteConfig()),
        makeProjectPathsWithManifest(['app.js' => ['file' => 'assets/app.1.js']]),
    );

    expect($dev->tags('app.js', '/app.js'))
        ->toBe(<<<'HTML'
<script type="module" src="http://localhost:5173/@vite/client"></script>
<script type="module" src="http://localhost:5173/app.js"></script>
HTML)
        ->and($production->tags('app.js', '/app.js'))
        ->toBe('<script type="module" src="/build/assets/app.1.js"></script>');

    $withCssEntry = new Vite(
        new ConfigRepository(productionViteConfig()),
        makeProjectPathsWithManifest([
            'app.js' => [
                'file' => 'assets/app.1.js',
                'css' => ['assets/app.2.css'],
            ],
            'app.css' => ['file' => 'assets/app.2.css'],
        ]),
    );

    expect($withCssEntry->tags('app.js', 'app.css'))
        ->toBe(<<<'HTML'
<link rel="stylesheet" href="/build/assets/app.2.css">
<script type="module" src="/build/assets/app.1.js"></script>
HTML);
});

it('uses the configured entry when tags() gets no entry', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    expect($vite->tags())
        ->toBe(<<<'HTML'
<script type="module" src="http://localhost:5173/@vite/client"></script>
<script type="module" src="http://localhost:5173/app.js"></script>
HTML);
});

it('throws a configuration exception naming Vite::tags() when an entry is empty', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    try {
        $vite->tags('');
    } catch (ViteConfigurationException $exception) {
        expect($exception->getSuggestion())->toContain('Vite::tags()');

        return;
    }

    $this->fail('Expected a ViteConfigurationException.');
});

it('escapes entry names, stylesheets and the dev server url in dev tags', function (): void {
    $config = new ConfigRepository([
        'vite' => [
            'dev_server_url' => 'http://localhost:5173/a"b<c&d',
            'dev_server_stylesheets' => ['/s<1>.css'],
            'use_dev_server' => true,
        ],
    ]);

    expect((new Vite($config, $this->paths))->tags('e\'n".jsx'))
        ->toBe(<<<'HTML'
<link rel="stylesheet" href="http://localhost:5173/a&quot;b&lt;c&amp;d/s&lt;1&gt;.css">
<script type="module">
import { injectIntoGlobalHook } from "http://localhost:5173/a\"b\u003Cc&d/@react-refresh";
injectIntoGlobalHook(window);
window.$RefreshReg$ = () => {};
window.$RefreshSig$ = () => (type) => type;
</script>
<script type="module" src="http://localhost:5173/a&quot;b&lt;c&amp;d/@vite/client"></script>
<script type="module" src="http://localhost:5173/a&quot;b&lt;c&amp;d/e&apos;n&quot;.jsx"></script>
HTML);
});

it('escapes file names from the manifest', function (): void {
    $paths = makeProjectPathsWithManifest([
        'a.js' => [
            'file' => 'assets/a"1.js',
            'css' => ['assets/a<1>.css'],
            'imports' => ['_shared.js'],
        ],
        '_shared.js' => ['file' => 'assets/s&1.js'],
    ]);

    expect((new Vite(new ConfigRepository(productionViteConfig()), $paths))->tags('a.js'))
        ->toBe(<<<'HTML'
<link rel="stylesheet" href="/build/assets/a&lt;1&gt;.css">
<script type="module" src="/build/assets/a&quot;1.js"></script>
<link rel="modulepreload" href="/build/assets/s&amp;1.js">
HTML);
});

it('returns the dev server url of an asset', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    expect($vite->asset(' /resources/img/logo.svg '))
        ->toBe('http://localhost:5173/resources/img/logo.svg');
});

it('returns the hashed url of an asset from the manifest', function (): void {
    $paths = makeProjectPathsWithManifest([
        'resources/img/logo.svg' => ['file' => 'assets/logo.4f2a.svg'],
    ]);
    $vite = new Vite(new ConfigRepository(productionViteConfig()), $paths);

    expect($vite->asset('/resources/img/logo.svg'))
        ->toBe('/build/assets/logo.4f2a.svg');
});

it('throws for an asset that is not in the manifest', function (): void {
    $paths = makeProjectPathsWithManifest(['app.js' => ['file' => 'assets/app.1.js']]);
    $vite = new Vite(new ConfigRepository(productionViteConfig()), $paths);

    try {
        $vite->asset('resources/img/missing.svg');
    } catch (ViteManifestException $exception) {
        expect($exception->getMessage())->toContain('Vite entry "resources/img/missing.svg" was not found in manifest')
            ->and($exception->getContext())->toContain('relative to the Vite root')
            ->toContain('import.meta.glob')
            ->and($exception->getSuggestion())->toContain('assetsInlineLimit');

        return;
    }

    $this->fail('Expected a ViteManifestException.');
});

it('throws for an empty asset path in dev', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    foreach (['', '  ', '/'] as $path) {
        try {
            $vite->asset($path);
        } catch (ViteManifestException $exception) {
            expect($exception->getMessage())->toContain('asset path is empty')
                ->and($exception->getContext())->toContain('Vite::asset()')
                ->and($exception->getSuggestion())->toContain('resources/img/logo.svg');

            continue;
        }

        $this->fail("Expected a ViteManifestException for \"$path\".");
    }
});

it('builds a preload tag with the escaped asset url and type', function (): void {
    $production = new Vite(
        new ConfigRepository(productionViteConfig()),
        makeProjectPathsWithManifest(['img/logo.svg' => ['file' => 'assets/logo&1.svg']]),
    );
    $dev = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    expect($production->preload('img/logo.svg', 'im"age'))
        ->toBe('<link rel="preload" href="/build/assets/logo&amp;1.svg" as="im&quot;age">')
        ->and($dev->preload('img/logo.svg', 'image'))
        ->toBe('<link rel="preload" href="http://localhost:5173/img/logo.svg" as="image">');
});

it('adds crossorigin to the preload tag of a font', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    expect($vite->preload('fonts/inter.woff2', 'font'))
        ->toBe('<link rel="preload" href="http://localhost:5173/fonts/inter.woff2" as="font" crossorigin>');
});

it('throws when a preload has no type', function (): void {
    $vite = new Vite(new ConfigRepository(['vite' => validViteConfig()]), $this->paths);

    foreach (['', '  '] as $type) {
        try {
            $vite->preload('img/logo.svg', $type);
        } catch (ViteManifestException $exception) {
            expect($exception->getMessage())->toContain('img/logo.svg')
                ->and($exception->getContext())->toContain('ignores')
                ->and($exception->getSuggestion())->toContain('as: "font"');

            continue;
        }

        $this->fail("Expected a ViteManifestException for \"$type\".");
    }
});

it('throws for an asset whose manifest entry has no file', function (): void {
    $paths = makeProjectPathsWithManifest(['img/logo.svg' => ['src' => 'img/logo.svg']]);
    $vite = new Vite(new ConfigRepository(productionViteConfig()), $paths);

    expect(fn () => $vite->asset('img/logo.svg'))
        ->toThrow(ViteManifestException::class, 'has no valid "file" field');
});
