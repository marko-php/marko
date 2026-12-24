<?php

declare(strict_types=1);

namespace Marko\Filesystem\Values;

use Marko\Filesystem\Exceptions\UploadException;

/**
 * Server-side state of one direct upload. The app keeps it (session, database)
 * and never takes it from the client.
 */
readonly class UploadSession
{
    /**
     * @throws UploadException When size or part size is below 1 byte
     */
    public function __construct(
        public string $path,
        public string $id,
        public int $size,
        public int $partSize,
    ) {
        if ($size < 1) {
            throw UploadException::invalidSize(field: 'size', value: $size);
        }

        if ($partSize < 1) {
            throw UploadException::invalidSize(field: 'part size', value: $partSize);
        }
    }

    public function partCount(): int
    {
        return intdiv($this->size - 1, $this->partSize) + 1;
    }

    /**
     * @throws UploadException When the part number is outside 1 to partCount()
     */
    public function partLength(
        int $partNumber,
    ): int {
        if (
            $partNumber < 1
            || $partNumber > $this->partCount()
        ) {
            throw UploadException::invalidPartNumber(partNumber: $partNumber, partCount: $this->partCount());
        }

        if ($partNumber < $this->partCount()) {
            return $this->partSize;
        }

        return $this->size - ($this->partCount() - 1) * $this->partSize;
    }
}
