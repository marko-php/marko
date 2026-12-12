<?php

declare(strict_types=1);

namespace Marko\DevAi\Agents;

use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\GuidelinesContent;
use Marko\DevAi\Writing\GuidelinesWriter;
use Marko\DevAi\Writing\McpJsonFile;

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

    /**
     * @throws UnreadableConfigException when mcp.json exists but cannot be read
     */
    public function install(
        InstallationContext $ctx,
        string $projectRoot,
    ): void {
        $this->writeGuidelines($ctx->guidelines, $projectRoot);
        SkillsDistributor::syncBundles(
            $ctx->skills,
            $projectRoot . '/' . self::SKILLS_FOLDER,
            $ctx->previouslyShippedTo(self::SKILLS_FOLDER),
        );
        McpJsonFile::register($projectRoot, '.vscode/mcp.json', 'servers', $ctx->mcpRegistration);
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
}
