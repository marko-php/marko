<?php

declare(strict_types=1);

use Marko\Mcp\Exceptions\UpgradeException;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\UpgradeGuideTool;
use Marko\Mcp\Upgrade\InstalledMarko;
use Marko\Mcp\Upgrade\ReleaseSource;
use Marko\Mcp\Upgrade\RemoteFile;

require_once __DIR__ . '/../../Helpers.php';

const UPGRADE_TOOL_PAGES = [
    '0.16' => "---\ntitle: Upgrading from 0.15 to 0.16\n---\n\nIntro of 0.16.\n",
    '0.17' => "---\ntitle: Upgrading from 0.16 to 0.17\n---\n\nIntro of 0.17.\n\n## APP_URL needs a scheme\n\nAdd https://.\n",
    '0.18' => "---\ntitle: Upgrading from 0.17 to 0.18\n---\n\nIntro of 0.18.\n\n## Config getters are gone\n\nRead the property instead.\n",
];

/**
 * Answers for Packagist and GitHub and remembers the addresses, so no test uses the network.
 * A release without a page is answered with a 404, as GitHub does.
 */
class UpgradeToolRemoteFile extends RemoteFile
{
    /** @var list<string> */
    public array $urls = [];

    /**
     * @param array<string, string|UpgradeException> $pages release => page, or the failure of its download
     * @param list<string> $versions
     */
    public function __construct(
        private readonly array $pages,
        private readonly array $versions,
    ) {}

    public function get(
        string $url,
    ): string {
        $this->urls[] = $url;

        if (str_contains($url, 'packagist.org')) {
            return json_encode(['packages' => ['marko/core' => array_map(
                fn (string $version): array => ['version' => $version],
                $this->versions,
            )]], JSON_THROW_ON_ERROR);
        }

        $page = $this->pages[str_replace('-', '.', basename($url, '.md'))]
            ?? throw UpgradeException::unexpectedStatus(url: $url, status: '404');

        return $page instanceof UpgradeException ? throw $page : $page;
    }
}

/**
 * @param array<string, string|UpgradeException> $pages release => page, or the failure of its download
 * @param list<string> $versions
 */
function upgradeToolRemoteFile(
    array $pages = UPGRADE_TOOL_PAGES,
    array $versions = ['0.18.0', '0.17.1', '0.17.0', '0.16.0'],
): UpgradeToolRemoteFile {
    return new UpgradeToolRemoteFile($pages, $versions);
}

function upgradeToolInstall(
    string $installedJsonPath,
    string $version,
): void {
    file_put_contents($installedJsonPath, json_encode(
        ['packages' => [['name' => 'marko/core', 'version' => $version]]],
        JSON_THROW_ON_ERROR,
    ));
}

/**
 * Call the tool and return its text, prefixed with "ERROR " when the result is an error.
 *
 * @param array<string, mixed> $arguments
 */
function upgradeToolCall(
    string $installedJsonPath,
    RemoteFile $remoteFile,
    array $arguments = [],
): string {
    $definition = UpgradeGuideTool::definition(
        new InstalledMarko($installedJsonPath),
        new ReleaseSource($remoteFile),
    );
    $result = $definition->handler->handle($arguments);

    return ($result['isError'] ?? false ? 'ERROR ' : '') . $result['content'][0]['text'];
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/marko-upgrade-tool-' . bin2hex(random_bytes(8));
    mkdir($this->directory);
    $this->installedJsonPath = $this->directory . '/installed.json';
    upgradeToolInstall($this->installedJsonPath, 'v0.16.0');
});

afterEach(function (): void {
    if (is_file($this->installedJsonPath)) {
        unlink($this->installedJsonPath);
    }

    rmdir($this->directory);
});

it('lists every release between the installed and the latest version, oldest first', function (): void {
    $remoteFile = upgradeToolRemoteFile();

    $text = upgradeToolCall($this->installedJsonPath, $remoteFile);

    expect($text)
        ->toContain('Installed version: 0.16.0')
        ->toContain('Target version: 0.18.0')
        ->toContain("\nIntro of 0.17.\n\n")
        ->toContain("\nIntro of 0.18.\n\n")
        ->not->toContain('Intro of 0.16.')
        ->toContain('- APP_URL needs a scheme')
        ->toContain('- Config getters are gone')
        ->not->toContain('Add https://.')
        ->not->toContain('title:')
        ->and(strpos($text, 'Intro of 0.17.'))->toBeLessThan(strpos($text, 'Intro of 0.18.'))
        ->and(implode(' ', $remoteFile->urls))->toContain('/0.18.0/', '/upgrading/0-17.md', '/upgrading/0-18.md')
        ->not->toContain('/upgrading/0-16.md');
});

/**
 * A 0.18 page longer than two pages of an answer, and a short 0.17 page.
 *
 * @return array<string, string>
 */
function upgradeToolLongPages(): array
{
    $changes = '';

    foreach (range(1, 9) as $number) {
        $changes .= "## Change $number\n\n" . str_repeat("Change $number needs care.\n", 400) . "\n";
    }

    return ['0.17' => UPGRADE_TOOL_PAGES['0.17'], '0.18' => "---\ntitle: 0.18\n---\n\nIntro of 0.18.\n\n$changes"];
}

it('names each release in the overview', function (): void {
    $text = upgradeToolCall($this->installedJsonPath, upgradeToolRemoteFile());

    expect($text)->toContain(
        "on https://marko.build.\n\n"
        . "# Marko 0.17\n\nIntro of 0.17.\n\n- APP_URL needs a scheme\n\n"
        . "# Marko 0.18\n\nIntro of 0.18.\n\n- Config getters are gone\n",
    );
});

it('gives the arguments for reading each release, with from and to', function (): void {
    $text = upgradeToolCall($this->installedJsonPath, upgradeToolRemoteFile(upgradeToolLongPages()));

    expect($text)
        ->toContain('- 0.17, 1 page: {"release":"0.17","from":"0.16.0","to":"0.18.0","page":1}')
        ->toContain('- 0.18, 3 pages: {"release":"0.18","from":"0.16.0","to":"0.18.0","page":1}')
        ->toContain('Links that start with /docs/ are on https://marko.build.')
        ->and(strpos($text, '- 0.18, 3 pages'))->toBeLessThan(strpos($text, 'Intro of 0.17.'));
});

it('returns the full text of one release page by page', function (): void {
    $pages = upgradeToolLongPages();
    $overview = upgradeToolCall($this->installedJsonPath, upgradeToolRemoteFile($pages));
    preg_match('/^- 0\.18, 3 pages: (\{.*\})$/m', $overview, $matches);
    $arguments = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);

    // The printed arguments must not depend on what is installed or published by then
    upgradeToolInstall($this->installedJsonPath, 'v0.18.0');
    $remoteFile = upgradeToolRemoteFile($pages, ['0.19.0', '0.18.0', '0.17.1', '0.17.0']);
    $first = upgradeToolCall($this->installedJsonPath, $remoteFile, $arguments);
    $default = upgradeToolCall($this->installedJsonPath, $remoteFile, array_diff_key($arguments, ['page' => 0]));
    $joined = '';

    foreach (range(1, 3) as $page) {
        $answer = upgradeToolCall($this->installedJsonPath, $remoteFile, [...$arguments, 'page' => $page]);
        [$header, $text] = explode("\n", $answer, 2);
        expect($header)->toBe("0.18, page $page of 3");
        $joined .= $text;
    }

    expect($joined)->toBe(substr($pages['0.18'], strlen("---\ntitle: 0.18\n---\n")))
        ->and($default)->toBe($first);
});

it('downloads the page of a release once for each tag', function (): void {
    $remoteFile = upgradeToolRemoteFile(versions: ['0.18.0', '0.17.1']);
    $handler = UpgradeGuideTool::definition(
        new InstalledMarko($this->installedJsonPath),
        new ReleaseSource($remoteFile),
    )->handler;

    $handler->handle([]);
    $handler->handle(['release' => '0.18', 'to' => '0.18.0']);
    $handler->handle([]);
    $handler->handle(['to' => '0.17.1']);

    $guides = 'https://raw.githubusercontent.com/marko-php/marko/%s/packages/docs-markdown/docs/guides/upgrading/%s.md';
    $packagist = 'https://repo.packagist.org/p2/marko/core.json';

    expect($remoteFile->urls)->toBe([
        // "latest" is asked again by every call that needs it, the releases of a range only once
        $packagist,
        $packagist,
        sprintf($guides, '0.18.0', '0-17'),
        sprintf($guides, '0.18.0', '0-18'),
        $packagist,
        $packagist,
        sprintf($guides, '0.17.1', '0-17'),
    ]);
});

it('accepts a target with two numbers', function (): void {
    $remoteFile = upgradeToolRemoteFile(versions: ['0.18.0', '0.17.1', '0.17.0']);

    $text = upgradeToolCall($this->installedJsonPath, $remoteFile, ['to' => '0.17']);

    expect($text)
        ->toContain('Target version: 0.17.1')
        ->toContain('Intro of 0.17.')
        ->not->toContain('Intro of 0.18.')
        ->and(implode(' ', $remoteFile->urls))->toContain('/0.17.1/')
        ->not->toContain('/0.18.0/');
});

it('accepts versions written with a v', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    $arguments = ['from' => 'v0.16', 'to' => 'v0.18.0'];

    $overview = upgradeToolCall($this->installedJsonPath, $remoteFile, $arguments);
    $page = upgradeToolCall($this->installedJsonPath, $remoteFile, [...$arguments, 'release' => 'v0.17']);

    expect($overview)
        ->toContain("Installed version: 0.16\nTarget version: 0.18.0\n")
        ->toContain('{"release":"0.17","from":"0.16","to":"0.18.0","page":1}')
        ->and($page)->toStartWith("0.17, page 1 of 1\n\nIntro of 0.17.\n");
});

it('says that nothing is needed when the app is up to date, and for a patch release', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    upgradeToolInstall($this->installedJsonPath, 'v0.18.0');
    $upToDate = upgradeToolCall($this->installedJsonPath, $remoteFile);
    upgradeToolInstall($this->installedJsonPath, 'v0.17.0');
    $patch = upgradeToolCall($this->installedJsonPath, $remoteFile, ['to' => '0.17']);
    $minorOnly = upgradeToolCall($this->installedJsonPath, $remoteFile, ['from' => '0.18']);

    expect($upToDate)
        ->toBe('Marko 0.18.0 is up to date: there is nothing to do.')
        ->and($patch)->toBe(
            'No upgrade notes are needed from 0.17.0 to 0.17.1, a patch release: only the Composer update.',
        )
        ->and($minorOnly)->toBe(
            'No upgrade notes are needed from 0.18 to 0.18.0, a patch release: only the Composer update.',
        )
        ->and(implode(' ', $remoteFile->urls))->not->toContain('githubusercontent');
});

it('asks for the installed version when a development version is installed', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    upgradeToolInstall($this->installedJsonPath, 'dev-develop');
    $development = upgradeToolCall($this->installedJsonPath, $remoteFile);
    unlink($this->installedJsonPath);
    $unknown = upgradeToolCall($this->installedJsonPath, $remoteFile);
    $requests = count($remoteFile->urls);
    $withFrom = upgradeToolCall($this->installedJsonPath, $remoteFile, ['from' => '0.17']);

    expect($development)
        ->toStartWith('ERROR Error: The installed Marko version dev-develop cannot be compared with a release')
        ->toContain('Suggestion: Pass "from" with the version the app was built on, such as "0.17".')
        ->and($unknown)->toStartWith('ERROR Error: The installed Marko version is unknown')
        ->and($requests)->toBe(0)
        ->and($withFrom)->toContain('Intro of 0.18.');
});

it('refuses a page or a release that is not part of the upgrade', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    $call = fn (array $arguments): string => upgradeToolCall($this->installedJsonPath, $remoteFile, $arguments);

    $pageAlone = $call(['page' => 2]);
    $requests = count($remoteFile->urls);
    $passed = $call(['release' => '0.16']);
    $tooFar = $call(['release' => '0.18', 'page' => 2]);
    $zero = $call(['release' => '0.18', 'page' => 0]);
    $upToDate = $call(['from' => '0.18.0', 'release' => '0.18']);

    expect($pageAlone)
        ->toStartWith('ERROR Error: "page" needs "release"')
        ->and($requests)->toBe(0)
        ->and($passed)
        ->toStartWith('ERROR Error: Release 0.16 is not part of the upgrade from 0.16.0 to 0.18.0')
        ->toContain('Suggestion: Choose one of these releases: 0.17, 0.18.')
        ->and($tooFar)
        ->toStartWith('ERROR Error: Release 0.18 has no page 2')
        ->toContain('Suggestion: Choose a page from 1 to 1.')
        ->and($zero)->toStartWith('ERROR Error: Release 0.18 has no page 0')
        ->and($upToDate)
        ->toStartWith('ERROR Error: Release 0.18 is not part of the upgrade from 0.18.0 to 0.18.0')
        ->toContain('Suggestion: This upgrade has no release notes to read: leave out "release".');
});

it('returns an error with a suggestion when the notes cannot be downloaded', function (): void {
    $offline = new class () extends RemoteFile
    {
        public function get(
            string $url,
        ): string {
            throw UpgradeException::downloadFailed(url: $url, reason: 'Connection refused');
        }
    };
    $failingPage = upgradeToolRemoteFile([
        ...UPGRADE_TOOL_PAGES,
        '0.17' => UpgradeException::unexpectedStatus(url: 'https://example.com/0-17.md', status: '500'),
    ]);
    // Packagist has nothing newer than 0.18, so 0.19 is not "nothing to do"
    $unpublished = upgradeToolRemoteFile();

    expect(upgradeToolCall($this->installedJsonPath, $offline))
        ->toStartWith('ERROR Error: Cannot download https://repo.packagist.org/p2/marko/core.json: Connection refused')
        ->toContain('Suggestion: Check the connection')
        ->and(upgradeToolCall($this->installedJsonPath, $failingPage))
        ->toStartWith('ERROR Error: Cannot download https://example.com/0-17.md: the server answered with status 500')
        ->and(upgradeToolCall($this->installedJsonPath, $unpublished, ['from' => '0.18', 'to' => '0.19.0']))
        ->toStartWith('ERROR Error: Packagist has no stable release of marko/core 0.19')
        ->toContain('Suggestion: ');
});

it('refuses an upgrade that passes a release without a page', function (): void {
    // 0.18 has no page: it is not skipped
    $gap = upgradeToolRemoteFile(
        [...array_diff_key(UPGRADE_TOOL_PAGES, ['0.18' => '']), '0.19' => "Intro of 0.19.\n"],
        ['0.19.0', '0.18.0', '0.17.0', '0.16.0', '0.15.0', '0.14.0'],
    );
    $call = fn (array $arguments): string => upgradeToolCall($this->installedJsonPath, $gap, $arguments);

    expect($call([]))
        ->toStartWith('ERROR Error: There is no upgrade page for release 0.18 at tag 0.19.0')
        ->toContain('https://github.com/marko-php/marko/releases')
        ->not->toContain('Intro of')
        ->and($call(['release' => '0.17']))
        ->toStartWith('ERROR Error: There is no upgrade page for release 0.18')
        // Older than the first page
        ->and($call(['from' => '0.14.0', 'to' => '0.16.0']))
        ->toStartWith('ERROR Error: There is no upgrade page for release 0.15 at tag 0.16.0');
});

it('refuses a target that is older than the installed version, without downloading a guide', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    upgradeToolInstall($this->installedJsonPath, 'v0.17.1');

    expect(upgradeToolCall($this->installedJsonPath, $remoteFile, ['to' => '0.16.0']))
        ->toStartWith('ERROR Error: Target version 0.16.0 is older than the installed version 0.17.1')
        ->and(upgradeToolCall($this->installedJsonPath, $remoteFile, ['to' => '0.17.0']))
        ->toStartWith('ERROR Error: Target version 0.17.0 is older than the installed version 0.17.1')
        ->and($remoteFile->urls)->toBeEmpty();
});

it('refuses a version or a release it cannot read, before any request', function (array $arguments): void {
    $remoteFile = upgradeToolRemoteFile();

    expect(upgradeToolCall($this->installedJsonPath, $remoteFile, $arguments))
        ->toStartWith('ERROR Error: "' . array_key_first($arguments) . '" is not a version: \'')
        ->toContain('Suggestion: ')
        ->and($remoteFile->urls)->toBeEmpty();
})->with([
    'from a word' => [['from' => 'latest']],
    'from one number' => [['from' => '17']],
    'from a constraint' => [['from' => '^0.17']],
    'to a word' => [['to' => 'latest']],
    'to one number' => [['to' => '0']],
    'to with a path' => [['to' => '0.18.0/../x']],
    'release with three numbers' => [['release' => '0.18.0']],
    'release a word' => [['release' => 'all']],
]);

it('is registered without making a request', function (): void {
    $remoteFile = upgradeToolRemoteFile();
    $container = bootMcpContainer();
    $container->instance(RemoteFile::class, $remoteFile);

    $server = $container->get(McpServer::class);
    $requestsAtStart = $remoteFile->urls;
    $tools = new ReflectionClass(McpServer::class)->getProperty('tools')->getValue($server);

    expect($tools)->toHaveKey('upgrade_guide')
        ->and($requestsAtStart)->toBeEmpty();

    $tools['upgrade_guide']->handler->handle(['from' => '0.16']);

    expect($remoteFile->urls)->not->toBeEmpty();
});

it('declares its arguments with their types, none of them required', function (): void {
    $schema = UpgradeGuideTool::definition(
        new InstalledMarko($this->installedJsonPath),
        new ReleaseSource(upgradeToolRemoteFile()),
    )->inputSchema;

    expect(array_map(fn (array $property): string => $property['type'], $schema['properties']))->toBe([
        'from' => 'string',
        'to' => 'string',
        'release' => 'string',
        'page' => 'integer',
    ])
        ->and($schema)->not->toHaveKey('required')
        ->and($schema['properties']['release']['description'])->toContain('"0.18"');
});
