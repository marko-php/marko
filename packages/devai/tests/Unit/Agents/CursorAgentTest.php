<?php

declare(strict_types=1);

use Marko\DevAi\Agents\CursorAgent;
use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\ValueObject\McpRegistration;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;

beforeEach(function (): void {
    $this->root = devaiTempDir();
});

afterEach(function (): void {
    devaiRemoveDir($this->root);
});

it('reports name as cursor', function (): void {
    expect((new CursorAgent(devaiRunner()))->name())->toBe('cursor');
});

it('detects Cursor installation', function (): void {
    expect((new CursorAgent(devaiRunner(onPath: true)))->isInstalled())->toBeTrue()
        ->and((new CursorAgent(devaiRunner(onPath: false)))->isInstalled())->toBeFalse();
});

it('implements AgentInterface', function (): void {
    expect(new CursorAgent(devaiRunner()))->toBeInstanceOf(AgentInterface::class);
});

it('creates the cursor mdc rule file with frontmatter and the body inside the marker region', function (): void {
    (new CursorAgent(devaiRunner()))->install(devaiContext('# Marko Guidelines'), $this->root);

    $written = (string) file_get_contents($this->root . '/.cursor/rules/marko.mdc');
    expect($written)->toStartWith('---')
        ->and($written)->toContain("---\ndescription: Marko Framework guidelines\nalwaysApply: true\n---")
        ->and($written)->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and($written)->toContain(GuidelinesWriter::MARKER_END)
        ->and($written)->toContain('# Marko Guidelines');
});

it('preserves the frontmatter and any user content outside the markers in an existing mdc file', function (): void {
    $mdcPath = $this->root . '/.cursor/rules/marko.mdc';
    mkdir($this->root . '/.cursor/rules', 0755, true);
    $frontmatter = "---\ndescription: Marko Framework guidelines\nalwaysApply: true\n---\n\n";
    $userNote = "\n\n> User note added below markers.\n";
    file_put_contents(
        $mdcPath,
        $frontmatter
        . GuidelinesWriter::MARKER_BEGIN . "\nOld body\n" . GuidelinesWriter::MARKER_END
        . $userNote,
    );

    (new CursorAgent(devaiRunner()))->install(devaiContext('# New Guidelines'), $this->root);

    $written = (string) file_get_contents($mdcPath);
    expect($written)->toStartWith('---')
        ->and($written)->toContain($frontmatter)
        ->and($written)->toContain('# New Guidelines')
        ->and($written)->not->toContain('Old body')
        ->and($written)->toContain($userNote);
});

it('creates AGENTS.md via the writer when it does not exist', function (): void {
    $agentsPath = $this->root . '/AGENTS.md';

    (new CursorAgent(devaiRunner()))->install(devaiContext('# Marko Guidelines'), $this->root);

    $written = (string) file_get_contents($agentsPath);
    expect($written)->toContain('# Marko Guidelines')
        ->and($written)->toContain(GuidelinesWriter::MARKER_BEGIN)
        ->and($written)->toContain(GuidelinesWriter::MARKER_END);
});

it('leaves a marker-stripped mdc file untouched', function (): void {
    $mdcPath = $this->root . '/.cursor/rules/marko.mdc';
    mkdir($this->root . '/.cursor/rules', 0755, true);
    $original = "---\ndescription: Marko Framework guidelines\nalwaysApply: true\n---\n\nNo markers here.\n";
    file_put_contents($mdcPath, $original);

    (new CursorAgent(devaiRunner()))->install(devaiContext('# Marko Guidelines'), $this->root);

    expect((string) file_get_contents($mdcPath))->toBe($original);
});

it('leaves a pre-existing marker-less AGENTS.md untouched', function (): void {
    $agentsPath = $this->root . '/AGENTS.md';
    file_put_contents($agentsPath, '# Custom content');

    (new CursorAgent(devaiRunner()))->install(devaiContext('# Marko Guidelines'), $this->root);

    expect((string) file_get_contents($agentsPath))->toBe('# Custom content');
});

it('does not modify cursor MCP registration behavior', function (): void {
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents(
        $this->root . '/.cursor/mcp.json',
        json_encode(
            ['mcpServers' => ['other-server' => ['command' => 'other', 'args' => [], 'env' => []]]],
            JSON_PRETTY_PRINT,
        ),
    );

    $reg = new McpRegistration('marko-mcp', 'php', ['artisan', 'mcp:serve'], ['APP_ENV' => 'test']);
    (new CursorAgent(devaiRunner()))->install(devaiContext(mcp: $reg), $this->root);

    $decoded = json_decode((string) file_get_contents($this->root . '/.cursor/mcp.json'), true);
    expect($decoded['mcpServers'])->toHaveKey('other-server')
        ->and($decoded['mcpServers'])->toHaveKey('marko-mcp')
        ->and($decoded['mcpServers']['marko-mcp']['command'])->toBe('php')
        ->and($decoded['mcpServers']['marko-mcp']['args'])->toBe(['artisan', 'mcp:serve'])
        ->and($decoded['mcpServers']['marko-mcp']['env'])->toBe(['APP_ENV' => 'test']);
});

it('leaves out env when there are no variables', function (): void {
    (new CursorAgent(devaiRunner()))->install(devaiContext(), $this->root);

    $raw = (string) file_get_contents($this->root . '/.cursor/mcp.json');

    expect($raw)->not->toContain('"env"');
});

it('still writes env as an object when variables are given', function (): void {
    $reg = new McpRegistration('marko-mcp', 'php', ['artisan', 'mcp:serve'], ['APP_ENV' => 'test']);
    (new CursorAgent(devaiRunner()))->install(devaiContext(mcp: $reg), $this->root);

    $raw = (string) file_get_contents($this->root . '/.cursor/mcp.json');
    $decoded = json_decode($raw);

    expect($raw)->toContain('"env"')
        ->and($decoded->mcpServers->{'marko-mcp'}->env)->toBeObject()
        ->and($decoded->mcpServers->{'marko-mcp'}->env->APP_ENV)->toBe('test');
});

it('keeps an empty env object of another server', function (): void {
    $path = $this->root . '/.cursor/mcp.json';
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents($path, '{"mcpServers":{"other":{"command":"other","args":[],"env":{}}}}');

    (new CursorAgent(devaiRunner()))->install(devaiContext(), $this->root);

    $servers = json_decode((string) file_get_contents($path))->mcpServers;

    expect($servers->other->env)->toBeObject()
        ->and($servers->{'marko-mcp'}->command)->toBe('/project/vendor/bin/marko');

    foreach (['[]', '"nope"'] as $value) {
        file_put_contents($path, '{"mcpServers":' . $value . '}');

        (new CursorAgent(devaiRunner()))->install(devaiContext(), $this->root);

        expect(json_decode((string) file_get_contents($path))->mcpServers->{'marko-mcp'}->command)
            ->toBe('/project/vendor/bin/marko');
    }
});

it('copies skills to .agents/skills for Cursor', function (): void {
    $bundle = new SkillBundle('acme/web:web-skill', ['web-skill/SKILL.md' => '# Web']);

    (new CursorAgent(devaiRunner()))->install(devaiContext(skills: [$bundle]), $this->root);

    expect(file_get_contents($this->root . '/.agents/skills/web-skill/SKILL.md'))->toBe('# Web')
        ->and(is_dir($this->root . '/.cursor/skills'))->toBeFalse();
});

it('writes the server type for Cursor', function (): void {
    (new CursorAgent(devaiRunner()))->install(devaiContext(), $this->root);

    $decoded = json_decode((string) file_get_contents($this->root . '/.cursor/mcp.json'), true);

    expect($decoded['mcpServers']['marko-mcp']['type'])->toBe('stdio');
});

it('still writes guidelines and skills when mcp.json cannot be read', function (): void {
    $unreadable = "{\n  // my servers\n}\n";
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents($this->root . '/.cursor/mcp.json', $unreadable);
    $bundle = new SkillBundle('acme/web:web-skill', ['web-skill/SKILL.md' => '# Web']);

    expect(fn () => (new CursorAgent(devaiRunner()))->install(devaiContext(skills: [$bundle]), $this->root))
        ->toThrow(UnreadableConfigException::class)
        ->and(file_get_contents($this->root . '/.cursor/mcp.json'))->toBe($unreadable)
        ->and(file_get_contents($this->root . '/.agents/skills/web-skill/SKILL.md'))->toBe('# Web')
        ->and(file_get_contents($this->root . '/AGENTS.md'))->toContain('# Marko Guidelines')
        ->and(is_file($this->root . '/.cursor/rules/marko.mdc'))->toBeTrue();
});
