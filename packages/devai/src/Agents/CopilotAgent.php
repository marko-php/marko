<?php

declare(strict_types=1);

namespace Marko\DevAi\Agents;

use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\GuidelinesContent;
use Marko\DevAi\ValueObject\McpRegistration;
use Marko\DevAi\Writing\GuidelinesWriter;
use stdClass;

readonly class CopilotAgent implements AgentInterface
{
    private const string SKILLS_FOLDER = '.github/skills';

    public function __construct(
        private string $projectRoot,
    ) {}

    public function name(): string
    {
        return 'copilot';
    }

    public function displayName(): string
    {
        return 'GitHub Copilot';
    }

    public function isInstalled(): bool
    {
        return is_dir($this->projectRoot . '/.github');
    }

    public function install(
        InstallationContext $ctx,
        string $projectRoot,
    ): void {
        $this->writeGuidelines($ctx->guidelines, $projectRoot);
        $this->registerMcpServer($ctx->mcpRegistration, $projectRoot);
        SkillsDistributor::syncBundles(
            $ctx->skills,
            $projectRoot . '/' . self::SKILLS_FOLDER,
            $ctx->previouslyShippedTo(self::SKILLS_FOLDER),
        );
    }

    private function writeGuidelines(
        GuidelinesContent $content,
        string $projectRoot,
    ): void {
        $githubDir = $projectRoot . '/.github';

        if (!is_dir($githubDir)) {
            mkdir($githubDir, 0755, true);
        }

        GuidelinesWriter::write($githubDir . '/copilot-instructions.md', $content->body);
        GuidelinesWriter::write($projectRoot . '/AGENTS.md', $content->body);
    }

    private function registerMcpServer(
        McpRegistration $registration,
        string $projectRoot,
    ): void {
        $vscodeDir = $projectRoot . '/.vscode';

        if (!is_dir($vscodeDir)) {
            mkdir($vscodeDir, 0755, true);
        }

        $mcpPath = $vscodeDir . '/mcp.json';
        $config = is_file($mcpPath)
            ? json_decode((string) file_get_contents($mcpPath))
            : null;

        if (!$config instanceof stdClass) {
            $config = new stdClass();
        }

        $servers = $config->servers ?? null;

        if (is_array($servers)) {
            $servers = (object) $servers;
        }

        if (!$servers instanceof stdClass) {
            $servers = new stdClass();
        }

        $config->servers = $servers;
        $server = [
            'type' => $registration->transport,
            'command' => $registration->command,
            'args' => $registration->args,
        ];

        if ($registration->env !== []) {
            $server['env'] = $registration->env;
        }

        $servers->{$registration->serverName} = $server;

        file_put_contents($mcpPath, json_encode($config, JSON_PRETTY_PRINT));
    }
}
