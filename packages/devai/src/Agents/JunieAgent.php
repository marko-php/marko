<?php

declare(strict_types=1);

namespace Marko\DevAi\Agents;

use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\GuidelinesContent;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;

readonly class JunieAgent implements AgentInterface
{
    private const string SKILLS_FOLDER = 'junie/skills';

    public function __construct(
        private string $projectRoot,
    ) {}

    public function name(): string
    {
        return 'junie';
    }

    public function displayName(): string
    {
        return 'JetBrains Junie';
    }

    public function isInstalled(): bool
    {
        return is_dir($this->projectRoot . '/.idea')
            || is_dir($this->projectRoot . '/junie');
    }

    public function install(
        InstallationContext $ctx,
        string $projectRoot,
    ): void {
        $this->writeGuidelines($ctx->guidelines, $projectRoot);
        $this->distributeSkills($ctx->skills, $projectRoot, $ctx->previouslyShippedTo(self::SKILLS_FOLDER));
    }

    private function writeGuidelines(
        GuidelinesContent $content,
        string $projectRoot,
    ): void {
        $junieDir = $projectRoot . '/junie';

        if (!is_dir($junieDir)) {
            mkdir($junieDir, 0755, true);
        }

        GuidelinesWriter::write($junieDir . '/guidelines.md', $content->body);
        GuidelinesWriter::write($projectRoot . '/AGENTS.md', $content->body);
    }

    /**
     * @param list<SkillBundle> $bundles
     * @param list<string> $previouslyShipped
     */
    private function distributeSkills(
        array $bundles,
        string $projectRoot,
        array $previouslyShipped,
    ): void {
        SkillsDistributor::syncBundles($bundles, $projectRoot . '/' . self::SKILLS_FOLDER, $previouslyShipped);
    }
}
