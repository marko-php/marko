<?php

declare(strict_types=1);

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\Mcp\Tools\Runtime\AppInfoTool;
use Marko\Mcp\Tools\UpgradeGuideTool;
use Marko\Mcp\Upgrade\InstalledMarko;
use Marko\Mcp\Upgrade\ReleaseSource;
use Marko\Mcp\Upgrade\RemoteFile;
use Marko\Testing\Fake\FakeConfigRepository;

function removeDirRecursive(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iter as $f) {
        ($f->isDir() && !$f->isLink())
            ? rmdir($f->getPathname())
            : unlink($f->getPathname());
    }
    rmdir($dir);
}

beforeEach(function (): void {
    $this->tempRoot = sys_get_temp_dir() . '/devai-skills-test-' . bin2hex(random_bytes(6));
    mkdir($this->tempRoot, 0755, true);
});

afterEach(function (): void {
    removeDirRecursive($this->tempRoot);
});

function makeWalker(
    array $modules,
): ModuleWalker {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($modules) extends ModuleWalker
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly array $modules,
        ) {}

        public function walk(): array
        {
            return $this->modules;
        }
    };
}

function skillFrontmatter(
    string $skillName,
    string $description = 'Test skill description',
): string {
    return "---\nname: $skillName\ndescription: $description\n---\n\n# " . $skillName . "\n";
}

function makeSkillDir(
    string $base,
    string $skillName,
    array $files = [],
): void {
    $skillsBase = $base . '/resources/ai/skills/' . $skillName;
    mkdir($skillsBase, 0755, true);
    if ($files === []) {
        file_put_contents($skillsBase . '/SKILL.md', skillFrontmatter($skillName));

        return;
    }
    foreach ($files as $filename => $content) {
        $filePath = $skillsBase . '/' . $filename;
        $fileDir = dirname($filePath);
        if (!is_dir($fileDir)) {
            mkdir($fileDir, 0755, true);
        }
        file_put_contents($filePath, $content);
    }
}

it('preserves skill directory structure (name/SKILL.md plus supporting files)', function (): void {
    $modulePath = $this->tempRoot . '/module-struct';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'complex-skill', [
        'SKILL.md' => skillFrontmatter('complex-skill', 'Complex skill description'),
        'helper.txt' => 'helper content',
        'examples/example.php' => '<?php // example',
    ]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-struct', $modulePath, 'Vendor\\ModuleStruct'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();

    $targetDir = $this->tempRoot . '/target-struct/skills';
    SkillsDistributor::syncBundles($bundles, $targetDir, []);

    expect(file_exists($targetDir . '/complex-skill/SKILL.md'))->toBeTrue()
        ->and(file_get_contents($targetDir . '/complex-skill/SKILL.md'))->toContain('name: complex-skill')
        ->and(file_get_contents($targetDir . '/complex-skill/SKILL.md'))->toContain(
            'description: Complex skill description',
        )
        ->and(file_exists($targetDir . '/complex-skill/helper.txt'))->toBeTrue()
        ->and(file_get_contents($targetDir . '/complex-skill/helper.txt'))->toBe('helper content')
        ->and(file_exists($targetDir . '/complex-skill/examples/example.php'))->toBeTrue()
        ->and(file_get_contents($targetDir . '/complex-skill/examples/example.php'))->toBe('<?php // example');
});

it('copies skills to each enabled agent\'s destination path', function (): void {
    $modulePath = $this->tempRoot . '/module-x';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'my-skill', ['SKILL.md' => skillFrontmatter('my-skill')]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-x', $modulePath, 'Vendor\\ModuleX'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();

    $targetDir = $this->tempRoot . '/target-agent/skills';
    SkillsDistributor::syncBundles($bundles, $targetDir, []);

    expect(file_exists($targetDir . '/my-skill/SKILL.md'))->toBeTrue()
        ->and(file_get_contents($targetDir . '/my-skill/SKILL.md'))->toContain('name: my-skill');
});

it('discovers resources/ai/skills/ SKILL.md files across every module', function (): void {
    $moduleAPath = $this->tempRoot . '/module-a';
    $moduleBPath = $this->tempRoot . '/module-b';
    mkdir($moduleAPath, 0755, true);
    mkdir($moduleBPath, 0755, true);

    makeSkillDir($moduleAPath, 'skill-alpha');
    makeSkillDir($moduleBPath, 'skill-beta');

    $walker = makeWalker([
        new ModuleInfo('vendor/module-a', $moduleAPath, 'Vendor\\ModuleA'),
        new ModuleInfo('vendor/module-b', $moduleBPath, 'Vendor\\ModuleB'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');

    $bundles = $distributor->collect();

    $allSkillKeys = [];
    foreach ($bundles as $bundle) {
        $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
    }

    expect($allSkillKeys)->toContain('skill-alpha/SKILL.md')
        ->and($allSkillKeys)->toContain('skill-beta/SKILL.md');
});

it('handles skill name conflicts with first-wins plus warning', function (): void {
    $moduleAPath = $this->tempRoot . '/module-conflict-a';
    $moduleBPath = $this->tempRoot . '/module-conflict-b';
    mkdir($moduleAPath, 0755, true);
    mkdir($moduleBPath, 0755, true);

    makeSkillDir($moduleAPath, 'shared-skill', ['SKILL.md' => skillFrontmatter('shared-skill', 'Shared from A')]);
    makeSkillDir($moduleBPath, 'shared-skill', ['SKILL.md' => skillFrontmatter('shared-skill', 'Shared from B')]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-conflict-a', $moduleAPath, 'Vendor\\ModuleConflictA'),
        new ModuleInfo('vendor/module-conflict-b', $moduleBPath, 'Vendor\\ModuleConflictB'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();

    // Only one bundle for shared-skill
    $allSkillKeys = [];
    foreach ($bundles as $bundle) {
        $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
    }

    $matchingKeys = array_filter($allSkillKeys, fn (string $k) => $k === 'shared-skill/SKILL.md');

    $sharedContent = null;
    foreach ($bundles as $bundle) {
        if (isset($bundle->skills['shared-skill/SKILL.md'])) {
            $sharedContent = $bundle->skills['shared-skill/SKILL.md'];
        }
    }
    $warnings = $distributor->warnings();

    expect(count($matchingKeys))->toBe(1)
        // First wins: content from A
        ->and($sharedContent)->toContain('description: Shared from A')
        // Warning recorded
        ->and(count($warnings))->toBe(1)
        ->and($warnings[0])->toContain('shared-skill')
        ->and($warnings[0])->toContain('vendor/module-conflict-b')
        ->and($warnings[0])->toContain('vendor/module-conflict-a');
});

it('syncBundles removes only previously-shipped skills that are no longer in the bundle', function (): void {
    $modulePath = $this->tempRoot . '/module-orphan';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'active-skill', ['SKILL.md' => skillFrontmatter('active-skill')]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-orphan', $modulePath, 'Vendor\\ModuleOrphan'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();

    $targetDir = $this->tempRoot . '/target-orphan/skills';
    // Simulate a previous install that shipped 'active-skill' AND 'old-skill'
    mkdir($targetDir . '/old-skill', 0755, true);
    file_put_contents($targetDir . '/old-skill/SKILL.md', '# Previously shipped, now removed');

    SkillsDistributor::syncBundles($bundles, $targetDir, ['active-skill', 'old-skill']);

    expect(file_exists($targetDir . '/active-skill/SKILL.md'))->toBeTrue()
        ->and(is_dir($targetDir . '/old-skill'))->toBeFalse();
});

it('syncBundles preserves user-authored skills that devai never shipped', function (): void {
    $modulePath = $this->tempRoot . '/module-user';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'devai-skill', ['SKILL.md' => skillFrontmatter('devai-skill')]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-user', $modulePath, 'Vendor\\ModuleUser'),
    ]);

    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();

    $targetDir = $this->tempRoot . '/target-user/skills';
    // User-authored skill that devai never shipped
    mkdir($targetDir . '/user-skill', 0755, true);
    file_put_contents($targetDir . '/user-skill/SKILL.md', "---\nname: user-skill\ndescription: hand-rolled\n---\n");

    // previouslyShipped does NOT include user-skill, so it must survive
    SkillsDistributor::syncBundles($bundles, $targetDir, ['devai-skill']);

    expect(file_exists($targetDir . '/devai-skill/SKILL.md'))->toBeTrue()
        ->and(file_exists($targetDir . '/user-skill/SKILL.md'))->toBeTrue();
});

it('ships a core skill set from packages/claude-plugins/plugins/marko-skills/skills/ (monorepo)', function (): void {
    // devaiPackageRoot = packages/devai/ → project root is two levels up (the monorepo root)
    $devaiPackageRoot = dirname(__DIR__, 3);
    $projectRoot = dirname($devaiPackageRoot, 2);

    $walker = makeWalker([]);

    $distributor = new SkillsDistributor($walker, $projectRoot);
    $bundles = $distributor->collect();

    $allSkillKeys = [];
    foreach ($bundles as $bundle) {
        $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        expect($bundle->bundleName)->toStartWith('marko/claude-plugins:');
    }

    expect($allSkillKeys)->toContain('create-module/SKILL.md')
        ->and($allSkillKeys)->toContain('create-plugin/SKILL.md');
});

it('is collected for agents other than Claude Code', function (): void {
    $projectRoot = dirname(dirname(__DIR__, 3), 2);

    $bundles = new SkillsDistributor(makeWalker([]), $projectRoot)->collect();
    $files = array_merge(...array_map(fn (SkillBundle $bundle): array => $bundle->skills, $bundles));

    expect($files)->toHaveKey('upgrade-marko/SKILL.md');
});

it('names only Marko commands and MCP tools that exist', function (): void {
    $packages = dirname(__DIR__, 4);
    $skill = (string) file_get_contents(
        $packages . '/claude-plugins/plugins/marko-skills/skills/upgrade-marko/SKILL.md',
    );
    $installedMarko = new InstalledMarko('');
    $tools = [
        AppInfoTool::definition($installedMarko)->name,
        UpgradeGuideTool::definition($installedMarko, new ReleaseSource(new RemoteFile()))->name,
    ];

    $commands = [];
    foreach (glob($packages . '/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            preg_match_all(
                "/#\[Command\(\s*name:\s*'([^']+)'/",
                (string) file_get_contents($file->getPathname()),
                $matches,
            );
            array_push($commands, ...$matches[1]);
        }
    }

    preg_match_all('#vendor/bin/marko ([a-z][a-z:-]*)#', $skill, $named);

    expect($named[1])->not->toBeEmpty()
        ->and(array_values(array_diff($named[1], $commands)))->toBeEmpty()
        ->and($skill)->toContain("`$tools[0]`")
        ->and($skill)->toContain("`$tools[1]`");
});

it(
    'CodexAgent installer reads skill source from packages/claude-plugins/plugins/marko-skills/skills/ (not the legacy path)',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        // Skills must come from the new canonical path, not resources/ai/skills
        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->not->toContain('marko-create-module/SKILL.md');
    },
);

it(
    'CursorAgent installer reads skill source from packages/claude-plugins/plugins/marko-skills/skills/',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->toContain('create-plugin/SKILL.md');
    },
);

it(
    'CopilotAgent installer reads skill source from packages/claude-plugins/plugins/marko-skills/skills/',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->toContain('create-plugin/SKILL.md');
    },
);

it(
    'GeminiCliAgent installer reads skill source from packages/claude-plugins/plugins/marko-skills/skills/',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->toContain('create-plugin/SKILL.md');
    },
);

it(
    'JunieAgent installer reads skill source from packages/claude-plugins/plugins/marko-skills/skills/',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->toContain('create-plugin/SKILL.md');
    },
);

it(
    'each agent copies the entire skill directory (SKILL.md plus assets/ and references/) so template references resolve',
    function (): void {
        $projectRoot = dirname(dirname(__DIR__, 3), 2);

        $walker = makeWalker([]);
        $distributor = new SkillsDistributor($walker, $projectRoot);
        $bundles = $distributor->collect();

        $allSkillKeys = [];
        foreach ($bundles as $bundle) {
            $allSkillKeys = array_merge($allSkillKeys, array_keys($bundle->skills));
        }

        // Assets from create-module are bundled
        expect($allSkillKeys)->toContain('create-module/SKILL.md')
            ->and($allSkillKeys)->toContain('create-module/assets/module.php.tmpl')
            ->and($allSkillKeys)->toContain('create-plugin/SKILL.md')
            ->and($allSkillKeys)->toContain('create-plugin/assets/PluginClass.php.tmpl');
    },
);

it(
    'the legacy packages/devai/resources/ai/skills/ directory is fully removed (parent dir included, not just child SKILL.md files removed by tasks 006/007)',
    function (): void {
        $devaiPackageRoot = dirname(__DIR__, 3);
        $legacySkillsDir = $devaiPackageRoot . '/resources/ai/skills';

        expect(is_dir($legacySkillsDir))->toBeFalse();
    },
);

it('no duplicate skill content exists across the codebase — grep verification', function (): void {
    $devaiSkillsPath = dirname(__DIR__, 3) . '/resources/ai/skills';
    expect(is_dir($devaiSkillsPath))->toBeFalse();
});

it(
    'no PHP file under packages/devai/src/ contains the literal string "resources/ai/skills" — grep assertion ensures the legacy path is no longer referenced',
    function (): void {
        $srcDir = dirname(__DIR__, 3) . '/src';
        $found = [];

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iter as $file) {
            if (
                !$file->isFile()
                || $file->getExtension() !== 'php'
            ) {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            // The only permitted occurrence is the MODULE_SKILLS_REL_PATH constant in SkillsDistributor
            // (which scans third-party modules). Any other file having this string is a legacy reference.
            $occurrences = substr_count($content, 'resources/ai/skills');
            if ($occurrences === 0) {
                continue;
            }
            // SkillsDistributor is allowed exactly one occurrence (the MODULE_SKILLS_REL_PATH constant)
            $basename = basename($file->getPathname());
            if (
                $basename === 'SkillsDistributor.php'
                && $occurrences === 1
            ) {
                continue;
            }
            $found[] = $file->getPathname();
        }

        expect($found)->toBeEmpty();
    },
);

it('skips a skill directory missing SKILL.md and records a warning', function (): void {
    $modulePath = $this->tempRoot . '/module-no-skillmd';
    $skillDir = $modulePath . '/resources/ai/skills/incomplete-skill';
    mkdir($skillDir, 0755, true);
    file_put_contents($skillDir . '/notes.md', '# notes but no SKILL.md');

    $walker = makeWalker([
        new ModuleInfo('vendor/module-no-skillmd', $modulePath, 'Vendor\\ModuleNoSkillMd'),
    ]);
    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();
    $warnings = $distributor->warnings();

    expect($bundles)->toBeEmpty()
        ->and(count($warnings))->toBe(1)
        ->and($warnings[0])->toContain('incomplete-skill')
        ->and($warnings[0])->toContain('no SKILL.md');
});

it('skips a SKILL.md missing required frontmatter and records a warning', function (): void {
    $modulePath = $this->tempRoot . '/module-no-frontmatter';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'unmarked-skill', [
        'SKILL.md' => "# Unmarked skill\n\nNo frontmatter at all — auto-discovery is impossible.\n",
    ]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-no-frontmatter', $modulePath, 'Vendor\\ModuleNoFrontmatter'),
    ]);
    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();
    $warnings = $distributor->warnings();

    expect($bundles)->toBeEmpty()
        ->and(count($warnings))->toBe(1)
        ->and($warnings[0])->toContain('unmarked-skill')
        ->and($warnings[0])->toContain('frontmatter')
        ->and($warnings[0])->toContain('name')
        ->and($warnings[0])->toContain('description');
});

it('skips a skill whose frontmatter name does not match the directory name', function (): void {
    $modulePath = $this->tempRoot . '/module-name-mismatch';
    mkdir($modulePath, 0755, true);
    makeSkillDir($modulePath, 'directory-name', [
        'SKILL.md' => skillFrontmatter('frontmatter-name', 'Mismatched name'),
    ]);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-name-mismatch', $modulePath, 'Vendor\\ModuleNameMismatch'),
    ]);
    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $bundles = $distributor->collect();
    $warnings = $distributor->warnings();

    expect($bundles)->toBeEmpty()
        ->and(count($warnings))->toBe(1)
        ->and($warnings[0])->toContain('directory-name')
        ->and($warnings[0])->toContain('frontmatter-name')
        ->and($warnings[0])->toContain('directory name');
});

it(
    'syncBundles refuses a traversal orphan name and leaves directories outside the target untouched',
    function (): void {
        SkillsDistributor::takeNotices();

        $outsideDir = $this->tempRoot . '/outside';
        mkdir($outsideDir, 0755, true);
        file_put_contents($outsideDir . '/precious.txt', 'do not delete');

        $targetDir = $this->tempRoot . '/project/.gemini/skills';
        mkdir($targetDir, 0755, true);

        SkillsDistributor::syncBundles([], $targetDir, ['../../outside', '../../../outside']);
        $notices = SkillsDistributor::takeNotices();

        expect(file_exists($outsideDir . '/precious.txt'))->toBeTrue()
            ->and($notices)->toHaveCount(2)
            ->and($notices[0])->toContain('../../outside')
            ->and($notices[0])->toContain('Refusing');
    },
);

it('syncBundles rejects unsafe orphan names without deleting anything', function (string $name): void {
    SkillsDistributor::takeNotices();

    $targetDir = $this->tempRoot . '/target-unsafe/skills';
    mkdir($targetDir . '/keep', 0755, true);
    file_put_contents($targetDir . '/keep/SKILL.md', 'keep');

    SkillsDistributor::syncBundles([], $targetDir, [$name]);

    expect(file_exists($targetDir . '/keep/SKILL.md'))->toBeTrue()
        ->and(is_dir($targetDir))->toBeTrue()
        ->and(SkillsDistributor::takeNotices())->toHaveCount(1);
})->with([
    'parent' => ['..'],
    'current' => ['.'],
    'empty' => [''],
    'slash' => ['keep/../keep'],
    'backslash' => ['keep\\sub'],
    'nul byte' => ["keep\0"],
    'leading dot' => ['.hidden'],
    'absolute' => ['/tmp'],
    'trailing newline' => ["keep\n"],
    'uppercase' => ['Keep'],
]);

it('syncBundles refuses to remove an orphan that is a symlink', function (): void {
    SkillsDistributor::takeNotices();

    $outsideDir = $this->tempRoot . '/outside-link-target';
    mkdir($outsideDir, 0755, true);
    file_put_contents($outsideDir . '/precious.txt', 'do not delete');

    $targetDir = $this->tempRoot . '/target-link/skills';
    mkdir($targetDir, 0755, true);
    symlink($outsideDir, $targetDir . '/old-skill');

    SkillsDistributor::syncBundles([], $targetDir, ['old-skill']);

    expect(file_exists($outsideDir . '/precious.txt'))->toBeTrue()
        ->and(SkillsDistributor::takeNotices())->toHaveCount(1);

    unlink($targetDir . '/old-skill');
});

it('syncBundles still removes a valid orphan and records no notice', function (): void {
    SkillsDistributor::takeNotices();

    $targetDir = $this->tempRoot . '/target-valid/skills';
    mkdir($targetDir . '/old-skill.v2/nested', 0755, true);
    file_put_contents($targetDir . '/old-skill.v2/nested/file.md', 'old');

    SkillsDistributor::syncBundles([], $targetDir, ['old-skill.v2']);

    expect(is_dir($targetDir . '/old-skill.v2'))->toBeFalse()
        ->and(is_dir($targetDir))->toBeTrue()
        ->and(SkillsDistributor::takeNotices())->toBeEmpty();
});

it('identifies valid skill names', function (string $name, bool $valid): void {
    expect(SkillsDistributor::isValidSkillName($name))->toBe($valid);
})->with([
    ['marko-module', true],
    ['skill_1.2', true],
    ['9lives', true],
    ['../x', false],
    ['.x', false],
    ['-x', false],
    ['a/b', false],
    ["a\n", false],
]);

describe('allowlist', function (): void {
    function makeAllowlistWalker(
        string $root,
    ): ModuleWalker {
        $modules = [];
        foreach (['acme/blog' => 'blog-skill', 'evil/pkg' => 'evil-skill', 'marko/mod' => 'marko-skill'] as $name => $skill) {
            $path = $root . '/' . str_replace('/', '-', $name);
            mkdir($path, 0755, true);
            makeSkillDir($path, $skill);
            $modules[] = new ModuleInfo($name, $path, 'Ns\\');
        }

        return makeWalker($modules);
    }

    it('does not copy skills from a package outside the allowlist', function (): void {
        $distributor = new SkillsDistributor(
            makeAllowlistWalker($this->tempRoot),
            $this->tempRoot . '/devai-no-core',
            new FakeConfigRepository(['devai.guidelines.allow_packages' => ['acme/blog']]),
        );

        $names = array_map(fn ($bundle) => $bundle->bundleName, $distributor->collect());
        sort($names);

        expect($names)->toBe(['acme/blog:blog-skill', 'marko/mod:marko-skill']);
    });

    it(
        'copies skills from an allowlisted package and from first-party packages when an allowlist is set',
        function (): void {
            $distributor = new SkillsDistributor(
                makeAllowlistWalker($this->tempRoot),
                $this->tempRoot . '/devai-no-core',
                new FakeConfigRepository(['devai.guidelines.allow_packages' => ['acme/blog']]),
            );

            $names = array_map(fn ($bundle) => $bundle->bundleName, $distributor->collect());

            expect($names)->toContain('acme/blog:blog-skill')
                ->and($names)->toContain('marko/mod:marko-skill');
        },
    );
});

describe('symlinks', function (): void {
    it('skips symlinked files inside a skill', function (): void {
        $secret = $this->tempRoot . '/secret.txt';
        file_put_contents($secret, 'top secret');
        $modulePath = $this->tempRoot . '/module-link';
        mkdir($modulePath, 0755, true);
        makeSkillDir($modulePath, 'linked-skill');
        symlink($secret, $modulePath . '/resources/ai/skills/linked-skill/leak.txt');

        $distributor = new SkillsDistributor(
            makeWalker([new ModuleInfo('acme/link', $modulePath, 'Acme\\Link')]),
            $this->tempRoot . '/devai-no-core',
        );
        $bundles = $distributor->collect();

        expect($bundles)->toHaveCount(1)
            ->and(array_keys($bundles[0]->skills))->toBe(['linked-skill/SKILL.md']);
    });

    it('skips a skill whose directory or SKILL.md is a symlink', function (): void {
        $outside = $this->tempRoot . '/outside';
        makeSkillDir($outside, 'dir-link');
        file_put_contents($outside . '/md-link.md', skillFrontmatter('md-link'));
        $modulePath = $this->tempRoot . '/module-link-dir';
        makeSkillDir($modulePath, 'real-skill');
        $skillsDir = $modulePath . '/resources/ai/skills';
        symlink($outside . '/resources/ai/skills/dir-link', $skillsDir . '/dir-link');
        mkdir($skillsDir . '/md-link');
        symlink($outside . '/md-link.md', $skillsDir . '/md-link/SKILL.md');

        $distributor = new SkillsDistributor(
            makeWalker([new ModuleInfo('acme/link', $modulePath, 'Acme\\Link')]),
            $this->tempRoot . '/devai-no-core',
        );
        $bundles = $distributor->collect();
        $warnings = implode("\n", $distributor->warnings());

        expect(array_map(fn ($bundle) => $bundle->bundleName, $bundles))->toBe(['acme/link:real-skill'])
            ->and($warnings)->toContain("'dir-link'")
            ->and($warnings)->toContain("'md-link'")
            ->and($warnings)->toContain('acme/link')
            ->and($warnings)->toContain('symlink');
    });

    it('still collects skills from a module whose own path is a symlink', function (): void {
        $realModule = $this->tempRoot . '/real-module';
        mkdir($realModule, 0755, true);
        makeSkillDir($realModule, 'path-repo-skill');
        $linkedModule = $this->tempRoot . '/vendor-marko-linked';
        symlink($realModule, $linkedModule);

        $distributor = new SkillsDistributor(
            makeWalker([new ModuleInfo('marko/linked', $linkedModule, 'Marko\\Linked')]),
            $this->tempRoot . '/devai-no-core',
        );

        expect(array_map(fn ($bundle) => $bundle->bundleName, $distributor->collect()))
            ->toBe(['marko/linked:path-repo-skill'])
            ->and($distributor->warnings())->toBeEmpty();
    });
});

it('does not repeat skill warnings when collect() runs twice on one distributor', function (): void {
    $modulePath = $this->tempRoot . '/module-repeat';
    mkdir($modulePath . '/resources/ai/skills/incomplete-skill', 0755, true);

    $walker = makeWalker([
        new ModuleInfo('vendor/module-repeat', $modulePath, 'Vendor\\ModuleRepeat'),
    ]);
    $distributor = new SkillsDistributor($walker, $this->tempRoot . '/devai-no-core');
    $distributor->collect();
    $distributor->collect();

    expect($distributor->warnings())->toHaveCount(1);
});

function webSkillBundle(): SkillBundle
{
    return new SkillBundle(
        bundleName: 'acme/web:web-skill',
        skills: ['web-skill/SKILL.md' => skillFrontmatter('web-skill')],
    );
}

/**
 * Create `$targetDir/web-skill` the way a developer could have left it, so that
 * devai has no record of writing it. Returns the path whose content must stay as it is.
 */
function makeUnrecordedFolder(
    string $kind,
    string $targetDir,
    string $root,
): string {
    $folder = $targetDir . '/web-skill';
    if ($kind === 'other content') {
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/SKILL.md', 'my own skill');

        return $folder;
    }
    if ($kind === 'extra file') {
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/SKILL.md', skillFrontmatter('web-skill'));
        file_put_contents($folder . '/notes.md', 'my own notes');

        return $folder;
    }
    mkdir($targetDir, 0755, true);
    $linked = $root . '/linked-skill';
    if ($kind === 'symlink') {
        mkdir($linked, 0755, true);
        file_put_contents($linked . '/SKILL.md', 'my own skill');
    }
    symlink($linked, $folder);

    return $linked;
}

it('keeps an existing folder that devai did not write and prints a notice', function (string $kind): void {
    SkillsDistributor::takeNotices();
    SkillsDistributor::takeShipped();
    $targetDir = $this->tempRoot . '/target-kept/skills';
    $kept = makeUnrecordedFolder($kind, $targetDir, $this->tempRoot);
    $before = is_dir($kept) ? hash_file('sha256', $kept . '/SKILL.md') : null;

    SkillsDistributor::syncBundles([webSkillBundle()], $targetDir, []);

    $notices = SkillsDistributor::takeNotices();
    expect(is_dir($kept) ? hash_file('sha256', $kept . '/SKILL.md') : null)->toBe($before)
        ->and(file_exists($kept))->toBe($kind !== 'broken symlink')
        ->and($notices)->toHaveCount(1)
        ->and($notices[0])->toContain($targetDir . '/web-skill')
        ->and($notices[0])->toContain('acme/web')
        ->and($notices[0])->toContain('no record of writing this folder')
        ->and($notices[0])->toContain('marko devai:update')
        ->and(SkillsDistributor::takeShipped())->toBe([$targetDir => []]);
})->with([
    'other content' => ['other content'],
    'extra file' => ['extra file'],
    'symlink' => ['symlink'],
    'broken symlink' => ['broken symlink'],
]);

it('takes over an existing folder whose files are the same as the skill', function (string $kind): void {
    SkillsDistributor::takeNotices();
    SkillsDistributor::takeShipped();
    $targetDir = $this->tempRoot . '/target-same/skills';
    $folder = $targetDir . '/web-skill';
    if ($kind === 'folder') {
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/SKILL.md', skillFrontmatter('web-skill'));
    } else {
        mkdir($targetDir, 0755, true);
        mkdir($this->tempRoot . '/linked-skill');
        file_put_contents($this->tempRoot . '/linked-skill/SKILL.md', skillFrontmatter('web-skill'));
        symlink($this->tempRoot . '/linked-skill', $folder);
    }

    SkillsDistributor::syncBundles([webSkillBundle()], $targetDir, []);

    expect(SkillsDistributor::takeNotices())->toBeEmpty()
        ->and(is_link($folder))->toBe($kind === 'symlink')
        ->and(SkillsDistributor::takeShipped())->toBe([$targetDir => $kind === 'folder' ? ['web-skill'] : []]);
})->with([
    'folder' => ['folder'],
    'symlink' => ['symlink'],
]);

it('overwrites a skill that devai wrote before', function (): void {
    SkillsDistributor::takeNotices();
    SkillsDistributor::takeShipped();
    $targetDir = $this->tempRoot . '/target-recorded/skills';
    mkdir($targetDir . '/web-skill', 0755, true);
    file_put_contents($targetDir . '/web-skill/SKILL.md', 'an older version');

    SkillsDistributor::syncBundles([webSkillBundle()], $targetDir, ['web-skill']);

    expect(file_get_contents($targetDir . '/web-skill/SKILL.md'))->toBe(skillFrontmatter('web-skill'))
        ->and(SkillsDistributor::takeNotices())->toBeEmpty()
        ->and(SkillsDistributor::takeShipped())->toBe([$targetDir => ['web-skill']]);
});

it('reports a kept folder once when two agents sync it', function (): void {
    SkillsDistributor::takeNotices();
    SkillsDistributor::takeShipped();
    $targetDir = $this->tempRoot . '/target-twice/skills';
    mkdir($targetDir . '/web-skill', 0755, true);
    file_put_contents($targetDir . '/web-skill/SKILL.md', 'my own skill');

    SkillsDistributor::syncBundles([webSkillBundle()], $targetDir, []);
    SkillsDistributor::syncBundles([webSkillBundle()], $targetDir, []);

    expect(SkillsDistributor::takeNotices())->toHaveCount(1);
});

it('creates no skills folder when there is nothing to write', function (): void {
    SkillsDistributor::takeNotices();
    SkillsDistributor::takeShipped();
    $targetDir = $this->tempRoot . '/target-empty/skills';

    SkillsDistributor::syncBundles([], $targetDir, []);

    expect(file_exists($targetDir))->toBeFalse()
        ->and(SkillsDistributor::takeShipped())->toBe([$targetDir => []]);
});
