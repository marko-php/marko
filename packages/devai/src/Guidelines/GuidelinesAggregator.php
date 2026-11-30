<?php

declare(strict_types=1);

namespace Marko\DevAi\Guidelines;

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\Config\ConfigRepositoryInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;

readonly class GuidelinesAggregator
{
    private const string GUIDELINES_REL_PATH = '/resources/ai/guidelines.md';

    private string $devaiPackageRoot;

    private PackageAllowlist $allowlist;

    public function __construct(
        private ModuleWalker $walker,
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
     * @return array<string, string> packageName => guidelines markdown
     * @throws DevAiInstallException when devai.guidelines.allow_packages is neither null nor a list of package names
     */
    public function aggregate(): array
    {
        $this->allowlist->assertValid();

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
            if (is_file($path)) {
                $guidelines[$module->name] = (string) file_get_contents($path);
            }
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
