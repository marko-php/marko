<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use Marko\Core\Id\UuidGeneratorInterface;
use Marko\Testing\Exceptions\AssertionFailedException;

/**
 * A UUID generator that returns known values.
 */
class FakeUuidGenerator implements UuidGeneratorInterface
{
    private readonly int $given;

    private int $generated = 0;

    /**
     * @param list<string>|null $uuids UUIDs returned in order; null returns a fixed sequence
     */
    public function __construct(
        private ?array $uuids = null,
    ) {
        $this->given = count($uuids ?? []);
    }

    /**
     * @throws AssertionFailedException When every queued UUID has been returned
     */
    public function generate(): string
    {
        if ($this->uuids === null) {
            return sprintf('00000000-0000-4000-8000-%012x', ++$this->generated);
        }

        if ($this->uuids === []) {
            $noun = $this->given === 1 ? 'UUID' : 'UUIDs';

            throw new AssertionFailedException(
                message: "No UUID left to generate: FakeUuidGenerator was given $this->given $noun and all were used.",
                context: 'While answering FakeUuidGenerator::generate()',
                suggestion: 'Pass one UUID per expected call: new FakeUuidGenerator(uuids: [...]), or pass null for a fixed sequence.',
            );
        }

        return array_shift($this->uuids);
    }
}
