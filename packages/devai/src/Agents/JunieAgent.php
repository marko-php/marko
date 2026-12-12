<?php

declare(strict_types=1);

namespace Marko\DevAi\Agents;

use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Contract\ReportsInstallNoticesInterface;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\GuidelinesContent;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;

class JunieAgent implements AgentInterface, ReportsInstallNoticesInterface
{
    private const string SKILLS_FOLDER = '.junie/skills';

    /** @var list<string> */
    private array $notices = [];

    public function __construct(
        private readonly string $projectRoot,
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
            || is_dir($this->projectRoot . '/.junie');
    }

    public function install(
        InstallationContext $ctx,
        string $projectRoot,
    ): void {
        $this->writeGuidelines($ctx->guidelines, $projectRoot);
        $this->distributeSkills($ctx->skills, $projectRoot, $ctx->previouslyShippedTo(self::SKILLS_FOLDER));
        $this->noticeOldJunieFolder($projectRoot);
    }

    /**
     * @return list<string>
     */
    public function takeNotices(): array
    {
        $notices = $this->notices;
        $this->notices = [];

        return $notices;
    }

    private function writeGuidelines(
        GuidelinesContent $content,
        string $projectRoot,
    ): void {
        $junieDir = $projectRoot . '/.junie';

        if (!is_dir($junieDir)) {
            mkdir($junieDir, 0755, true);
        }

        GuidelinesWriter::write($junieDir . '/guidelines.md', $content->body);
        GuidelinesWriter::write($projectRoot . '/AGENTS.md', $content->body);
    }

    /**
     * Older devai versions wrote Junie's files to junie/. The folder is never
     * touched: it may hold the developer's own notes.
     */
    private function noticeOldJunieFolder(
        string $projectRoot,
    ): void {
        $oldGuidelines = $projectRoot . '/junie/guidelines.md';

        if (
            is_file($oldGuidelines)
            && str_contains((string) file_get_contents($oldGuidelines), GuidelinesWriter::MARKER_BEGIN)
        ) {
            $this->notices[] = 'devai now writes Junie\'s files to .junie/, and junie/ is no longer used.'
                . ' Move any notes of your own from junie/guidelines.md to .junie/guidelines.md,'
                . ' then delete junie/.';
        }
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
