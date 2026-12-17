<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

class AttributeBuiltPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function afterGetLabel(
        string $result,
    ): string {
        return $result . '+plugin';
    }
}
