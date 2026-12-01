<?php

declare(strict_types=1);

namespace Marko\DevAi\Guidelines;

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\Config\ConfigRepositoryInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;

class GuidelinesAggregator
{
    private const string GUIDELINES_REL_PATH = '/resources/ai/guidelines.md';

    private readonly string $devaiPackageRoot;

    private readonly PackageAllowlist $allowlist;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly ModuleWalker $walker,
        ?string $devaiPackageRoot = null,
        ?ConfigRepositoryInterface $config = null,
    ) {
        $this->devaiPackageRoot = $devaiPackageRoot ?? dirname(__DIR__, 2);
        $this->allowlist = new PackageAllowlist($config);
    }

    /**
     * Whether a package ships with Marko itself. Guidelines from any other package are
     * third-party: they are labelled as such in the rendered output and are subject
     * to the devai.guidelines.allow_packages allowlist.
     */
    public static function isFirstParty(
        string $packageName,
    ): bool {
        return PackageAllowlist::isFirstParty($packageName);
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @return array<string, string> packageName => guidelines markdown
     * @throws DevAiInstallException when devai.guidelines.allow_packages is neither null nor a list of package names
     */
    public function aggregate(): array
    {
        $this->allowlist->assertValid();
        $this->warnings = [];

        $guidelines = [];

        $coreGuidelinesPath = $this->devaiPackageRoot . '/resources/ai/guidelines/core.md';
        if (is_file($coreGuidelinesPath)) {
            $guidelines['marko/core'] = (string) file_get_contents($coreGuidelinesPath);
        }

        // Discover and aggregate per-package guidelines
        foreach ($this->walker->walk() as $module) {
            if (!$this->allowlist->allows($module->name)) {
                continue;
            }

            $path = $module->path . self::GUIDELINES_REL_PATH;
            if (
                !is_link($path)
                && !is_file($path)
            ) {
                continue;
            }

            if (
                is_link($path)
                || is_link($module->path . '/resources/ai')
                || is_link($module->path . '/resources')
            ) {
                $this->warnings[] = "Guidelines from $module->name are behind a symlink (skipped): resources/ai/guidelines.md must be a real file inside its package.";

                continue;
            }

            $guidelines[$module->name] = (string) file_get_contents($path);
        }

        // Sort deterministically: core first, then alphabetical
        $sorted = [];
        if (isset($guidelines['marko/core'])) {
            $sorted['marko/core'] = $guidelines['marko/core'];
            unset($guidelines['marko/core']);
        }
        ksort($guidelines);

        return $sorted + $guidelines;
    }
}
