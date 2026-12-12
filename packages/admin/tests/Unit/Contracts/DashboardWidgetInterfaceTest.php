<?php

declare(strict_types=1);

use Marko\Admin\Contracts\DashboardWidgetInterface;

it('defines DashboardWidgetInterface with only a render method', function (): void {
    $reflection = new ReflectionClass(DashboardWidgetInterface::class);

    expect($reflection->isInterface())->toBeTrue()
        ->and(array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            $reflection->getMethods(),
        ))->toBe(['render'])
        ->and($reflection->getMethod('render')->getReturnType()?->getName())->toBe('string');
});
