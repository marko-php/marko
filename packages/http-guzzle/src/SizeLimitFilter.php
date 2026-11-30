<?php

declare(strict_types=1);

namespace Marko\Http\Guzzle;

use php_user_filter;

/**
 * The write filter behind SizeLimitedSink. Its filter params are the sink it counts for.
 */
class SizeLimitFilter extends php_user_filter
{
    public const string NAME = 'marko.http.size_limit';

    public static function register(): void
    {
        if (!in_array(self::NAME, stream_get_filters(), true)) {
            stream_filter_register(self::NAME, self::class);
        }
    }

    public function onCreate(): bool
    {
        return $this->params instanceof SizeLimitedSink;
    }

    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     */
    public function filter(
        $in,
        $out,
        &$consumed,
        bool $closing,
    ): int {
        while ($bucket = stream_bucket_make_writeable($in)) {
            if (!$this->params->accept($bucket->datalen)) {
                // Consuming nothing makes the write come back short, which aborts the transfer.
                return PSFS_FEED_ME;
            }

            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
