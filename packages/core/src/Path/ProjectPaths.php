<?php

declare(strict_types=1);

namespace Marko\Core\Path;

/**
 * Provides standard project directory paths.
 *
 * Centralizes path resolution so all framework components
 * use consistent paths. Defaults to getcwd() as base path,
 * which works for both CLI and web contexts.
 */
readonly class ProjectPaths
{
    public string $base;

    public string $vendor;

    public string $modules;

    public string $app;

    public string $config;

    public string $database;

    public function __construct(
        ?string $basePath = null,
    ) {
        $this->base = $basePath ?? getcwd();
        $this->vendor = $this->base . '/vendor';
        $this->modules = $this->base . '/modules';
        $this->app = $this->base . '/app';
        $this->config = $this->base . '/config';
        $this->database = $this->base . '/database';
    }

    /**
     * Resolve a path against the project root.
     *
     * Absolute paths (see isAbsolute()) are returned unchanged; relative
     * paths are joined onto the base path. Use this instead of getcwd():
     * FPM, CGI and mod_php chdir into public/ before running the front controller.
     */
    public function resolve(
        string $path,
    ): string {
        if (self::isAbsolute($path)) {
            return $path;
        }

        return $this->base . '/' . $path;
    }

    /**
     * Whether a path is absolute on any supported platform.
     *
     * Recognizes Unix paths ('/var/cache'), Windows drive paths ('C:\cache'
     * or 'C:/cache') and UNC paths ('\\server\share'). A drive-relative path
     * such as 'C:cache' is not absolute.
     */
    public static function isAbsolute(
        string $path,
    ): bool {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * The project's public/ directory, normalized for lexical comparison.
     */
    public function publicDirectory(): string
    {
        return self::normalize($this->base . '/public');
    }

    /**
     * Whether a configured path is the public/ directory or inside it.
     *
     * Pass the raw, unresolved configured path: it is resolved against the
     * project root here. Stream paths ("://") are never inside. The check is
     * lexical (no realpath), so it works before the directory exists.
     */
    public function isInsidePublicDirectory(
        string $path,
    ): bool {
        if (str_contains($path, '://')) {
            return false;
        }

        $normalized = self::normalize($this->resolve($path));
        $publicDirectory = $this->publicDirectory();

        return $normalized === $publicDirectory
            || str_starts_with($normalized, $publicDirectory . '/');
    }

    /**
     * Collapse "." and ".." segments and duplicate slashes lexically, without
     * touching the filesystem, so a path can be compared before it exists.
     * Always returns a path starting with "/" and does not handle backslashes:
     * use it for comparison only, never to build a path to open.
     */
    public static function normalize(
        string $path,
    ): string {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if (
                $segment === ''
                || $segment === '.'
            ) {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return '/' . implode('/', $segments);
    }
}
