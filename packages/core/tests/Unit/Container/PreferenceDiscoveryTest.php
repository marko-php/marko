<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceDiscovery;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Module\ModuleManifest;

function cleanupPreferenceSpellingDirectory(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            cleanupPreferenceSpellingDirectory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/**
 * @return array<PreferenceRecord>
 */
function discoverPreferencesInSource(
    string $filename,
    string $content,
): array {
    $tempDir = sys_get_temp_dir() . '/marko-preference-spelling-' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/src', 0755, true);
    file_put_contents($tempDir . '/src/' . $filename, $content);

    try {
        return (new PreferenceDiscovery())->discoverInModule(
            new ModuleManifest(name: 'acme/spelling', version: '1.0.0', path: $tempDir),
        );
    } finally {
        cleanupPreferenceSpellingDirectory($tempDir);
    }
}

it('finds the attribute written with its full class name', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\FullName;

#[\Marko\Core\Attributes\Preference(replaces: \stdClass::class)]
class FullNameReplacement extends \stdClass
{
}

PHP;

    $records = discoverPreferencesInSource('FullNameReplacement.php', $content);

    expect($records)->toHaveCount(1)
        ->and($records[0]->replacement)->toBe('Acme\PreferenceSpelling\FullName\FullNameReplacement')
        ->and($records[0]->replaces)->toBe(stdClass::class);
});

it('finds the attribute as a later entry in an attribute group', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\Group;

use Marko\Core\Attributes\Preference;

#[\AllowDynamicProperties, Preference(replaces: \stdClass::class)]
class GroupedReplacement extends \stdClass
{
}

PHP;

    $records = discoverPreferencesInSource('GroupedReplacement.php', $content);

    expect($records)->toHaveCount(1)
        ->and($records[0]->replacement)->toBe('Acme\PreferenceSpelling\Group\GroupedReplacement')
        ->and($records[0]->replaces)->toBe(stdClass::class);
});

it('finds the attribute imported under an alias', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\Alias;

use Marko\Core\Attributes\Preference as Replaces;

#[Replaces(replaces: \stdClass::class)]
class AliasedReplacement extends \stdClass
{
}

PHP;

    $records = discoverPreferencesInSource('AliasedReplacement.php', $content);

    expect($records)->toHaveCount(1)
        ->and($records[0]->replacement)->toBe('Acme\PreferenceSpelling\Alias\AliasedReplacement')
        ->and($records[0]->replaces)->toBe(stdClass::class);
});

it('ignores a file that only mentions the word', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\Mention;

// A Preference is not declared here.
class MentionsPreference extends \stdClass
{
}

PHP;

    expect(discoverPreferencesInSource('MentionsPreference.php', $content))->toBeEmpty();
});
