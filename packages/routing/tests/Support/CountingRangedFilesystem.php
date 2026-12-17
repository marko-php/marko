<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Support;

use Marko\Filesystem\Contracts\RangedReadInterface;

/**
 * A disk with ranged reads that never goes through readStream() for them.
 */
class CountingRangedFilesystem extends CountingFilesystem implements RangedReadInterface
{
    /**
     * @return iterable<string>
     */
    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        return $this->inner->readRange($path, $offset, $length);
    }
}
