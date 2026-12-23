<?php

declare(strict_types=1);

describe('upgrade-marko skill', function (): void {
    it('ships the upgrade-marko skill with valid frontmatter', function (): void {
        $skillPath = dirname(__DIR__, 3) . '/plugins/marko-skills/skills/upgrade-marko/SKILL.md';

        expect(file_exists($skillPath))->toBeTrue();

        $matched = preg_match('/\A---\n(.*?)\n---\n/s', (string) file_get_contents($skillPath), $frontmatter);

        expect($matched)->toBe(1)
            ->and($frontmatter[1])
            ->toMatch('/^name: upgrade-marko$/m')
            ->toMatch('/^description: >\n\s+\S/m');
    });
});
