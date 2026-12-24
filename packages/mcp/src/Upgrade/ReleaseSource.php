<?php

declare(strict_types=1);

namespace Marko\Mcp\Upgrade;

use Marko\Mcp\Exceptions\UpgradeException;

readonly class ReleaseSource
{
    private const string PACKAGIST_URL = 'https://repo.packagist.org/p2/marko/core.json';

    private const string PAGE_URL = 'https://raw.githubusercontent.com/marko-php/marko/%s/packages/docs-markdown/docs/guides/upgrading/%s.md';

    /** The YAML block at the very start of a docs page, up to the line that closes it */
    private const string FRONTMATTER = '/\A---\r?\n.*?^---\r?\n/ms';

    private const string STABLE_VERSION = '/\Av?(\d+\.\d+\.\d+)\z/';

    private const string RELEASE_TAG = '/\A\d+\.\d+\.\d+\z/';

    public function __construct(
        private RemoteFile $remoteFile,
    ) {}

    /**
     * @throws UpgradeException
     */
    public function latestVersion(
        ?string $minor = null,
    ): string {
        $versions = $this->stableVersions();

        if ($minor !== null) {
            $versions = array_filter($versions, fn (string $version): bool => str_starts_with($version, "$minor."));
        }

        usort($versions, version_compare(?, ?));

        return array_last($versions) ?? throw UpgradeException::noRelease($minor);
    }

    /**
     * @return list<string> the minor versions newer than that of $from and not newer than that of
     *                      $to that have a stable release, such as '0.18', oldest first
     * @throws UpgradeException
     */
    public function releasesBetween(
        string $from,
        string $to,
    ): array {
        $minors = array_map(fn (string $version): string => self::minorOf($version), $this->stableVersions());
        usort($minors, version_compare(?, ?));
        $fromMinor = self::minorOf($from);
        $toMinor = self::minorOf($to);

        if (!in_array($toMinor, $minors, true)) {
            throw UpgradeException::noRelease($toMinor);
        }

        return array_values(array_filter(
            array_unique($minors),
            fn (string $minor): bool => version_compare($minor, $fromMinor, '>')
                && version_compare($minor, $toMinor, '<='),
        ));
    }

    /**
     * The upgrade page of one release, such as '0.18', as it is at the tag of $version.
     *
     * @throws UpgradeException
     */
    public function page(
        string $version,
        string $release,
    ): string {
        // It becomes part of the address
        if (preg_match(self::RELEASE_TAG, $version) !== 1) {
            throw UpgradeException::invalidVersion($version);
        }

        try {
            $page = $this->remoteFile->get(sprintf(self::PAGE_URL, $version, str_replace('.', '-', $release)));
        } catch (UpgradeException $exception) {
            // A release without notes is never left out
            throw $exception->getCode() === 404
                ? UpgradeException::missingPage(release: $release, tag: $version, previous: $exception)
                : $exception;
        }

        return (string) preg_replace(self::FRONTMATTER, '', $page);
    }

    /** The minor of a version, such as '0.18' of '0.18.1' */
    public static function minorOf(
        string $version,
    ): string {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }

    /**
     * @return list<string> the stable versions of marko/core on Packagist, without the "v"
     * @throws UpgradeException
     */
    private function stableVersions(): array
    {
        $versions = [];

        foreach ($this->releases() as $release) {
            if (preg_match(self::STABLE_VERSION, $release['version'], $matches) === 1) {
                $versions[] = $matches[1];
            }
        }

        return $versions;
    }

    /**
     * @return array<array{version: string}> the releases of marko/core, as Packagist lists them
     * @throws UpgradeException
     */
    private function releases(): array
    {
        $data = json_decode($this->remoteFile->get(self::PACKAGIST_URL), true);
        $releases = $data['packages']['marko/core'] ?? null;

        if (
            !is_array($releases)
            || !array_all($releases, fn (mixed $release): bool => is_string($release['version'] ?? null))
        ) {
            throw UpgradeException::unreadableAnswer(self::PACKAGIST_URL);
        }

        return $releases;
    }
}
