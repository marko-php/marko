<?php

declare(strict_types=1);

namespace Marko\PageCache\Attributes;

use Attribute;
use Marko\PageCache\Contracts\CacheTagProviderInterface;
use Marko\PageCache\Exceptions\PageCacheException;

#[Attribute(Attribute::TARGET_METHOD)]
readonly class Cacheable
{
    private const string PLACEHOLDER_PATTERN = '/\{[^{}]+\}/';

    /**
     * @param array<string> $tags
     * @param int $ttlSeconds Seconds to cache the page; 0 falls back to page-cache.default_ttl
     * @param class-string<CacheTagProviderInterface>|null $provider
     * @param array<string> $query Query parameter names that vary the cached page; a request carrying any other parameter bypasses the cache
     *
     * @throws PageCacheException
     */
    public function __construct(
        public int $ttlSeconds,
        public array $tags = [],
        public ?string $provider = null,
        public array $query = [],
    ) {
        if ($ttlSeconds < 0) {
            throw PageCacheException::negativeTtl($ttlSeconds);
        }

        foreach ($tags as $tag) {
            if (
                is_string($tag)
                && preg_match(self::PLACEHOLDER_PATTERN, $tag) === 1
            ) {
                throw PageCacheException::tagPlaceholder($tag);
            }
        }

        foreach ($query as $param) {
            if (
                !is_string($param)
                || $param === ''
            ) {
                throw PageCacheException::invalidQueryParam($param);
            }
        }
    }
}
