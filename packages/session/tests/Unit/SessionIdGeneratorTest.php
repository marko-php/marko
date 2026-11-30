<?php

declare(strict_types=1);

use Marko\Session\SessionIdGenerator;

it('generates a 32-character lowercase hexadecimal session id', function (): void {
    $id = (new SessionIdGenerator())->generate();

    expect($id)->toMatch('/^[0-9a-f]{32}$/');
});

it('generates a different session id on every call', function (): void {
    $generator = new SessionIdGenerator();

    expect($generator->generate())->not->toBe($generator->generate());
});
