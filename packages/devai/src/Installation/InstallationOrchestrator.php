<?php

declare(strict_types=1);

namespace Marko\DevAi\Installation;

use DateTimeInterface;
use Marko\DevAi\Contract\ReportsInstallNoticesInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;
use Marko\DevAi\Exceptions\UnreadableConfigException;
use Marko\DevAi\Guidelines\GuidelinesAggregator;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Rendering\AgentsMdRenderer;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\ValueObject\McpRegistration;
use Marko\DevAi\ValueObject\SkillBundle;
use Marko\DevAi\Writing\GuidelinesWriter;
use Marko\DevAi\Writing\McpJsonFile;

class InstallationOrchestrator
{
    /**
     * The folders old versions of devai wrote skills to, per agent. An old
     * marker holds one flat list of names for all agents.
     */
    private const array OLD_SKILL_FOLDERS = [
        'codex' => '.agents/skills',
        'gemini-cli' => '.gemini/skills',
    ];

    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly AgentRegistry $registry,
        private readonly AgentsMdRenderer $agentsRenderer,
        private readonly GuidelinesAggregator $guidelinesAggregator,
        private readonly SkillsDistributor $skillsDistributor,
        private readonly CommandRunnerInterface $runner,
        private readonly DocsDriverResolver $docsDriverResolver = new DocsDriverResolver(),
    ) {}

    /**
     * @return array{status: string, message?: string, log?: list<string>, failures?: array<string, UnreadableConfigException>} failures: agent name => the config file it could not read, empty when every agent was configured
     * @throws DevAiInstallException when there is no agent or a name is unknown, or an agent rejects the install (e.g. already-registered settings without --force)
     */
    public function install(
        InstallationContext $ctx,
        string $projectRoot,
        ?callable $onProgress = null,
    ): array {
        $this->log = [];
        $progress = $onProgress ?? static function (string $message): void {};
        $marker = $projectRoot . '/.marko/devai.json';
        if (
            $this->hasPriorInstall($marker)
            && !$ctx->force
        ) {
            return [
                'status' => 'skipped',
                'message' => 'Prior install detected at .marko/devai.json. Use `marko devai:update` to update, or pass --force to re-run.',
            ];
        }

        $this->assertInstallable($ctx, $projectRoot);

        $guidelines = $this->guidelinesAggregator->aggregate();
        foreach ($this->guidelinesAggregator->warnings() as $warning) {
            $this->log[] = '[guidelines] WARNING: ' . $warning;
        }

        $agentsMd = $this->agentsRenderer->render([
            'projectName' => basename($projectRoot),
            'guidelines' => $guidelines,
        ]);

        $skills = $this->skillsDistributor->collect();
        foreach ($this->skillsDistributor->warnings() as $warning) {
            $this->log[] = '[skills] WARNING: ' . $warning;
        }
        $previous = $this->readPreviouslyShipped($marker, $this->extractSkillNames($skills));

        $agents = $this->registry->all($projectRoot);
        $markoBin = $this->resolveMarkoBin($projectRoot);
        $mcp = new McpRegistration(serverName: 'marko-mcp', command: $markoBin, args: ['mcp:serve']);

        $installCtx = $ctx->withInstallData($agentsMd, $skills, $previous['handed'], $mcp);

        // Drop what a failed earlier run left behind.
        SkillsDistributor::takeShipped();

        $failures = [];
        foreach ($ctx->selectedAgents as $agentName) {
            $progress('Configuring agent: ' . $agentName . '…');
            $agent = $agents[$agentName];

            try {
                $agent->install($installCtx, $projectRoot);
                $this->log[] = "[$agentName] configured";
            } catch (UnreadableConfigException $exception) {
                $failures[$agentName] = $exception;
                $this->log[] = "[$agentName] FAILED: " . $exception->getMessage();
            }

            if ($agent instanceof ReportsInstallNoticesInterface) {
                foreach ($agent->takeNotices() as $notice) {
                    $this->log[] = "[$agentName] WARNING: " . $notice;
                }
            }
        }

        foreach (GuidelinesWriter::takeNotices() as $notice) {
            $this->log[] = $notice;
        }

        foreach (McpJsonFile::takeNotices() as $notice) {
            $this->log[] = $notice;
        }

        foreach (SkillsDistributor::takeNotices() as $notice) {
            $this->log[] = '[skills] WARNING: ' . $notice;
        }

        $shippedSkills = $previous['recorded'];
        foreach (SkillsDistributor::takeShipped() as $folder => $names) {
            $shippedSkills[$this->relativeToProject($folder, $projectRoot)] = $names;
        }

        $markerDir = $projectRoot . '/.marko';
        if (!is_dir($markerDir)) {
            mkdir($markerDir, 0755, true);
        }
        file_put_contents($marker, json_encode([
            'agents' => $ctx->selectedAgents,
            'shippedSkills' => $shippedSkills,
            'installedAt' => date(DateTimeInterface::ATOM),
        ], JSON_PRETTY_PRINT));

        if ($ctx->updateGitignore) {
            $this->updateGitignore($projectRoot);
        }

        $this->warmFrameworkCaches($projectRoot, $markoBin, $progress);
        $this->buildDocsIndex($projectRoot, $markoBin, $progress);

        return ['status' => 'installed', 'log' => $this->log, 'failures' => $failures];
    }

    /**
     * Fail before anything is written or asked when there is nothing to
     * install: no agent, or a name that is not an agent. Returns without
     * checking when a prior install makes install() skip.
     *
     * @throws DevAiInstallException
     */
    public function assertInstallable(
        InstallationContext $ctx,
        string $projectRoot,
    ): void {
        if (
            $this->hasPriorInstall($projectRoot . '/.marko/devai.json')
            && !$ctx->force
        ) {
            return;
        }

        $valid = array_keys($this->registry->all($projectRoot));

        if ($ctx->selectedAgents === []) {
            throw DevAiInstallException::noAgentsSelected($valid);
        }

        $unknown = array_values(array_diff($ctx->selectedAgents, $valid));

        if ($unknown !== []) {
            throw DevAiInstallException::unknownAgents($unknown, $valid);
        }
    }

    /**
     * A marker with an empty agents list is what an install that configured
     * nothing left behind, so it is not a prior install. A marker that cannot
     * be read or has no agents key still is.
     */
    private function hasPriorInstall(
        string $marker,
    ): bool {
        if (!is_file($marker)) {
            return false;
        }

        $decoded = json_decode((string) file_get_contents($marker), true);

        return !(
            is_array($decoded)
            && ($decoded['agents'] ?? null) === []
        );
    }

    /**
     * Compile discovery cache and rebuild the code index so the first
     * `mcp:serve` handshake hits the fast path instead of lazily compiling.
     *
     * Failures are non-fatal: a missing command (e.g. marko/codeindexer is not
     * installed) exits non-zero, which is logged as a helpful warning and
     * does not abort the install.
     */
    private function warmFrameworkCaches(
        string $projectRoot,
        string $markoBin,
        callable $progress,
    ): void {
        $commands = [
            'discovery:cache' => '[discovery] compiled discovery cache',
            'indexer:rebuild' => '[indexer] rebuilt code index',
        ];

        foreach ($commands as $command => $successMessage) {
            $progress('Running marko ' . $command . '…');
            $result = $this->runner->run($markoBin, [$command]);

            if (($result['exitCode'] ?? 1) === 0) {
                $this->log[] = $successMessage;
            } else {
                $stderr = trim((string) ($result['stderr'] ?? ''));
                $hint = $stderr === '' ? '' : " ($stderr)";
                $this->log[] = "[cache] $command failed$hint — re-run `marko $command` manually";
            }
        }
    }

    /**
     * Build the docs search index so search_docs is wired and queryable
     * by the time devai:install returns.
     *
     * devai requires only the marko/docs contract — the search driver is a
     * separate package. When a known driver is installed we build its index so
     * search_docs works immediately. When no driver is installed we skip
     * gracefully and tell the user how to add one — a bare install is valid,
     * just without docs search.
     */
    private function buildDocsIndex(
        string $projectRoot,
        string $markoBin,
        callable $progress,
    ): void {
        $package = $this->docsDriverResolver->installedDriver($projectRoot);

        if ($package === null) {
            $this->log[] = '[docs] no search driver installed — run `composer require marko/docs-fts`'
                . ' then `marko docs-fts:build` to enable search_docs';

            return;
        }

        $command = $this->docsDriverResolver->buildCommand($package);
        $driver = substr($package, (int) strpos($package, '/') + 1);

        $progress("Building docs search index ($driver)…");
        $result = $this->runner->run($markoBin, [$command]);

        if (($result['exitCode'] ?? 1) === 0) {
            $this->log[] = "[$driver] built docs search index";

            return;
        }

        $stderr = trim((string) ($result['stderr'] ?? ''));
        $hint = $stderr === '' ? '' : " ($stderr)";
        $this->log[] = "[$driver] index build failed$hint — re-run `marko $command` manually";
    }

    /**
     * Read the skill names devai recorded per skills folder from the install marker.
     * Returns empty maps on first install or if the marker is malformed.
     *
     * `recorded` is what the marker says per folder and is kept for folders that
     * are not synced in this run; `handed` is what the agents receive.
     *
     * @param list<string> $collected skill names collected in this run
     * @return array{recorded: array<string, list<string>>, handed: array<string, list<string>>} project-relative folder => names
     */
    private function readPreviouslyShipped(
        string $markerPath,
        array $collected,
    ): array {
        $none = ['recorded' => [], 'handed' => []];
        if (!is_file($markerPath)) {
            return $none;
        }
        $decoded = json_decode((string) file_get_contents($markerPath), true);
        if (!is_array($decoded)) {
            return $none;
        }

        $shipped = $decoded['shippedSkills'] ?? [];
        if (!is_array($shipped)) {
            $shipped = [];
        }
        if (!array_is_list($shipped)) {
            $previous = $none;
            foreach ($shipped as $folder => $folderNames) {
                if (
                    !is_string($folder)
                    || !is_array($folderNames)
                    || !array_is_list($folderNames)
                ) {
                    continue;
                }
                $names = $this->readSkillNames($folderNames, $collected);
                $previous['recorded'][(string) $folder] = $names['recorded'];
                $previous['handed'][(string) $folder] = $names['handed'];
            }

            return $previous;
        }

        // An old marker: one flat list for all agents. It is read once and
        // handed only to the folders that old versions wrote for the agents in
        // the marker. A stale devai copy in those folders is refreshed, so the
        // names collected in this run count as shipped there too.
        $names = $this->readSkillNames($shipped, $collected);
        $previous = $none;
        $markerAgents = $decoded['agents'] ?? [];
        foreach (is_array($markerAgents) ? $markerAgents : [] as $agent) {
            if (
                is_string($agent)
                && isset(self::OLD_SKILL_FOLDERS[$agent])
            ) {
                $folder = self::OLD_SKILL_FOLDERS[$agent];
                $previous['recorded'][$folder] = $names['recorded'];
                $previous['handed'][$folder] = array_values(array_unique([...$names['recorded'], ...$collected]));
            }
        }

        return $previous;
    }

    /**
     * The marker may be committed to (and so planted in) a repository, and the
     * names are later joined onto paths that get recursively deleted. Only
     * single, safe path segments are recorded; anything else is dropped loudly
     * rather than trusted. A refused name that this run collects is still handed
     * to the agent, because a collected name is written, never deleted.
     *
     * @param array<mixed> $names
     * @param list<string> $collected
     * @return array{recorded: list<string>, handed: list<string>}
     */
    private function readSkillNames(
        array $names,
        array $collected,
    ): array {
        $recorded = [];
        $handed = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }
            if (!SkillsDistributor::isValidSkillName($name)) {
                $this->log[] = '[skills] WARNING: ignoring invalid shippedSkills entry '
                    . json_encode(
                        $name,
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                    )
                    . ' in .marko/devai.json — it will not be cleaned up. The marker may have been tampered with.';
                if (in_array($name, $collected, true)) {
                    $handed[] = $name;
                }
                continue;
            }
            $recorded[] = $name;
            $handed[] = $name;
        }

        return ['recorded' => $recorded, 'handed' => $handed];
    }

    /**
     * Extract top-level skill names (matching skill directory names) from the
     * collected bundles. The bundle's `skills` map uses keys like
     * "skill-name/SKILL.md" or "skill-name/examples/foo.php" — we want the
     * unique first segment.
     *
     * @param list<SkillBundle> $bundles
     * @return list<string>
     */
    private function extractSkillNames(
        array $bundles,
    ): array {
        $names = [];
        foreach ($bundles as $bundle) {
            foreach (array_keys($bundle->skills) as $relativePath) {
                $names[explode('/', (string) $relativePath, 2)[0]] = true;
            }
        }

        // A name such as "2024" becomes an int array key.
        return array_map(strval(...), array_keys($names));
    }

    private function relativeToProject(
        string $folder,
        string $projectRoot,
    ): string {
        $prefix = $projectRoot . '/';

        return str_starts_with($folder, $prefix)
            ? substr($folder, strlen($prefix))
            : $folder;
    }

    /**
     * Resolve the absolute path to the marko CLI binary for this project.
     *
     * MCP servers are spawned by the agent (Codex, Cursor, etc.) whose working
     * directory is not guaranteed to be the project root — and the project root
     * has no `marko` file (the binary lives in `vendor/bin/marko`). Registering
     * an absolute path makes the spawn reliable regardless of cwd or PATH.
     */
    private function resolveMarkoBin(
        string $projectRoot,
    ): string {
        return $projectRoot . '/vendor/bin/marko';
    }

    private function updateGitignore(
        string $projectRoot,
    ): void {
        $path = $projectRoot . '/.gitignore';
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $lines = ['# marko/devai generated files', '.marko/'];
        $additions = '';
        foreach ($lines as $l) {
            if (str_contains($existing, $l)) {
                continue;
            }
            $additions .= $l . "\n";
        }
        if ($additions !== '') {
            $separator = ($existing !== '' && !str_ends_with($existing, "\n"))
                ? "\n"
                : '';
            file_put_contents($path, $existing . $separator . $additions);
        }
    }
}
