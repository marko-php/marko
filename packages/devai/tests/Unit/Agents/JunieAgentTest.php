<?php

declare(strict_types=1);

use Marko\DevAi\Agents\JunieAgent;
use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;

/**
 * Every file under a folder, relative path => content.
 *
 * @return array<string, string>
 */
function junieFolderContents(
    string $folder,
): array {
    $contents = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $contents[substr($file->getPathname(), strlen($folder))] = (string) file_get_contents($file->getPathname());
    }
    ksort($contents);

    return $contents;
}

beforeEach(function (): void {
    $this->tempRoot = devaiTempDir();
});

afterEach(function (): void {
    devaiRemoveDir($this->tempRoot);
});

it('reports name as junie', function (): void {
    expect((new JunieAgent($this->tempRoot))->name())->toBe('junie');
});

it('detects a project with a .junie folder', function (): void {
    $agent = new JunieAgent($this->tempRoot);
    expect($agent->isInstalled())->toBeFalse();

    mkdir($this->tempRoot . '/.idea', 0755, true);
    expect($agent->isInstalled())->toBeTrue();

    rmdir($this->tempRoot . '/.idea');
    expect($agent->isInstalled())->toBeFalse();

    mkdir($this->tempRoot . '/.junie', 0755, true);
    expect($agent->isInstalled())->toBeTrue();
});

it('does not detect Junie by an old junie folder', function (): void {
    mkdir($this->tempRoot . '/junie', 0755, true);

    expect((new JunieAgent($this->tempRoot))->isInstalled())->toBeFalse();
});

it('implements AgentInterface', function (): void {
    expect(new JunieAgent($this->tempRoot))->toBeInstanceOf(AgentInterface::class);
});

it('writes guidelines to .junie/guidelines.md', function (): void {
    (new JunieAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    $written = (string) file_get_contents($this->tempRoot . '/.junie/guidelines.md');
    expect(is_dir($this->tempRoot . '/.junie'))->toBeTrue()
        ->and($written)->toContain('# Marko Guidelines')
        ->and($written)->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and($written)->toContain(GuidelinesWriter::MARKER_END);
});

it('preserves user content outside the markers in an existing .junie guidelines.md', function (): void {
    $beginMarker = GuidelinesWriter::MARKER_BEGIN;
    $endMarker = GuidelinesWriter::MARKER_END;
    $existing = "# My Header\n\n$beginMarker\nOld content\n$endMarker\n\n## My Footer\n";
    mkdir($this->tempRoot . '/.junie', 0755, true);
    file_put_contents($this->tempRoot . '/.junie/guidelines.md', $existing);

    (new JunieAgent($this->tempRoot))->install(devaiContext('# New Guidelines'), $this->tempRoot);

    $written = (string) file_get_contents($this->tempRoot . '/.junie/guidelines.md');
    expect($written)->toContain('# My Header')
        ->and($written)->toContain('## My Footer')
        ->and($written)->toContain('# New Guidelines');
});

it('creates AGENTS.md via the writer when it does not exist', function (): void {
    (new JunieAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    $written = (string) file_get_contents($this->tempRoot . '/AGENTS.md');
    expect($written)->toContain('# Marko Guidelines')
        ->and($written)->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and($written)->toContain(GuidelinesWriter::MARKER_END);
});

it('leaves a marker-stripped .junie guidelines.md untouched', function (): void {
    $noMarkerContent = "# My junie guidelines\n\nSome user content without any markers.\n";
    mkdir($this->tempRoot . '/.junie', 0755, true);
    file_put_contents($this->tempRoot . '/.junie/guidelines.md', $noMarkerContent);

    (new JunieAgent($this->tempRoot))->install(devaiContext('# New Guidelines'), $this->tempRoot);

    expect((string) file_get_contents($this->tempRoot . '/.junie/guidelines.md'))->toBe($noMarkerContent);
});

it('does not create a junie folder', function (): void {
    $bundles = [new SkillBundle('marko-skills', ['plan-create.md' => '# Plan Create skill'])];

    (new JunieAgent($this->tempRoot))->install(devaiContext(skills: $bundles), $this->tempRoot);

    expect(is_dir($this->tempRoot . '/junie'))->toBeFalse();
});

it(
    'prints a notice when an old junie/guidelines.md with devai markers exists, and leaves the folder alone',
    function (): void {
        mkdir($this->tempRoot . '/junie/skills/old-skill', 0755, true);
        file_put_contents(
            $this->tempRoot . '/junie/guidelines.md',
            "# Mine\n\n" . GuidelinesWriter::MARKER_BEGIN . "\nOld\n" . GuidelinesWriter::MARKER_END . "\n",
        );
        file_put_contents($this->tempRoot . '/junie/skills/old-skill/SKILL.md', '# Old skill');
        $before = junieFolderContents($this->tempRoot . '/junie');
        $agent = new JunieAgent($this->tempRoot);

        $agent->install(devaiContext(), $this->tempRoot);
        $notices = $agent->takeNotices();

        expect($notices)->toHaveCount(1)
            ->and($notices[0])->toContain(
                'Move any notes of your own from junie/guidelines.md to .junie/guidelines.md',
            )
            ->and($notices[0])->toContain('delete junie/.')
            ->and($agent->takeNotices())->toBeEmpty()
            ->and(junieFolderContents($this->tempRoot . '/junie'))->toBe($before);
    },
);

it('prints no notice for a junie folder devai did not create', function (?string $guidelines): void {
    mkdir($this->tempRoot . '/junie', 0755, true);
    if ($guidelines !== null) {
        file_put_contents($this->tempRoot . '/junie/guidelines.md', $guidelines);
    }
    $agent = new JunieAgent($this->tempRoot);

    $agent->install(devaiContext(), $this->tempRoot);

    expect($agent->takeNotices())->toBeEmpty();
})->with([
    'no guidelines.md' => [null],
    'guidelines.md without markers' => ["# My own notes\n"],
]);

it('writes skills to .junie/skills', function (): void {
    $bundles = [
        new SkillBundle('marko-skills', [
            'plan-create.md' => '# Plan Create skill',
            'plan-orchestrate.md' => '# Plan Orchestrate skill',
        ]),
    ];
    (new JunieAgent($this->tempRoot))->install(devaiContext(skills: $bundles), $this->tempRoot);

    expect(file_get_contents($this->tempRoot . '/.junie/skills/plan-create.md'))->toBe('# Plan Create skill')
        ->and(file_get_contents($this->tempRoot . '/.junie/skills/plan-orchestrate.md'))->toBe(
            '# Plan Orchestrate skill',
        );
});
