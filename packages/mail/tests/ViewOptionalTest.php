<?php

declare(strict_types=1);

describe('marko/view is optional for marko/mail', function (): void {
    it('lists marko/view as a suggestion, not a requirement', function (): void {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($composer['require'])->not->toHaveKey('marko/view')
            ->and($composer['suggest'])->toHaveKey('marko/view')
            ->and($composer['require-dev'])->toHaveKey('marko/view');
    });
});
