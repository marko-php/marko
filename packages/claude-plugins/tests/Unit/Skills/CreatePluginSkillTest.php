<?php

declare(strict_types=1);

describe('create-plugin skill', function (): void {
    beforeEach(function (): void {
        $this->skillRoot = dirname(__DIR__, 3) . '/plugins/marko-skills/skills/create-plugin';
        $this->skillPath = $this->skillRoot . '/SKILL.md';
        $this->skillContent = file_exists($this->skillPath) ? file_get_contents($this->skillPath) : '';
    });

    it(
        'SKILL.md frontmatter has name "create-plugin" and a description with concrete trigger examples (e.g., "add a plugin for X", "intercept Y method", "extend Z class behavior")',
        function (): void {
            expect(file_exists($this->skillPath))->toBeTrue()
                ->and($this->skillContent)->toContain('name: create-plugin')
                // Description must be "pushy" with concrete trigger examples
                ->and($this->skillContent)->toContain('add a plugin')
                ->and($this->skillContent)->toContain('intercept')
                ->and($this->skillContent)->toContain('extend');
        },
    );

    it('SKILL.md is under 500 lines', function (): void {
        $lineCount = file_exists($this->skillPath) ? count(file($this->skillPath)) : 0;

        expect(file_exists($this->skillPath))->toBeTrue()
            ->and($lineCount)->toBeLessThan(500);
    });

    it('SKILL.md contains the anti-pattern directive forbidding inference from sibling plugins', function (): void {
        expect($this->skillContent)->toContain('Do not inspect existing plugins in this project');
    });

    it('SKILL.md contains the LSP verification gate directive', function (): void {
        expect($this->skillContent)->toContain('marko-lsp')
            ->and($this->skillContent)->toContain('find_plugins_targeting');
    });

    it(
        'SKILL.md correctly distinguishes Before vs After plugin types per architecture.md (no around plugins; use Preference for total replacement)',
        function (): void {
            expect($this->skillContent)->toContain('#[Before]')
                ->and($this->skillContent)->toContain('#[After]')
                ->and($this->skillContent)->not->toContain('Around')
                ->and($this->skillContent)->toContain('Preference');
        },
    );

    it(
        'SKILL.md instructs the agent to copy templates from assets/ rather than inlining file content',
        function (): void {
            expect($this->skillContent)->toContain('assets/')
                ->and($this->skillContent)->toContain('PluginClass.php.tmpl')
                ->and($this->skillContent)->toContain('PluginTest.php.tmpl');
        },
    );

    it('ships a plugin template with plain Before and After attributes', function (): void {
        $tmplPath = $this->skillRoot . '/assets/PluginClass.php.tmpl';
        $content = file_exists($tmplPath) ? file_get_contents($tmplPath) : '';

        expect(file_exists($tmplPath))->toBeTrue()
            ->and($content)->toContain('#[Plugin')
            ->toContain('#[Before]')
            ->toContain('#[After]')
            ->not->toContain('#[Before(')
            ->not->toContain('#[After(');
    });

    it('ships no plugin template or skill that uses sortOrder', function (): void {
        $skillsRoot = dirname($this->skillRoot);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($skillsRoot, FilesystemIterator::SKIP_DOTS),
        );
        $scanned = [];
        $offenders = [];

        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($skillsRoot) + 1);
            $scanned[] = $path;

            if (preg_match('/sort[\s_-]*order/i', file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $path;
            }
        }

        sort($offenders);

        expect($scanned)->toContain('create-plugin/SKILL.md', 'create-plugin/assets/PluginClass.php.tmpl')
            ->and($offenders)->toBeEmpty();
    });

    it('shows an order list with the OtherPlugins marker in the create-plugin skill', function (): void {
        expect($this->skillContent)->toContain('### Order')
            ->toContain('use Marko\Core\Plugin\OtherPlugins;')
            ->toContain("'plugins' => [")
            ->toContain("'before' => [")
            ->toContain('OtherPlugins::class,')
            ->toContain('exactly once')
            ->toContain('module.php')
            ->toContain('An order list for it goes there');
    });

    it('PluginClass.php.tmpl includes strict_types=1 declaration', function (): void {
        $tmplPath = $this->skillRoot . '/assets/PluginClass.php.tmpl';
        $content = file_exists($tmplPath) ? file_get_contents($tmplPath) : '';

        expect(file_exists($tmplPath))->toBeTrue()
            ->and($content)->toContain('declare(strict_types=1)');
    });

    it(
        'SKILL.md explains that the first parameter of a plugin method may be marked #[Subject] to receive the intercepted instance',
        function (): void {
            expect($this->skillContent)->toContain('Getting the intercepted instance')
                ->toContain('use Marko\Core\Attributes\Subject;')
                ->toContain('#[Subject]')
                ->toContain('first parameter');
        },
    );

    it('SKILL.md warns that calling the hooked method on the subject recurses', function (): void {
        expect($this->skillContent)->toContain('intercepted again')
            ->toContain('never call the hooked method')
            ->toContain('recurses');
    });

    it('PluginClass.php.tmpl shows the optional #[Subject] first parameter', function (): void {
        $tmplPath = $this->skillRoot . '/assets/PluginClass.php.tmpl';
        $content = file_exists($tmplPath) ? file_get_contents($tmplPath) : '';

        expect(file_exists($tmplPath))->toBeTrue()
            ->and($content)->toContain('#[Subject] {{TargetClass}} $subject');
    });

    it(
        'the original SKILL.md at packages/devai/resources/ai/skills/marko-create-plugin/ is deleted',
        function (): void {
            $originalPath = dirname(__DIR__, 4) . '/devai/resources/ai/skills/marko-create-plugin/SKILL.md';

            expect(file_exists($originalPath))->toBeFalse();
        },
    );
});
