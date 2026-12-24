<?php

declare(strict_types=1);

namespace Marko\Vite;

use JsonException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Path\ProjectPaths;
use Marko\Vite\Exceptions\ViteConfigurationException;
use Marko\Vite\Exceptions\ViteManifestException;

readonly class Vite
{
    public function __construct(
        private ConfigRepositoryInterface $config,
        private ProjectPaths $paths,
    ) {}

    /**
     * Generate Vite script/link tags for the HTML head.
     *
     * @throws ViteConfigurationException|ViteManifestException|JsonException
     */
    public function headTags(
        ?string $entry = null,
    ): string {
        if ($entry === null) {
            return $this->tags();
        }

        return $this->tags($entry);
    }

    /**
     * Generate Vite script/link tags for one or more entries.
     *
     * @throws ViteConfigurationException|ViteManifestException|JsonException
     */
    public function tags(
        string ...$entries,
    ): string {
        if ($entries === []) {
            $entries = [$this->configuredEntry()];
        }

        $entries = array_values(array_unique(array_map($this->normalizeEntry(?), $entries)));

        if ($this->useDevServer()) {
            return $this->devServerTags($entries);
        }

        return $this->manifestTags($entries);
    }

    /**
     * URL of one built file, such as an image or a font.
     *
     * @throws ViteConfigurationException|ViteManifestException
     */
    public function asset(
        string $path,
    ): string {
        $path = ltrim(trim($path), '/');

        if ($path === '') {
            throw ViteManifestException::emptyAssetPath();
        }

        if ($this->useDevServer()) {
            return $this->devServerUrl()."/$path";
        }

        $entryData = $this->manifestEntry($this->readManifest(), $path);

        return $this->buildBasePath().$entryData['file'];
    }

    /**
     * Preload tag for one built file.
     *
     * @throws ViteConfigurationException|ViteManifestException
     */
    public function preload(
        string $path,
        string $as,
    ): string {
        if (trim($as) === '') {
            throw ViteManifestException::emptyPreloadType($path);
        }

        $href = $this->escape($this->asset($path));
        $type = $this->escape($as);

        $crossorigin = $as === 'font' ? ' crossorigin' : '';

        return "<link rel=\"preload\" href=\"$href\" as=\"$type\"$crossorigin>";
    }

    /**
     * Check if Vite dev server should be used.
     *
     * @throws ViteConfigurationException
     */
    public function useDevServer(): bool
    {
        return $this->configBool('vite.use_dev_server');
    }

    /**
     * Tags for Vite dev server (hot module replacement).
     *
     * @param list<string> $entries
     * @throws ViteConfigurationException|JsonException
     */
    private function devServerTags(
        array $entries,
    ): string {
        $url = $this->devServerUrl();

        $tags = '';

        foreach ($this->devServerStylesheets() as $stylesheet) {
            $stylesheet = ltrim($stylesheet, '/');
            $href = $this->escape("$url/$stylesheet");
            $tags .= "<link rel=\"stylesheet\" href=\"$href\">\n";
        }

        if (array_any($entries, $this->isReactEntry(?))) {
            $tags .= $this->reactRefreshPreamble($url)."\n";
        }

        $client = $this->escape("$url/@vite/client");
        $tags .= "<script type=\"module\" src=\"$client\"></script>";

        foreach ($entries as $entry) {
            $src = $this->escape("$url/$entry");
            $tags .= "\n<script type=\"module\" src=\"$src\"></script>";
        }

        return $tags;
    }

    private function escape(
        string $value,
    ): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * React Fast Refresh expects this preamble when Vite is not serving the
     * application HTML itself.
     *
     * @throws JsonException
     */
    private function reactRefreshPreamble(
        string $url,
    ): string {
        $refreshUrl = json_encode("$url/@react-refresh", JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return <<<HTML
<script type="module">
import { injectIntoGlobalHook } from $refreshUrl;
injectIntoGlobalHook(window);
window.\$RefreshReg\$ = () => {};
window.\$RefreshSig\$ = () => (type) => type;
</script>
HTML;
    }

    private function isReactEntry(
        string $entry,
    ): bool {
        return str_ends_with($entry, '.jsx')
            || str_ends_with($entry, '.tsx');
    }

    /**
     * Stylesheets served directly by Vite in dev mode.
     *
     * @return list<string>
     * @throws ViteConfigurationException
     */
    private function devServerStylesheets(): array
    {
        $stylesheets = $this->configArray('vite.dev_server_stylesheets');

        return array_values(array_filter(
            $stylesheets,
            static fn (mixed $stylesheet): bool => is_string($stylesheet)
                && $stylesheet !== '',
        ));
    }

    /**
     * Tags from production build manifest.
     *
     * @param list<string> $entries
     * @throws ViteConfigurationException|ViteManifestException
     */
    private function manifestTags(
        array $entries,
    ): string {
        $manifest = $this->readManifest();
        $basePath = $this->buildBasePath();

        $stylesheets = [];
        $entryTags = [];
        $preloads = [];

        foreach ($entries as $entry) {
            $entryData = $this->manifestEntry($manifest, $entry);
            $entryFile = $entryData['file'];

            $importedChunks = $this->importedChunks($manifest, $entryData);

            foreach (array_merge([$entryData], $importedChunks) as $chunk) {
                if (
                    ! isset($chunk['css'])
                    || ! is_array($chunk['css'])
                ) {
                    continue;
                }

                foreach ($chunk['css'] as $css) {
                    if (
                        ! is_string($css)
                        || $css === ''
                    ) {
                        continue;
                    }

                    $href = $this->escape("$basePath$css");
                    $stylesheets[$css] = "<link rel=\"stylesheet\" href=\"$href\">";
                }
            }

            $entryTags[$entryFile] = $this->entryTag($basePath, $entryFile);

            foreach ($importedChunks as $chunk) {
                $chunkFile = $chunk['file'] ?? null;

                if (
                    ! is_string($chunkFile)
                    || $chunkFile === ''
                    || str_ends_with($chunkFile, '.css')
                ) {
                    continue;
                }

                $href = $this->escape("$basePath$chunkFile");
                $preloads[$chunkFile] = "<link rel=\"modulepreload\" href=\"$href\">";
            }
        }

        $preloads = array_diff_key($preloads, $entryTags);
        $entryTags = array_diff_key($entryTags, $stylesheets);

        return implode("\n", [...array_values($stylesheets), ...array_values($entryTags), ...array_values($preloads)]);
    }

    /**
     * @return array<string, array<string, mixed>>
     * @throws ViteConfigurationException|ViteManifestException
     */
    private function readManifest(): array
    {
        $manifestPath = $this->manifestPath();

        if (! is_file($manifestPath)) {
            throw ViteManifestException::notFound($manifestPath);
        }

        $manifestContents = file_get_contents($manifestPath);
        if ($manifestContents === false) {
            throw ViteManifestException::unreadable($manifestPath);
        }

        $manifest = $this->decodeManifest($manifestContents);
        if ($manifest === null) {
            throw ViteManifestException::invalid($manifestPath);
        }

        return $manifest;
    }

    /**
     * The manifest entry for a key, with a valid "file" attribute.
     *
     * @param array<string, array<string, mixed>> $manifest
     * @return array<string, mixed>&array{file: non-empty-string}
     * @throws ViteConfigurationException|ViteManifestException
     */
    private function manifestEntry(
        array $manifest,
        string $key,
    ): array {
        $entryData = $manifest[$key] ?? null;
        if (! is_array($entryData)) {
            throw ViteManifestException::entryNotFound(entry: $key, manifestPath: $this->manifestPath());
        }

        $file = $entryData['file'] ?? null;
        if (
            ! is_string($file)
            || $file === ''
        ) {
            throw ViteManifestException::entryFileInvalid(entry: $key, manifestPath: $this->manifestPath());
        }

        return $entryData;
    }

    /**
     * @throws ViteConfigurationException
     */
    private function buildBasePath(): string
    {
        return '/'.trim($this->configString('vite.build_directory'), '/').'/';
    }

    /**
     * Resolve the absolute path to the Vite manifest file.
     *
     * @throws ViteConfigurationException
     */
    private function manifestPath(): string
    {
        $buildDir = $this->configString('vite.build_directory');
        $manifestFilename = $this->configString('vite.manifest_filename');

        return $this->paths->base.'/public/'.trim($buildDir, '/').'/'.$manifestFilename;
    }

    /**
     * @throws ViteConfigurationException
     */
    private function configuredEntry(): string
    {
        return $this->configString('vite.entry');
    }

    /**
     * @throws ViteConfigurationException
     */
    private function normalizeEntry(
        string $entry,
    ): string {
        $entry = trim($entry);

        if ($entry === '') {
            throw ViteConfigurationException::empty(
                key: 'vite.entry',
                suggestion: 'Set vite.entry in config/vite.php or pass a non-empty entry to Vite::tags().',
            );
        }

        return ltrim($entry, '/');
    }

    /**
     * @throws ViteConfigurationException
     */
    private function devServerUrl(): string
    {
        $url = trim($this->configString('vite.dev_server_url'));

        if ($url === '') {
            throw ViteConfigurationException::empty(
                key: 'vite.dev_server_url',
                suggestion: 'Set vite.dev_server_url in config/vite.php when vite.use_dev_server is true.',
            );
        }

        return rtrim($url, '/');
    }

    /**
     * @throws ViteConfigurationException
     */
    private function configString(
        string $key,
    ): string {
        try {
            return $this->config->getString($key);
        } catch (ConfigException $exception) {
            throw ViteConfigurationException::missingOrInvalid(key: $key, previous: $exception);
        }
    }

    /**
     * @throws ViteConfigurationException
     */
    private function configBool(
        string $key,
    ): bool {
        try {
            return $this->config->getBool($key);
        } catch (ConfigException $exception) {
            throw ViteConfigurationException::missingOrInvalid(key: $key, previous: $exception);
        }
    }

    /**
     * @return array<array-key, mixed>
     * @throws ViteConfigurationException
     */
    private function configArray(
        string $key,
    ): array {
        try {
            return $this->config->getArray($key);
        } catch (ConfigException $exception) {
            throw ViteConfigurationException::missingOrInvalid(key: $key, previous: $exception);
        }
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function decodeManifest(
        string $manifestContents,
    ): ?array {
        $manifest = json_decode($manifestContents, true);

        if (! is_array($manifest)) {
            return null;
        }

        $normalizedManifest = [];

        foreach ($manifest as $key => $chunk) {
            if (! is_string($key)) {
                return null;
            }

            $normalizedChunk = $this->normalizeChunk($chunk);

            if ($normalizedChunk === null) {
                return null;
            }

            $normalizedManifest[$key] = $normalizedChunk;
        }

        return $normalizedManifest;
    }

    /**
     * @param array<string, array<string, mixed>> $manifest
     * @param array<string, mixed> $entryData
     * @return list<array<string, mixed>>
     */
    private function importedChunks(
        array $manifest,
        array $entryData,
    ): array {
        $seen = [];

        return array_values($this->collectImportedChunks($manifest, $entryData, $seen));
    }

    /**
     * @param array<string, array<string, mixed>> $manifest
     * @param array<string, mixed> $chunk
     * @param array<string, true> $seen
     * @return array<string, array<string, mixed>>
     */
    private function collectImportedChunks(
        array $manifest,
        array $chunk,
        array &$seen,
    ): array {
        $imports = $chunk['imports'] ?? null;
        $chunks = [];

        if (! is_array($imports)) {
            return $chunks;
        }

        foreach ($imports as $import) {
            if (
                ! is_string($import)
                || isset($seen[$import])
            ) {
                continue;
            }

            $importedChunk = $manifest[$import] ?? null;

            if (! is_array($importedChunk)) {
                continue;
            }

            $seen[$import] = true;
            $chunks[$import] = $importedChunk;

            foreach ($this->collectImportedChunks($manifest, $importedChunk, $seen) as $nestedImport => $nestedChunk) {
                $chunks[$nestedImport] = $nestedChunk;
            }
        }

        return $chunks;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeChunk(
        mixed $chunk,
    ): ?array {
        if (! is_array($chunk)) {
            return null;
        }

        $normalizedChunk = [];

        foreach ($chunk as $key => $value) {
            if (! is_string($key)) {
                return null;
            }

            $normalizedChunk[$key] = $value;
        }

        return $normalizedChunk;
    }

    private function entryTag(
        string $basePath,
        string $entryFile,
    ): string {
        $url = $this->escape("$basePath$entryFile");

        if (str_ends_with($entryFile, '.css')) {
            return "<link rel=\"stylesheet\" href=\"$url\">";
        }

        return "<script type=\"module\" src=\"$url\"></script>";
    }
}
