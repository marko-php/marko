<?php

declare(strict_types=1);

namespace Marko\Mcp\Exceptions;

use Marko\Core\Exceptions\MarkoException;
use Throwable;

class UpgradeException extends MarkoException
{
    private const string RELEASE_NOTES_URL = 'https://github.com/marko-php/marko/releases';

    private const string DOWNLOAD_SUGGESTION = 'Check the connection, check that PHP has the openssl extension and '
        . 'allow_url_fopen on, or read the notes at https://marko.build/docs/guides/upgrading/.';

    public static function installedVersionUnknown(
        ?string $version,
    ): self {
        $found = $version === null ? 'is unknown' : "$version cannot be compared with a release";

        return new self(
            message: "The installed Marko version $found",
            context: 'The upgrade notes are read from the installed version of marko/core to the target.',
            suggestion: 'Pass "from" with the version the app was built on, such as "0.17".',
        );
    }

    public static function unreadableVersion(
        string $argument,
        string $value,
    ): self {
        return new self(
            message: "\"$argument\" is not a version: '$value'",
            context: 'Versions are numbers: the upgrade goes from one Marko release to a newer one.',
            suggestion: '"from" and "to" take a version such as "0.18" or "0.18.0", '
                . 'and "release" takes two numbers, such as "0.18".',
        );
    }

    public static function pageWithoutRelease(): self
    {
        return new self(
            message: '"page" needs "release"',
            context: 'Only the full text of one release has pages. The overview has none.',
            suggestion: 'Pass "release" too, such as "0.18", or leave out "page" for the overview.',
        );
    }

    /**
     * @param list<string> $releases the releases of this upgrade, oldest first
     */
    public static function releaseNotInUpgrade(
        string $release,
        string $from,
        string $to,
        array $releases,
    ): self {
        return new self(
            message: "Release $release is not part of the upgrade from $from to $to",
            context: 'Only the releases after the installed version and up to the target have notes to read.',
            suggestion: $releases === []
                ? 'This upgrade has no release notes to read: leave out "release".'
                : 'Choose one of these releases: ' . implode(', ', $releases) . '.',
        );
    }

    public static function pageOutOfRange(
        string $release,
        int $page,
        int $pages,
    ): self {
        return new self(
            message: "Release $release has no page $page",
            context: 'The pages of a release, read in order, are its whole text.',
            suggestion: "Choose a page from 1 to $pages.",
        );
    }

    public static function olderTarget(
        string $from,
        string $to,
    ): self {
        return new self(
            message: "Target version $to is older than the installed version $from",
            context: 'The upgrade notes only describe the way to a newer version.',
            suggestion: "Choose a target version that is at least $from.",
        );
    }

    public static function noRelease(
        ?string $minor,
    ): self {
        $wanted = $minor === null ? '' : " $minor";

        return new self(
            message: "Packagist has no stable release of marko/core$wanted",
            context: 'The target of an upgrade must be a published release.',
            suggestion: 'Choose a version listed at ' . self::RELEASE_NOTES_URL . '.',
        );
    }

    public static function invalidVersion(
        string $version,
    ): self {
        return new self(
            message: "'$version' is not a release version",
            context: 'The upgrade pages are downloaded from the tag of a release, named like 0.18.0.',
            suggestion: 'Choose a version listed at ' . self::RELEASE_NOTES_URL . '.',
        );
    }

    public static function unreadableAnswer(
        string $url,
    ): self {
        return new self(
            message: "Cannot read the answer of $url",
            context: 'It should be JSON that lists the releases of marko/core, each with its version.',
            suggestion: 'Try again later, or choose a version listed at ' . self::RELEASE_NOTES_URL . '.',
        );
    }

    public static function notHttps(
        string $url,
    ): self {
        return new self(
            message: "Refusing to download $url: the address is not https",
            context: 'Upgrade notes are only read over HTTPS, because an agent follows what they say.',
            suggestion: self::DOWNLOAD_SUGGESTION,
        );
    }

    public static function unexpectedStatus(
        string $url,
        string $status,
    ): self {
        return new self(
            message: "Cannot download $url: the server answered with status $status",
            context: 'Only a successful answer holds the file. Redirects are not followed.',
            suggestion: self::DOWNLOAD_SUGGESTION,
            code: (int) $status,
        );
    }

    public static function missingPage(
        string $release,
        string $tag,
        Throwable $previous,
    ): self {
        return new self(
            message: "There is no upgrade page for release $release at tag $tag",
            context: 'Every release between the installed and the target version needs its notes. '
                . 'Without one, a breaking change could be missed.',
            suggestion: "Read the release notes of $release at " . self::RELEASE_NOTES_URL . ', upgrade past it by hand, '
                . 'and then run the upgrade again.',
            previous: $previous,
        );
    }

    public static function fileTooLarge(
        string $url,
        int $limit,
    ): self {
        return new self(
            message: "Cannot download $url: the file is larger than $limit bytes",
            context: 'A file that is cut off would lose notes, so it is not used at all.',
            suggestion: self::DOWNLOAD_SUGGESTION,
        );
    }

    public static function incompleteDownload(
        string $url,
        int $received,
        int $announced,
    ): self {
        return new self(
            message: "Cannot download $url: the download ended after $received of $announced bytes",
            context: 'A file that is cut off would lose notes, so it is not used at all.',
            suggestion: self::DOWNLOAD_SUGGESTION,
        );
    }

    public static function downloadFailed(
        string $url,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot download $url: $reason",
            context: 'The upgrade notes come from the network.',
            suggestion: self::DOWNLOAD_SUGGESTION,
            previous: $previous,
        );
    }
}
