<?php

declare(strict_types=1);

namespace Marko\DevAi\Agents;

use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\GuidelinesContent;
use Marko\DevAi\Writing\GuidelinesWriter;
use Marko\DevAi\Writing\McpJsonFile;

readonly class CursorAgent implements AgentInterface
{
    private const string SKILLS_FOLDER = '.agents/skills';

    public function __construct(
        private CommandRunnerInterface $commandRunner,
    ) {}

    public function name(): string
    {
        return 'cursor';
    }

    public function displayName(): string
    {
        return 'Cursor';
    }

    public function isInstalled(): bool
    {
        return $this->commandRunner->isOnPath('cursor');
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
        McpJsonFile::register($projectRoot, '.cursor/mcp.json', 'mcpServers', $ctx->mcpRegistration);
    }

    private function writeGuidelines(
        GuidelinesContent $content,
        string $projectRoot,
    ): void {
        $rulesDir = $projectRoot . '/.cursor/rules';

        if (!is_dir($rulesDir)) {
            mkdir($rulesDir, 0755, true);
        }

        $mdcPath = $rulesDir . '/marko.mdc';
        $frontmatter = "---\ndescription: Marko Framework guidelines\nalwaysApply: true\n---\n\n";

        if (!is_file($mdcPath)) {
            file_put_contents(
                $mdcPath,
                $frontmatter
                . GuidelinesWriter::MARKER_BEGIN . "\n"
                . $content->body . "\n"
                . GuidelinesWriter::MARKER_END . "\n",
            );
        } else {
            GuidelinesWriter::write($mdcPath, $content->body);
        }

        $agentsPath = $projectRoot . '/AGENTS.md';

        GuidelinesWriter::write($agentsPath, $content->body);
    }
}
