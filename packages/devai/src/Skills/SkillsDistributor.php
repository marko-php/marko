<?php

declare(strict_types=1);

namespace Marko\DevAi\Skills;

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\Config\ConfigRepositoryInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;
use Marko\DevAi\Guidelines\PackageAllowlist;
use Marko\DevAi\ValueObject\SkillBundle;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class SkillsDistributor
{
    /**
     * The package whose skills Marko's own Claude Code plugin ships.
     */
    public const string CORE_SKILLS_PACKAGE = 'marko/claude-plugins';

    private const string MODULE_SKILLS_REL_PATH = '/resources/ai/skills';

    private const string CANONICAL_SKILLS_REL_PATH = '/packages/claude-plugins/plugins/marko-skills/skills';

    private const string VENDOR_SKILLS_REL_PATH = '/vendor/marko/claude-plugins/plugins/marko-skills/skills';

    /**
     * A skill name is a single, lowercase path segment. Anything else (path
     * separators, `..`, leading dots, NUL bytes, trailing newlines) is refused
     * before it is ever joined onto a filesystem path.
     */
    private const string SKILL_NAME_PATTERN = '/\A[a-z0-9][a-z0-9._-]*\z/';

    /** @var list<string> */
    private array $warnings = [];

    /**
     * Orphan-cleanup notices from the static sync path, drained by the
     * installation orchestrator into the command output.
     *
     * @var list<string>
     */
    private static array $notices = [];

    /**
     * Names written per synced target folder, drained by the installation
     * orchestrator into the install marker.
     *
     * @var array<string, list<string>>
     */
    private static array $shipped = [];

    private readonly string $projectRoot;

    private readonly PackageAllowlist $allowlist;

    public function __construct(
        private readonly ModuleWalker $walker,
        ?string $projectRoot = null,
        ?ConfigRepositoryInterface $config = null,
    ) {
        $this->allowlist = new PackageAllowlist($config);
        // Default: devai lives at <projectRoot>/packages/devai/ (monorepo)
        // or <projectRoot>/vendor/marko/devai/ (external) — walk up to find project root
        $this->projectRoot = $projectRoot ?? dirname(__DIR__, 4);
    }

    /**
     * @return list<SkillBundle>
     * @throws DevAiInstallException when devai.guidelines.allow_packages is neither null nor a list of package names
     */
    public function collect(): array
    {
        $this->allowlist->assertValid();

        $this->warnings = [];
        $bundles = [];
        $seenSkillNames = [];

        $coreSkillsDir = $this->resolveCoreSkillsDir();
        if (
            $coreSkillsDir !== null
            && is_dir($coreSkillsDir)
        ) {
            foreach ($this->collectFromDir($coreSkillsDir, self::CORE_SKILLS_PACKAGE, $seenSkillNames) as $b) {
                $bundles[] = $b;
            }
        }

        foreach ($this->walker->walk() as $module) {
            if (!$this->allowlist->allows($module->name)) {
                continue;
            }

            $skillsDir = $module->path . self::MODULE_SKILLS_REL_PATH;
            if (is_dir($skillsDir)) {
                foreach ($this->collectFromDir($skillsDir, $module->name, $seenSkillNames) as $b) {
                    $bundles[] = $b;
                }
            }
        }

        return $bundles;
    }

    private function resolveCoreSkillsDir(): ?string
    {
        // Monorepo: packages/claude-plugins/ exists at project root
        $monorepoPath = $this->projectRoot . self::CANONICAL_SKILLS_REL_PATH;
        if (is_dir($monorepoPath)) {
            return $monorepoPath;
        }

        // External project: installed via Composer
        $vendorPath = $this->projectRoot . self::VENDOR_SKILLS_REL_PATH;
        if (is_dir($vendorPath)) {
            return $vendorPath;
        }

        return null;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Write bundles into a target dir, creating nested subdirectories as needed.
     * Does NOT remove orphans — safe for agent-managed dirs that may also contain
     * user-installed skills.
     *
     * @param list<SkillBundle> $bundles
     * @return array<string, true> top-level skill names that were written
     */
    public static function writeBundles(
        array $bundles,
        string $targetDir,
    ): array {
        $written = [];

        foreach ($bundles as $bundle) {
            foreach ($bundle->skills as $relativePath => $content) {
                $target = $targetDir . '/' . $relativePath;
                $dir = dirname($target);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }
                file_put_contents($target, $content);
                $written[explode('/', $relativePath, 2)[0]] = true;
            }
        }

        return $written;
    }

    /**
     * Write current bundles AND remove orphans from prior installs.
     *
     * "Orphan" = a skill directory at the target whose name appears in
     * $previouslyShipped (i.e. devai shipped it before) but is NOT in the
     * current $bundles. User-authored skills in the same directory are left
     * untouched because they were never in $previouslyShipped.
     *
     * $previouslyShipped comes from `.marko/devai.json`, which may be committed
     * to (and therefore planted in) a repository. Names that are not a single
     * safe path segment, orphans that are symlinks, and orphans that do not
     * resolve to a direct child of $targetDir are skipped and reported via
     * takeNotices() — never deleted.
     *
     * @param list<SkillBundle> $bundles
     * @param list<string> $previouslyShipped top-level skill names devai shipped on the prior install
     */
    public static function syncBundles(
        array $bundles,
        string $targetDir,
        array $previouslyShipped,
    ): void {
        $writable = [];
        foreach ($bundles as $bundle) {
            $name = (string) explode('/', (string) array_key_first($bundle->skills), 2)[0];
            $folder = $targetDir . '/' . $name;
            if (
                (
                    is_link($folder)
                    || file_exists($folder)
                )
                && !in_array($name, $previouslyShipped, true)
            ) {
                if (!self::folderHoldsExactly($folder, $bundle->skills)) {
                    $notice = "Did not write skill '$name' from " . explode(':', $bundle->bundleName, 2)[0]
                        . " to $folder: devai has no record of writing this folder. Rename it to keep it,"
                        . " or delete it and run `marko devai:update` to get the package's skill.";
                    if (!in_array($notice, self::$notices, true)) {
                        self::$notices[] = $notice;
                    }
                    continue;
                }
                if (is_link($folder)) {
                    continue;
                }
            }
            $writable[] = $bundle;
        }

        $written = self::writeBundles($writable, $targetDir);
        self::$shipped[$targetDir] = array_map(strval(...), array_keys($written));

        foreach ($previouslyShipped as $priorName) {
            if (isset($written[$priorName])) {
                continue;
            }
            if (!self::isValidSkillName($priorName)) {
                self::$notices[] = 'Refusing to remove previously-shipped skill ' . self::describeName($priorName)
                    . " from $targetDir: not a valid skill name (expected lowercase letters, digits, '.', '_' or '-',"
                    . ' starting with a letter or digit). Check .marko/devai.json for tampering.';
                continue;
            }
            $orphanDir = $targetDir . '/' . $priorName;
            if (is_link($orphanDir)) {
                self::$notices[] = "Refusing to remove previously-shipped skill '$priorName' from $targetDir: it is a"
                    . ' symlink. Remove it manually if it is no longer needed.';
                continue;
            }
            if (!is_dir($orphanDir)) {
                continue;
            }
            if (realpath(dirname($orphanDir)) !== realpath($targetDir)) {
                self::$notices[] = "Refusing to remove previously-shipped skill '$priorName': it does not resolve"
                    . " to a directory directly inside $targetDir.";
                continue;
            }
            self::removeDir($orphanDir);
        }
    }

    /**
     * Whether a skill name is a single safe, lowercase path segment.
     */
    public static function isValidSkillName(
        string $name,
    ): bool {
        return preg_match(self::SKILL_NAME_PATTERN, $name) === 1;
    }

    /**
     * Drain the notices recorded by syncBundles().
     *
     * @return list<string>
     */
    public static function takeNotices(): array
    {
        $notices = self::$notices;
        self::$notices = [];

        return $notices;
    }

    /**
     * Drain the skill names syncBundles() wrote, per target folder. A folder
     * that was synced but got no skill has an entry with no names.
     *
     * @return array<string, list<string>>
     */
    public static function takeShipped(): array
    {
        $shipped = self::$shipped;
        self::$shipped = [];

        return $shipped;
    }

    /**
     * Render an untrusted name for a message without letting control
     * characters (NUL, newlines) leak into terminal output.
     */
    private static function describeName(
        string $name,
    ): string {
        return (string) json_encode(
            $name,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * @param array<string, string> $seenSkillNames passed by reference
     * @return list<SkillBundle>
     */
    private function collectFromDir(
        string $skillsDir,
        string $packageName,
        array &$seenSkillNames,
    ): array {
        $skills = [];
        foreach (glob($skillsDir . '/*', GLOB_ONLYDIR) ?: [] as $skillDir) {
            $skillName = basename($skillDir);
            if (isset($seenSkillNames[$skillName])) {
                $this->warnings[] = "Skill conflict: '$skillName' from $packageName already provided by " . $seenSkillNames[$skillName] . ' (using first)';
                continue;
            }

            $skillMdPath = $skillDir . '/SKILL.md';
            if (
                is_link($skillDir)
                || is_link($skillMdPath)
            ) {
                $this->warnings[] = "Skill '$skillName' from $packageName has a symlinked skill directory or SKILL.md (skipped). A skill must be real files inside its package.";
                continue;
            }
            if (!is_file($skillMdPath)) {
                $this->warnings[] = "Skill '$skillName' from $packageName has no SKILL.md (skipped). Every skill directory must contain a SKILL.md.";
                continue;
            }

            $frontmatter = $this->parseFrontmatter((string) file_get_contents($skillMdPath));
            if (!isset($frontmatter['name'], $frontmatter['description'])) {
                $missing = array_values(array_diff(['name', 'description'], array_keys($frontmatter)));
                $this->warnings[] = "Skill '$skillName' from $packageName has SKILL.md missing required frontmatter (" . implode(
                    ', ',
                    $missing,
                ) . '). Skipped — agents cannot auto-discover skills without name and description.';
                continue;
            }
            if ($frontmatter['name'] !== $skillName) {
                $this->warnings[] = "Skill '$skillName' from $packageName has frontmatter name '" . $frontmatter['name'] . "' which does not match its directory name. Skipped — directory and frontmatter name must match.";
                continue;
            }

            $seenSkillNames[$skillName] = $packageName;

            $files = $this->collectFiles($skillDir, $skillName);
            if ($files !== []) {
                $skills[] = new SkillBundle(bundleName: $packageName . ':' . $skillName, skills: $files);
            }
        }

        return $skills;
    }

    /**
     * Extract a flat key/value YAML frontmatter block from the head of a SKILL.md.
     * Only handles the simple `key: value` shape we require — `name` and `description`.
     *
     * @return array<string, string>
     */
    private function parseFrontmatter(
        string $content,
    ): array {
        if (!preg_match('/\A---\R(.*?)\R---\R/s', $content, $matches)) {
            return [];
        }

        $result = [];
        foreach (preg_split('/\R/', $matches[1]) ?: [] as $line) {
            if (!preg_match('/^([A-Za-z0-9_-]+):\s*(.+?)\s*$/', $line, $kv)) {
                continue;
            }
            $value = $kv[2];
            if (
                (
                    str_starts_with($value, '"')
                    && str_ends_with($value, '"')
                )
                || (
                    str_starts_with($value, "'")
                    && str_ends_with($value, "'")
                )
            ) {
                $value = substr($value, 1, -1);
            }
            $result[$kv[1]] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, string> relativePath => content
     */
    private function collectFiles(
        string $skillDir,
        string $skillName,
    ): array {
        $files = [];
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($skillDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iter as $file) {
            if (
                $file->isLink()
                || !$file->isFile()
            ) {
                continue;
            }
            $relative = $skillName . '/' . substr($file->getPathname(), strlen($skillDir) + 1);
            $files[$relative] = (string) file_get_contents($file->getPathname());
        }

        return $files;
    }

    /**
     * Whether the files in $folder are exactly the bundle's files, with the same
     * content. A symlink or a file that is not in the bundle makes it differ.
     *
     * @param array<string, string> $files relativePath => content
     */
    private static function folderHoldsExactly(
        string $folder,
        array $files,
    ): bool {
        if (!is_dir($folder)) {
            return false;
        }

        $found = [];
        $skillName = (string) explode('/', (string) array_key_first($files), 2)[0];
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iter as $file) {
            if ($file->isLink()) {
                return false;
            }
            $found[$skillName . '/' . substr($file->getPathname(), strlen($folder) + 1)] = (string) file_get_contents(
                $file->getPathname(),
            );
        }

        ksort($found);
        ksort($files);

        return $found === $files;
    }

    private static function removeDir(
        string $dir,
    ): void {
        if (!is_dir($dir)) {
            return;
        }
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $f) {
            // Symlinks are unlinked, never followed — a link inside a shipped
            // skill must not take its target down with it.
            ($f->isDir() && !$f->isLink())
                ? rmdir($f->getPathname())
                : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
