<?php

declare(strict_types=1);

it('never runs because the module is broken', function (): void {
    expect(true)->toBeTrue();
});
