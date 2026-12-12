<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class T037ContractHolder
{
    public function __construct(
        public ?T037Contract $contract = null,
    ) {}
}
