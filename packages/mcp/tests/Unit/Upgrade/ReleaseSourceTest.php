<?php

declare(strict_types=1);

use Marko\Mcp\Exceptions\UpgradeException;
use Marko\Mcp\Upgrade\ReleaseSource;
use Marko\Mcp\Upgrade\RemoteFile;

/**
 * Answers every address with the given body and remembers the addresses, so no test uses the network.
 */
class ReleaseSourceRemoteFile extends RemoteFile
{
    /** @var list<string> */
    public array $urls = [];

    public function __construct(
        private readonly string $body,
    ) {}

    public function get(
        string $url,
    ): string {
        $this->urls[] = $url;

        return $this->body;
    }
}

function releaseSourceRemoteFile(
    string $body,
): ReleaseSourceRemoteFile {
    return new ReleaseSourceRemoteFile($body);
}

/**
 * @param list<string> $versions
 */
function releaseSourcePackagistFile(
    array $versions,
): string {
    return json_encode(['packages' => ['marko/core' => array_map(
        fn (string $version): array => ['version' => $version],
        $versions,
    )]], JSON_THROW_ON_ERROR);
}

describe('ReleaseSource', function (): void {
    it('finds the highest stable version, whatever the order', function (): void {
        $remoteFile = releaseSourceRemoteFile(releaseSourcePackagistFile(
            ['0.9.0', 'v0.10.0', '1.0.0-beta1', 'dev-develop', '0.10.x-dev', '0.2.0'],
        ));

        expect(new ReleaseSource($remoteFile)->latestVersion())->toBe('0.10.0')
            ->and($remoteFile->urls)->toBe(['https://repo.packagist.org/p2/marko/core.json']);
    });

    it('finds the highest patch of one minor version', function (): void {
        $releaseSource = new ReleaseSource(releaseSourceRemoteFile(releaseSourcePackagistFile(
            ['0.18.0', '0.17.2', 'v0.17.10', '0.17.11-RC1', '0.1.5'],
        )));

        expect($releaseSource->latestVersion('0.17'))->toBe('0.17.10')
            ->and(fn (): string => $releaseSource->latestVersion('0.16'))
            ->toThrow(UpgradeException::class, 'Packagist has no stable release of marko/core 0.16');
    });

    it('finds every minor release between two versions, oldest first', function (): void {
        $releaseSource = new ReleaseSource(releaseSourceRemoteFile(releaseSourcePackagistFile(
            ['0.11.0', 'v0.10.1', '0.10.0', '0.8.3', '0.9.0', '0.12.0-beta1', 'dev-develop', '0.13.0', '0.7.0'],
        )));

        expect($releaseSource->releasesBetween('0.8.1', '0.11.0'))->toBe(['0.9', '0.10', '0.11'])
            // A minor with only a pre-release has no stable version
            ->and($releaseSource->releasesBetween('0.11', '0.13'))->toBe(['0.13'])
            // A target that was never released is not an upgrade with nothing to read
            ->and(fn (): array => $releaseSource->releasesBetween('0.13', '0.14'))
            ->toThrow(UpgradeException::class, 'Packagist has no stable release of marko/core 0.14')
            ->and(fn (): array => $releaseSource->releasesBetween('0.11', '0.12'))
            ->toThrow(UpgradeException::class, 'Packagist has no stable release of marko/core 0.12');
    });

    it('downloads the page of each release from the tag of the target version', function (): void {
        $remoteFile = releaseSourceRemoteFile("Text.\n");
        $releaseSource = new ReleaseSource($remoteFile);

        $first = $releaseSource->page('0.19.0', '0.18');
        $releaseSource->page('0.19.0', '0.19');

        $guides = 'https://raw.githubusercontent.com/marko-php/marko/0.19.0/packages/docs-markdown/docs/guides';

        expect($first)->toBe("Text.\n")
            ->and($remoteFile->urls)->toBe(["$guides/upgrading/0-18.md", "$guides/upgrading/0-19.md"]);
    });

    it('leaves out the frontmatter and keeps the rest of the page exactly', function (): void {
        $rest = "\nIntro.\r\n\n---\n\n## Changes\n\n```yaml\n---\ntitle: kept\n---\n```\n";
        $page = fn (string $body): string => new ReleaseSource(releaseSourceRemoteFile($body))->page('0.18.0', '0.18');

        expect($page("---\ntitle: Upgrading\nsidebar:\n  hidden: true\n---\n$rest"))->toBe($rest)
            ->and($page("---\r\ntitle: Upgrading\r\n---\r\n$rest"))->toBe($rest)
            // Without frontmatter, a rule further down is text
            ->and($page("Intro.\n\n---\n\nMore.\n\n---\n"))->toBe("Intro.\n\n---\n\nMore.\n\n---\n");
    });

    it('refuses a version that is not three numbers before any request', function (string $version): void {
        $remoteFile = releaseSourceRemoteFile('');

        expect(fn (): string => new ReleaseSource($remoteFile)->page($version, '0.18'))
            ->toThrow(UpgradeException::class, 'is not a release version')
            ->and($remoteFile->urls)->toBeEmpty();
    })->with(['0.18', 'v0.18.0', '0.18.0-beta1', "0.18.0\n", '0.18.0/../x', '']);

    it('refuses an answer from Packagist that it cannot read', function (string $answer): void {
        $releaseSource = new ReleaseSource(releaseSourceRemoteFile($answer));

        expect(fn (): string => $releaseSource->latestVersion())
            ->toThrow(
                UpgradeException::class,
                'Cannot read the answer of https://repo.packagist.org/p2/marko/core.json',
            );
    })->with([
        'not JSON' => '<html>Down for maintenance</html>',
        'not an object' => '"marko"',
        'no packages' => '{}',
        'no list of releases' => '{"packages": {"marko/core": "0.18.0"}}',
        'a release that is not an object' => '{"packages": {"marko/core": ["0.18.0"]}}',
        'a release without a version' => '{"packages": {"marko/core": [{}]}}',
        'a version that is not text' => '{"packages": {"marko/core": [{"version": 18}]}}',
    ]);
});
