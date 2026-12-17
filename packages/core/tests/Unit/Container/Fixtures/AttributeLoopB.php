<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

#[AttributeNeeds(AttributeLoopA::class)]
class AttributeLoopB {}
