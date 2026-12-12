<?php

declare(strict_types=1);

use Marko\DevAi\Exceptions\DevAiInstallException;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\ValueObject\McpRegistration;
use Marko\DevAi\Writing\McpJsonFile;

beforeEach(function (): void {
    $this->root = devaiTempDir();
});

afterEach(function (): void {
    devaiRemoveDir($this->root);
});

/**
 * The entry McpJsonFile writes into a new file.
 *
 * @return array<string, mixed>
 */
function mcpEntryInNewFile(
    McpRegistration $registration,
): array {
    $root = devaiTempDir();

    try {
        McpJsonFile::register($root, '.cursor/mcp.json', 'mcpServers', $registration);

        return json_decode((string) file_get_contents($root . '/.cursor/mcp.json'), true)['mcpServers']['marko-mcp'];
    } finally {
        devaiRemoveDir($root);
    }
}

it('names the file, the JSON error and the entry to add by hand', function (
    McpRegistration $registration,
): void {
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents($this->root . '/.cursor/mcp.json', "{\n  // my servers\n  \"mcpServers\": {}\n}\n");

    try {
        McpJsonFile::register($this->root, '.cursor/mcp.json', 'mcpServers', $registration);
        $exception = null;
    } catch (UnreadableConfigException $exception) {
    }

    $suggestion = $exception?->getSuggestion() ?? '';
    $json = substr($suggestion, (int) strpos($suggestion, '{'));

    expect($exception)->toBeInstanceOf(DevAiInstallException::class)
        ->and($exception->getMessage())->toContain('.cursor/mcp.json')
        ->toContain('Syntax error')
        ->and($exception->getContext())->toContain('left as it is')
        ->and($suggestion)->toContain('marko devai:update')
        ->not->toContain('nsupported')
        ->and($suggestion)->toContain('"command": "/project/vendor/bin/marko"')
        ->and(json_decode($json, true))->toBe(['mcpServers' => ['marko-mcp' => mcpEntryInNewFile($registration)]]);
})->with([
    'without variables' => [new McpRegistration('marko-mcp', '/project/vendor/bin/marko', ['mcp:serve'])],
    'with variables' => [
        new McpRegistration('marko-mcp', '/project/vendor/bin/marko', ['mcp:serve'], ['APP_ENV' => 'test']),
    ],
]);

it('says that the file must hold an object', function (string $content, string $found): void {
    mkdir($this->root . '/.vscode', 0755, true);
    file_put_contents($this->root . '/.vscode/mcp.json', $content);
    $registration = new McpRegistration('marko-mcp', '/project/vendor/bin/marko', ['mcp:serve']);

    try {
        McpJsonFile::register($this->root, '.vscode/mcp.json', 'servers', $registration);
        $exception = null;
    } catch (UnreadableConfigException $exception) {
    }

    expect($exception)->toBeInstanceOf(UnreadableConfigException::class)
        ->and($exception->getMessage())->toContain('.vscode/mcp.json')
        ->toContain('must hold a JSON object')
        ->toContain($found)
        ->and(file_get_contents($this->root . '/.vscode/mcp.json'))->toBe($content);
})->with([
    'list' => ['["a"]', 'a list'],
    'string' => ['"a"', 'a string'],
    'number' => ['5', 'a number'],
    'null' => ['null', 'null'],
]);

it('treats an empty mcp.json as a new file', function (string $content): void {
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents($this->root . '/.cursor/mcp.json', $content);
    $registration = new McpRegistration('marko-mcp', '/project/vendor/bin/marko', ['mcp:serve']);

    McpJsonFile::register($this->root, '.cursor/mcp.json', 'mcpServers', $registration);

    expect(json_decode((string) file_get_contents($this->root . '/.cursor/mcp.json'), true))
        ->toBe(['mcpServers' => ['marko-mcp' => mcpEntryInNewFile($registration)]]);
})->with([
    'empty' => [''],
    'only whitespace' => [" \n\t "],
    'an empty object' => ['{}'],
    'an empty object with newlines' => ["\n{}\n"],
]);

it('does not replace an mcp.json it is not allowed to read', function (): void {
    $path = $this->root . '/.cursor/mcp.json';
    mkdir($this->root . '/.cursor', 0755, true);
    file_put_contents($path, '{"mcpServers":{"mine":{"command":"x"}}}');
    chmod($path, 0200);
    $registration = new McpRegistration('marko-mcp', '/project/vendor/bin/marko', ['mcp:serve']);

    try {
        McpJsonFile::register($this->root, '.cursor/mcp.json', 'mcpServers', $registration);
        $exception = null;
    } catch (UnreadableConfigException $exception) {
    } finally {
        chmod($path, 0644);
    }

    expect($exception)->toBeInstanceOf(UnreadableConfigException::class)
        ->and($exception->getMessage())->toContain('.cursor/mcp.json')
        ->toContain('ermission denied')
        ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
        ->and($exception->getSuggestion())->toContain('readable')
        ->toContain('marko devai:update')
        ->and(file_get_contents($path))->toBe('{"mcpServers":{"mine":{"command":"x"}}}');
})->skip(
    fn (): bool => function_exists('posix_geteuid')
        && posix_geteuid() === 0,
    'root can read any file',
);
