<?php

declare(strict_types=1);

namespace Marko\PageCache\File\Driver;

use FilesystemIterator;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\StreamContext;
use Marko\Core\Time\Durations;
use Marko\PageCache\CacheKey;
use Marko\PageCache\CachePolicy;
use Marko\PageCache\Config\PageCacheConfig;
use Marko\PageCache\Contracts\PageCacheInterface;
use Marko\PageCache\Exceptions\PageCacheException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use SplFileInfo;
use Time\Duration;
use Uri\WhatWg\Url;

/**
 * Stores pages as files under {path}/pages/{hash}.cache.
 *
 * Tag membership is a directory per tag holding one empty marker file per page
 * ({path}/tags/{tag-hash}/{page-hash}), so tagging a page is a single file create
 * with no shared index to read, rewrite or lock. The variants of each URL path are
 * tracked the same way under {path}/variants/{path-hash}/ to enforce
 * page-cache.max_variants_per_path, except that each variant marker's mtime records
 * the page's expiry so expired variants can be swept without reading the page.
 */
readonly class FilePageCacheDriver implements PageCacheInterface
{
    private const string HASH_PATTERN = '/^[0-9a-f]{32}$/';

    /** Marker mtime recorded for entries without an expiry (2100-01-01). */
    private const int NEVER_EXPIRES = 4102444800;

    /** A host that cannot be real (RFC 2606), used as the base when reading a path. */
    private const string PURGE_BASE_HOST = 'purge.invalid';

    public function __construct(
        private PageCacheConfig $pageCache,
        private ProjectPaths $paths,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string> $queryParams
     *
     * @throws ConfigNotFoundException
     */
    public function lookup(
        Request $request,
        array $queryParams,
    ): ?Response {
        $key = CacheKey::fromRequest($request, $queryParams);
        $path = $this->pagePath($key->hash());

        if (!file_exists($path)) {
            return null;
        }

        $content = file_get_contents($path, context: StreamContext::silent());

        if ($content === false) {
            return null;
        }

        $data = unserialize($content, ['allowed_classes' => false]);

        if (
            !is_array($data)
            || !isset($data['status_code'], $data['body'], $data['headers'])
            || !array_key_exists('expires_at', $data)
            || !is_int($data['status_code'])
            || !is_string($data['body'])
            || !is_array($data['headers'])
            || !(
                $data['expires_at'] === null
                || is_int($data['expires_at'])
            )
        ) {
            return null;
        }

        // A null expiry means the entry never expires; it lives until purged by URL, by tag or cleared.
        if (
            $data['expires_at'] !== null
            && $data['expires_at'] < $this->clock->now()->getTimestamp()
        ) {
            unlink($path, StreamContext::silent());

            return null;
        }

        return new Response(
            body: $data['body'],
            statusCode: $data['status_code'],
            headers: $data['headers'],
        );
    }

    /**
     * @throws ConfigNotFoundException|InvalidDurationException|PageCacheException|RandomException
     */
    public function store(
        Request $request,
        Response $response,
        CachePolicy $policy,
    ): Response {
        $key = CacheKey::fromRequest($request, $policy->queryParams);
        $hash = $key->hash();

        $ttl = $policy->ttl == Duration::fromSeconds(0) ? $this->pageCache->defaultTtl() : $policy->ttl;
        $now = $this->clock->now()->getTimestamp();
        $seconds = Durations::toSeconds($ttl);
        $expiresAt = $seconds > 0 ? $now + $seconds : null;

        if (!$this->claimVariant($key->path, $hash, $expiresAt)) {
            return $response;
        }

        $data = [
            'status_code' => $response->statusCode(),
            'body' => $response->body(),
            'headers' => $response->headers(),
            'tags' => $policy->tags,
            'expires_at' => $expiresAt,
            'created_at' => $now,
        ];

        $this->ensureDirectory($this->pagesDir());
        $this->atomicWrite($this->pagePath($hash), serialize($data));

        foreach ($policy->tags as $tag) {
            $tagDir = $this->tagDir($tag);
            $this->ensureDirectory($tagDir);
            touch($tagDir . '/' . $hash);
        }

        return $response;
    }

    /**
     * Record the page as a variant of its path, refusing it when the path already holds
     * page-cache.max_variants_per_path other entries.
     *
     * Expired entries (page file and marker) and markers whose page file is gone are swept
     * before refusing, so the limit counts live entries only. An existing variant is refreshed
     * by re-recording its expiry as the marker's mtime. Concurrent stores may briefly overshoot
     * the limit.
     *
     * @throws ConfigNotFoundException|PageCacheException
     */
    private function claimVariant(
        string $path,
        string $hash,
        ?int $expiresAt,
    ): bool {
        $max = $this->pageCache->maxVariantsPerPath();

        if ($max === 0) {
            return true;
        }

        $variantDir = $this->variantsDir() . '/' . hash('xxh128', $path);
        $marker = $variantDir . '/' . $hash;

        if (file_exists($marker)) {
            touch($marker, $expiresAt ?? self::NEVER_EXPIRES);

            return true;
        }

        $this->ensureDirectory($variantDir);

        if (
            $this->countVariants($variantDir, $max, sweep: false) >= $max
            && $this->countVariants($variantDir, $max, sweep: true) >= $max

        ) {
            return false;
        }

        touch($marker, $expiresAt ?? self::NEVER_EXPIRES);

        return true;
    }

    /**
     * Count variant markers in a directory, stopping at $max. With $sweep, expired entries and
     * markers whose page file no longer exists are deleted instead of counted.
     *
     * @throws ConfigNotFoundException
     */
    private function countVariants(
        string $variantDir,
        int $max,
        bool $sweep,
    ): int {
        $count = 0;

        foreach (new FilesystemIterator($variantDir) as $marker) {
            /** @var SplFileInfo $marker */
            if (
                $sweep
                && !$this->isLiveVariant($marker)
            ) {
                continue;
            }

            if (++$count >= $max) {
                break;
            }
        }

        return $count;
    }

    /**
     * Decide whether a variant marker still stands for a live page, deleting the marker (and the
     * page, when it is expired or unreadable) otherwise.
     *
     * A marker's mtime records the page's expiry, so a marker dated in the future is live without
     * reading the page. A marker dated in the past is either really expired or was written before
     * expiry tracking (its mtime is then its creation time), so the page is read to tell which.
     *
     * @throws ConfigNotFoundException
     */
    private function isLiveVariant(
        SplFileInfo $marker,
    ): bool {
        $hash = $marker->getFilename();
        $pagePath = $this->pagePath($hash);

        if (
            preg_match(self::HASH_PATTERN, $hash) !== 1
            || !file_exists($pagePath)
        ) {
            unlink($marker->getPathname(), StreamContext::silent());

            return false;
        }

        $now = $this->clock->now()->getTimestamp();

        if ($marker->getMTime() >= $now) {
            return true;
        }

        $expiresAt = $this->readExpiry($pagePath);

        if (
            $expiresAt !== false
            && (
                $expiresAt === null
                || $expiresAt >= $now
            )
        ) {
            touch($marker->getPathname(), $expiresAt ?? self::NEVER_EXPIRES);

            return true;
        }

        unlink($pagePath, StreamContext::silent());
        unlink($marker->getPathname(), StreamContext::silent());

        return false;
    }

    /**
     * The expiry timestamp stored in a page file, null when it never expires, false when the file
     * is unreadable or malformed.
     */
    private function readExpiry(
        string $pagePath,
    ): int|false|null {
        $content = file_get_contents($pagePath, context: StreamContext::silent());
        $data = $content === false
            ? false
            : unserialize($content, ['allowed_classes' => false]);

        if (
            !is_array($data)
            || !array_key_exists('expires_at', $data)
            || !(
                $data['expires_at'] === null
                || is_int($data['expires_at'])
            )
        ) {
            return false;
        }

        return $data['expires_at'];
    }

    /**
     * Purge the GET entry for the URL over both http and https.
     *
     * An absolute URL purges its own host; a relative URL purges every exact (non-wildcard)
     * host listed in page-cache.trusted_hosts.
     *
     * @throws ConfigNotFoundException|PageCacheException
     */
    public function purgeUrl(
        string $url,
    ): bool {
        $parsed = $this->parsePurgeUrl($url);

        if ($parsed === null) {
            return false;
        }

        $path = $parsed->getPath();
        $query = CacheKey::normalizeQuery($parsed->getQuery() ?? '');
        $hosts = $this->purgeHosts($url, $this->namedHost($parsed));
        $success = true;

        foreach ($hosts as $host) {
            foreach (['http', 'https'] as $scheme) {
                $key = new CacheKey(
                    method: 'GET',
                    scheme: $scheme,
                    host: CacheKey::normalizeHost($host, $scheme),
                    path: $path,
                    query: $query,
                );
                $filePath = $this->pagePath($key->hash());

                if (
                    file_exists($filePath)
                    && !unlink($filePath, StreamContext::silent())
                ) {
                    $success = false;
                }
            }
        }

        return $success;
    }

    /**
     * Read the URL as a browser would. A path is read against a base on a host that cannot exist.
     */
    private function parsePurgeUrl(
        string $url,
    ): ?Url {
        $absolute = Url::parse($url);

        if (
            $absolute !== null
            && in_array($absolute->getScheme(), ['http', 'https'], true)
        ) {
            return $absolute;
        }

        // "localhost:8000/x" reads as scheme "localhost"; it is a host:port.
        return Url::parse(
            $absolute === null ? $url : '//' . $url,
            new Url('https://' . self::PURGE_BASE_HOST . '/'),
        );
    }

    /**
     * The host and port the URL names, or null when it is a path.
     */
    private function namedHost(
        Url $parsed,
    ): ?string {
        $host = $parsed->getAsciiHost();

        if ($host === self::PURGE_BASE_HOST) {
            return null;
        }

        return $parsed->getPort() === null ? $host : $host . ':' . $parsed->getPort();
    }

    /**
     * @return array<string>
     *
     * @throws ConfigNotFoundException|PageCacheException
     */
    private function purgeHosts(
        string $url,
        ?string $namedHost,
    ): array {
        if ($namedHost !== null) {
            return [$namedHost];
        }

        $hosts = array_values(array_filter(
            $this->pageCache->trustedHosts(),
            static fn (string $host): bool => strpbrk($host, '*?[') === false,
        ));

        if ($hosts === []) {
            throw PageCacheException::purgeUrlWithoutHost($url);
        }

        return $hosts;
    }

    /**
     * Delete every page carrying the tag, then the tag's marker directory.
     *
     * @throws ConfigNotFoundException
     */
    public function purgeTag(
        string $tag,
    ): bool {
        $success = $this->purgeLegacyTagIndex($tag);
        $tagDir = $this->tagDir($tag);

        if (!is_dir($tagDir)) {
            return $success;
        }

        foreach (new FilesystemIterator($tagDir) as $marker) {
            /** @var SplFileInfo $marker */
            $this->deletePage($marker->getFilename());

            if (
                !unlink($marker->getPathname(), StreamContext::silent())
                && file_exists($marker->getPathname())
            ) {
                $success = false;
            }
        }

        rmdir($tagDir, StreamContext::silent());

        return $success;
    }

    /**
     * Purge a serialized tag index written by earlier versions of this driver, so pages cached
     * before an upgrade are still purged by tag.
     *
     * @throws ConfigNotFoundException
     */
    private function purgeLegacyTagIndex(
        string $tag,
    ): bool {
        $indexPath = $this->tagsDir() . '/' . hash('xxh128', $tag) . '.tag';

        if (!file_exists($indexPath)) {
            return true;
        }

        $content = file_get_contents($indexPath, context: StreamContext::silent());
        $decoded = (is_string($content) && $content !== '')
            ? unserialize($content, ['allowed_classes' => false])
            : [];

        foreach (is_array($decoded) ? $decoded : [] as $hash) {
            if (is_string($hash)) {
                $this->deletePage($hash);
            }
        }

        return unlink($indexPath, StreamContext::silent())
            || !file_exists($indexPath);
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function deletePage(
        string $hash,
    ): void {
        if (preg_match(self::HASH_PATTERN, $hash) !== 1) {
            return;
        }

        $pagePath = $this->pagePath($hash);

        if (file_exists($pagePath)) {
            unlink($pagePath, StreamContext::silent());
        }
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function clear(): bool
    {
        $pagesDir = $this->pagesDir();

        if (is_dir($pagesDir)) {
            foreach (glob($pagesDir . '/*.cache') ?: [] as $file) {
                unlink($file, StreamContext::silent());
            }
        }

        $this->clearMarkerDirectories($this->tagsDir());
        $this->clearMarkerDirectories($this->variantsDir());

        return true;
    }

    /**
     * Remove the marker directories (and legacy *.tag index files) under a tags or variants directory.
     */
    private function clearMarkerDirectories(
        string $dir,
    ): void {
        if (!is_dir($dir)) {
            return;
        }

        foreach (new FilesystemIterator($dir) as $entry) {
            /** @var SplFileInfo $entry */
            if (!$entry->isDir()) {
                unlink($entry->getPathname(), StreamContext::silent());

                continue;
            }

            foreach (new FilesystemIterator($entry->getPathname()) as $marker) {
                /** @var SplFileInfo $marker */
                unlink($marker->getPathname(), StreamContext::silent());
            }

            rmdir($entry->getPathname(), StreamContext::silent());
        }
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function resolvedPath(): string
    {
        return rtrim($this->paths->resolve($this->pageCache->path()), '/');
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function pagesDir(): string
    {
        return $this->resolvedPath() . '/pages';
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function pagePath(
        string $hash,
    ): string {
        return $this->pagesDir() . '/' . $hash . '.cache';
    }

    private function ensureDirectory(
        string $dir,
    ): void {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function tagsDir(): string
    {
        return $this->resolvedPath() . '/tags';
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function tagDir(
        string $tag,
    ): string {
        return $this->tagsDir() . '/' . hash('xxh128', $tag);
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function variantsDir(): string
    {
        return $this->resolvedPath() . '/variants';
    }

    /**
     * @throws RandomException
     */
    private function atomicWrite(
        string $path,
        string $content,
    ): void {
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));

        // Default error mode on purpose: a failed write must not break serving the page, so PHP's
        // warning stays. A partial page is never renamed into place.
        if (file_put_contents($tmp, $content) !== strlen($content)) {
            unlink($tmp, StreamContext::silent());

            return;
        }

        if (!rename($tmp, $path)) {
            unlink($tmp, StreamContext::silent());
        }
    }
}
