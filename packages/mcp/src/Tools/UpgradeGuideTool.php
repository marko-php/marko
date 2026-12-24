<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools;

use JsonException;
use Marko\Mcp\Exceptions\UpgradeException;
use Marko\Mcp\Upgrade\InstalledMarko;
use Marko\Mcp\Upgrade\ReleaseNotes;
use Marko\Mcp\Upgrade\ReleaseSource;

class UpgradeGuideTool implements ToolHandlerInterface
{
    /** A version as it is passed in or installed: two or three numbers, with or without a "v" */
    private const string VERSION = '/\Av?\d+\.\d+(\.\d+)?\z/';

    /** A release with its own upgrade page: two numbers */
    private const string RELEASE = '/\Av?\d+\.\d+\z/';

    /** @var array<string, list<string>> "0.16 0.18" => the releases between them, so that paging does not ask again */
    private array $ranges = [];

    /** @var array<string, array<string, ReleaseNotes>> tag => release => its page, so that it is downloaded once */
    private array $notes = [];

    public function __construct(
        private readonly InstalledMarko $installedMarko,
        private readonly ReleaseSource $releaseSource,
    ) {}

    public static function definition(
        InstalledMarko $installedMarko,
        ReleaseSource $releaseSource,
    ): ToolDefinition {
        return new ToolDefinition(
            'upgrade_guide',
            'Return the official Marko upgrade notes for every release between two versions. '
                . 'Call this before upgrading Marko, and before running Composer to do it.',
            [
                'type' => 'object',
                'properties' => [
                    'from' => [
                        'type' => 'string',
                        'description' => 'Version to upgrade from, such as "0.17" (default: the installed version)',
                    ],
                    'to' => [
                        'type' => 'string',
                        'description' => 'Version to upgrade to, such as "0.18" (default: the latest stable release)',
                    ],
                    'release' => [
                        'type' => 'string',
                        'description' => 'Release to read in full, such as "0.18" (default: the overview of all)',
                    ],
                    'page' => ['type' => 'integer', 'description' => 'Page of that release, such as 2 (default: 1)'],
                ],
            ],
            new self($installedMarko, $releaseSource),
        );
    }

    /**
     * @throws JsonException
     */
    public function handle(
        array $arguments,
    ): array {
        // An exception that leaves the tool loses its suggestion in JsonRpcProtocol
        try {
            return $this->answer($arguments);
        } catch (UpgradeException $exception) {
            return $this->error($exception);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{content: list<array{type: string, text: string}>}
     * @throws UpgradeException|JsonException
     */
    private function answer(
        array $arguments,
    ): array {
        $this->assertReadable($arguments);

        $from = $this->withoutV($arguments['from'] ?? $this->installedVersion());
        $to = $this->target($arguments['to'] ?? null);
        $releases = $this->releases($from, $to);

        if (isset($arguments['release'])) {
            $version = $this->withoutV($arguments['release']);
            $release = array_find($releases, fn (ReleaseNotes $release): bool => $release->release === $version);

            if ($release === null) {
                throw UpgradeException::releaseNotInUpgrade(
                    release: $version,
                    from: $from,
                    to: $to,
                    releases: array_map(fn (ReleaseNotes $release): string => $release->release, $releases),
                );
            }

            return $this->page($release, $arguments['page'] ?? 1);
        }

        return $this->text(
            $releases === []
                ? $this->nothingToRead($from, $to)
                : $this->overview($from, $to, $releases),
        );
    }

    /**
     * Refuses arguments that make no sense, before any request is made.
     *
     * @param array<string, mixed> $arguments
     * @throws UpgradeException
     */
    private function assertReadable(
        array $arguments,
    ): void {
        foreach (['from' => self::VERSION, 'to' => self::VERSION, 'release' => self::RELEASE] as $name => $pattern) {
            if (
                isset($arguments[$name])
                && preg_match($pattern, $arguments[$name]) !== 1
            ) {
                throw UpgradeException::unreadableVersion(argument: $name, value: $arguments[$name]);
            }
        }

        if (
            isset($arguments['page'])
            && !isset($arguments['release'])
        ) {
            throw UpgradeException::pageWithoutRelease();
        }
    }

    /**
     * @throws UpgradeException
     */
    private function installedVersion(): string
    {
        $version = $this->installedMarko->version();

        // A development version, such as dev-develop, cannot be compared with a release
        if (preg_match(self::VERSION, (string) $version) !== 1) {
            throw UpgradeException::installedVersionUnknown($version);
        }

        return $version;
    }

    /**
     * @return array{content: list<array{type: string, text: string}>}
     */
    private function text(
        string $text,
    ): array {
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @return list<ReleaseNotes> oldest first
     * @throws UpgradeException
     */
    private function releases(
        string $from,
        string $to,
    ): array {
        $this->assertNotOlder($from, $to);
        $fromMinor = ReleaseSource::minorOf($from);
        $toMinor = ReleaseSource::minorOf($to);

        // Within one minor version there are no notes to read
        if ($fromMinor === $toMinor) {
            return [];
        }

        $this->ranges["$fromMinor $toMinor"] ??= $this->releaseSource->releasesBetween($from, $to);

        return array_map(
            fn (string $release): ReleaseNotes => $this->notes[$to][$release]
                ??= new ReleaseNotes($release, $this->releaseSource->page($to, $release)),
            $this->ranges["$fromMinor $toMinor"],
        );
    }

    /**
     * A version of two numbers stands for the highest patch of its minor, so only the minors are
     * compared then.
     *
     * @throws UpgradeException
     */
    private function assertNotOlder(
        string $from,
        string $to,
    ): void {
        $hasPatches = substr_count($from, '.') === 2
            && substr_count($to, '.') === 2;

        if (
            version_compare(ReleaseSource::minorOf($to), ReleaseSource::minorOf($from), '<')
            || (
                $hasPatches
                && version_compare($to, $from, '<')
            )
        ) {
            throw UpgradeException::olderTarget(from: $from, to: $to);
        }
    }

    private function nothingToRead(
        string $from,
        string $to,
    ): string {
        return $from === $to
            ? "Marko $to is up to date: there is nothing to do."
            : "No upgrade notes are needed from $from to $to, a patch release: only the Composer update.";
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function error(
        UpgradeException $exception,
    ): array {
        $text = 'Error: ' . $exception->getMessage() . "\nSuggestion: " . $exception->getSuggestion();

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }

    /**
     * The release the upgrade goes to, with three numbers.
     *
     * @throws UpgradeException
     */
    private function target(
        ?string $to,
    ): string {
        if ($to === null) {
            return $this->releaseSource->latestVersion();
        }

        $to = $this->withoutV($to);

        // Two numbers stand for the highest patch of that minor
        return substr_count($to, '.') === 1
            ? $this->releaseSource->latestVersion($to)
            : $to;
    }

    private function withoutV(
        string $version,
    ): string {
        return str_starts_with($version, 'v') ? substr($version, 1) : $version;
    }

    /**
     * One header line, then the text exactly as it is in the upgrade page of the release.
     *
     * @return array{content: list<array{type: string, text: string}>}
     * @throws UpgradeException
     */
    private function page(
        ReleaseNotes $release,
        int $page,
    ): array {
        $pages = $release->pages();
        $count = count($pages);

        if (!isset($pages[$page - 1])) {
            throw UpgradeException::pageOutOfRange(release: $release->release, page: $page, pages: $count);
        }

        return $this->text("$release->release, page $page of $count\n" . $pages[$page - 1]);
    }

    /**
     * The overview has no pages, so the index comes first: an agent that cuts a long answer still
     * knows what to read.
     *
     * @param list<ReleaseNotes> $releases oldest first
     * @throws JsonException
     */
    private function overview(
        string $from,
        string $to,
        array $releases,
    ): string {
        $text = "Installed version: $from\nTarget version: $to\n\n"
            . "Releases to pass, oldest first. Read every page of each one with upgrade_guide and these arguments:\n";

        foreach ($releases as $release) {
            $count = count($release->pages());
            $arguments = json_encode(
                ['release' => $release->release, 'from' => $from, 'to' => $to, 'page' => 1],
                JSON_THROW_ON_ERROR,
            );
            $text .= sprintf(
                "- %s, %d %s: %s\n",
                $release->release,
                $count,
                $count === 1 ? 'page' : 'pages',
                $arguments,
            );
        }

        $text .= "Links that start with /docs/ are on https://marko.build.\n\n";

        return $text . implode("\n", array_map($this->summary(?), $releases));
    }

    /**
     * The intro of a release and its section headings. Its page does not name it, so a line does.
     */
    private function summary(
        ReleaseNotes $release,
    ): string {
        $text = "# Marko $release->release\n" . $release->overview();

        foreach ($release->headings() as $heading) {
            $text .= "- $heading\n";
        }

        return $text;
    }
}
