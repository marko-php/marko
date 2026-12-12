<?php

declare(strict_types=1);

use Marko\DevAi\Agents\CopilotAgent;
use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\ValueObject\McpRegistration;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;

beforeEach(function (): void {
    $this->tempRoot = devaiTempDir();
});

afterEach(function (): void {
    devaiRemoveDir($this->tempRoot);
});

it('reports name as copilot', function (): void {
    expect((new CopilotAgent($this->tempRoot))->name())->toBe('copilot');
});

it('detects a .github directory in the project', function (): void {
    $agent = new CopilotAgent($this->tempRoot);
    expect($agent->isInstalled())->toBeFalse();

    mkdir($this->tempRoot . '/.github', 0755, true);

    expect($agent->isInstalled())->toBeTrue();
});

it('implements AgentInterface', function (): void {
    expect(new CopilotAgent($this->tempRoot))->toBeInstanceOf(AgentInterface::class);
});

it('creates copilot-instructions.md via the writer when it does not exist', function (): void {
    (new CopilotAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    $path = $this->tempRoot . '/.github/copilot-instructions.md';
    expect(file_exists($path))->toBeTrue()
        ->and(file_get_contents($path))->toContain('# Marko Guidelines')
        ->and(file_get_contents($path))->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and(file_get_contents($path))->toContain(GuidelinesWriter::MARKER_END);
});

it('preserves user content outside the markers in an existing copilot-instructions.md', function (): void {
    $path = $this->tempRoot . '/.github/copilot-instructions.md';
    mkdir(dirname($path), 0755, true);
    $existing = "# My Custom Header\n\n"
        . GuidelinesWriter::MARKER_BEGIN . "\n"
        . "old generated content\n"
        . GuidelinesWriter::MARKER_END . "\n"
        . "\n# My Footer\n";
    file_put_contents($path, $existing);

    (new CopilotAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    $content = (string) file_get_contents($path);
    expect($content)->toContain('# My Custom Header')
        ->and($content)->toContain('# My Footer')
        ->and($content)->toContain('# Marko Guidelines')
        ->and($content)->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and($content)->toContain(GuidelinesWriter::MARKER_END);
});

it('creates AGENTS.md via the writer when it does not exist', function (): void {
    $agentsPath = $this->tempRoot . '/AGENTS.md';
    expect(file_exists($agentsPath))->toBeFalse();

    (new CopilotAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    expect(file_exists($agentsPath))->toBeTrue()
        ->and(file_get_contents($agentsPath))->toContain('# Marko Guidelines')
        ->and(file_get_contents($agentsPath))->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and(file_get_contents($agentsPath))->toContain(GuidelinesWriter::MARKER_END);
});

it('leaves a marker-stripped copilot-instructions.md untouched', function (): void {
    $path = $this->tempRoot . '/.github/copilot-instructions.md';
    mkdir(dirname($path), 0755, true);
    $markerlessContent = "# User-written guidelines, no markers here\n";
    file_put_contents($path, $markerlessContent);

    (new CopilotAgent($this->tempRoot))->install(devaiContext('# Marko Guidelines'), $this->tempRoot);

    expect(file_get_contents($path))->toBe($markerlessContent);
});

it('does not modify Copilot MCP registration behavior', function (): void {
    $reg = new McpRegistration(
        serverName: 'marko-mcp',
        command: 'php',
        args: ['artisan', 'mcp:serve'],
        env: ['APP_ENV' => 'local'],
    );

    (new CopilotAgent($this->tempRoot))->install(devaiContext(mcp: $reg), $this->tempRoot);

    $config = json_decode((string) file_get_contents($this->tempRoot . '/.vscode/mcp.json'), true);
    expect($config['servers']['marko-mcp'])->toBe([
        'type' => 'stdio',
        'command' => 'php',
        'args' => ['artisan', 'mcp:serve'],
        'env' => ['APP_ENV' => 'local'],
    ]);
});

it('merges into existing .vscode/mcp.json without removing other entries', function (): void {
    $vscodeDir = $this->tempRoot . '/.vscode';
    mkdir($vscodeDir, 0755, true);
    file_put_contents($vscodeDir . '/mcp.json', json_encode([
        'servers' => [
            'other-mcp' => ['type' => 'stdio', 'command' => 'other', 'args' => [], 'env' => []],
        ],
    ]));

    $reg = new McpRegistration('marko-mcp', 'php', ['artisan', 'mcp:serve']);
    (new CopilotAgent($this->tempRoot))->install(devaiContext(mcp: $reg), $this->tempRoot);

    $config = json_decode((string) file_get_contents($vscodeDir . '/mcp.json'), true);
    expect($config['servers'])->toHaveKey('other-mcp')
        ->and($config['servers'])->toHaveKey('marko-mcp');
});

it('leaves out env when there are no variables', function (): void {
    (new CopilotAgent($this->tempRoot))->install(devaiContext(), $this->tempRoot);

    $raw = (string) file_get_contents($this->tempRoot . '/.vscode/mcp.json');

    expect($raw)->not->toContain('"env"');
});

it('still writes env as an object when variables are given', function (): void {
    $reg = new McpRegistration('marko-mcp', 'php', ['artisan', 'mcp:serve'], ['APP_ENV' => 'test']);
    (new CopilotAgent($this->tempRoot))->install(devaiContext(mcp: $reg), $this->tempRoot);

    $raw = (string) file_get_contents($this->tempRoot . '/.vscode/mcp.json');
    $decoded = json_decode($raw);

    expect($raw)->toContain('"env"')
        ->and($decoded->servers->{'marko-mcp'}->env)->toBeObject()
        ->and($decoded->servers->{'marko-mcp'}->env->APP_ENV)->toBe('test');
});

it('keeps an empty env object of another server', function (): void {
    $path = $this->tempRoot . '/.vscode/mcp.json';
    mkdir($this->tempRoot . '/.vscode', 0755, true);
    file_put_contents($path, '{"servers":{"other":{"type":"stdio","command":"other","args":[],"env":{}}}}');

    (new CopilotAgent($this->tempRoot))->install(devaiContext(), $this->tempRoot);

    $servers = json_decode((string) file_get_contents($path))->servers;

    expect($servers->other->env)->toBeObject()
        ->and($servers->{'marko-mcp'}->command)->toBe('/project/vendor/bin/marko');

    foreach (['[]', '"nope"'] as $value) {
        file_put_contents($path, '{"servers":' . $value . '}');

        (new CopilotAgent($this->tempRoot))->install(devaiContext(), $this->tempRoot);

        expect(json_decode((string) file_get_contents($path))->servers->{'marko-mcp'}->command)
            ->toBe('/project/vendor/bin/marko');
    }
});

it('copies skills to .github/skills for Copilot', function (): void {
    $bundle = new SkillBundle('acme/web:web-skill', ['web-skill/SKILL.md' => '# Web']);

    (new CopilotAgent($this->tempRoot))->install(devaiContext(skills: [$bundle]), $this->tempRoot);

    expect(file_get_contents($this->tempRoot . '/.github/skills/web-skill/SKILL.md'))->toBe('# Web');
});

it('still writes guidelines and skills when mcp.json cannot be read', function (): void {
    $unreadable = "{\n  // my servers\n}\n";
    mkdir($this->tempRoot . '/.vscode', 0755, true);
    file_put_contents($this->tempRoot . '/.vscode/mcp.json', $unreadable);
    $bundle = new SkillBundle('acme/web:web-skill', ['web-skill/SKILL.md' => '# Web']);
    $agent = new CopilotAgent($this->tempRoot);

    expect(fn () => $agent->install(devaiContext(skills: [$bundle]), $this->tempRoot))
        ->toThrow(UnreadableConfigException::class)
        ->and(file_get_contents($this->tempRoot . '/.vscode/mcp.json'))->toBe($unreadable)
        ->and(file_get_contents($this->tempRoot . '/.github/skills/web-skill/SKILL.md'))->toBe('# Web')
        ->and(file_get_contents($this->tempRoot . '/AGENTS.md'))->toContain('# Marko Guidelines')
        ->and(is_file($this->tempRoot . '/.github/copilot-instructions.md'))->toBeTrue();
});
