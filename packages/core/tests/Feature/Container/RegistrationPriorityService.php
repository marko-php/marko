<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Feature\Container;

class RegistrationPriorityService implements RegistrationPriorityServiceInterface
{
    public function __construct(
        private readonly string $label = 'plain',
    ) {}

    public function name(): string
    {
        return $this->label;
    }
}
