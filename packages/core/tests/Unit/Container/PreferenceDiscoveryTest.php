<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceDiscovery;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PreferenceConflictException;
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
    ?string $composerJson = null,
): array {
    $tempDir = sys_get_temp_dir() . '/marko-preference-spelling-' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/src', 0755, true);
    file_put_contents($tempDir . '/src/' . $filename, $content);

    if ($composerJson !== null) {
        file_put_contents($tempDir . '/composer.json', $composerJson);
    }

    try {
        return (new PreferenceDiscovery())->discoverInModule(
            new ModuleManifest(name: 'acme/spelling', version: '1.0.0', path: $tempDir),
        );
    } finally {
        cleanupPreferenceSpellingDirectory($tempDir);
    }
}

/**
 * The source of a class `ReportReplacement` in a namespace of its own that replaces the given class.
 */
function preferenceReplacingSource(
    string $id,
    string $replaces,
): string {
    return str_replace(['ID', 'REPLACES'], [$id, var_export($replaces, true)], <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceMissing\ID;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: REPLACES)]
class ReportReplacement extends \stdClass
{
}

PHP);
}

/**
 * Discover the Preferences of a module whose classes load through an autoloader that uses
 * require_once, as the autoloader of an app does.
 *
 * @param array<string, string> $files file name => source, written to src/
 * @param (callable(string): void)|null $beforeDiscovery gets the src directory
 * @return array<PreferenceRecord>
 */
function discoverPreferencesWithAutoloader(
    string $namespace,
    array $files,
    string $composerJson,
    ?callable $beforeDiscovery = null,
): array {
    $tempDir = sys_get_temp_dir() . '/marko-preference-autoload-' . bin2hex(random_bytes(8));
    $srcDir = $tempDir . '/src';
    mkdir($srcDir, 0755, true);
    file_put_contents($tempDir . '/composer.json', $composerJson);

    foreach ($files as $name => $source) {
        file_put_contents("$srcDir/$name", $source);
    }

    $autoloader = static function (string $class) use ($namespace, $srcDir): void {
        $file = $srcDir . '/' . substr($class, strlen($namespace) + 1) . '.php';

        if (
            str_starts_with($class, $namespace . '\\')
            && is_file($file)
        ) {
            require_once $file;
        }
    };
    spl_autoload_register($autoloader);

    try {
        if ($beforeDiscovery !== null) {
            $beforeDiscovery($srcDir);
        }

        return (new PreferenceDiscovery())->discoverInModule(
            new ModuleManifest(name: 'acme/spelling', version: '1.0.0', path: $tempDir),
        );
    } finally {
        spl_autoload_unregister($autoloader);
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

it('still refuses a preference for an interface', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\OnInterface;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: \Countable::class)]
class CountableReplacement implements \Countable
{
    public function count(): int
    {
        return 0;
    }
}

PHP;

    try {
        discoverPreferencesInSource('CountableReplacement.php', $content);
        $this->fail('Expected PreferenceConflictException');
    } catch (PreferenceConflictException $exception) {
        expect($exception->getMessage())
            ->toContain('Acme\PreferenceSpelling\OnInterface\CountableReplacement')
            ->toContain('Countable')
            ->toContain('acme/spelling')
            ->and($exception->getSuggestion())
            ->toContain(
                "'bindings' => [\\Countable::class => \\Acme\\PreferenceSpelling\\OnInterface\\CountableReplacement::class]",
            );
    }
});

it('throws for a preference that replaces a class that does not exist', function (
    string $replaces,
    string $shown,
    string $suggestion,
): void {
    $id = 'Run' . bin2hex(random_bytes(6));
    $caught = null;

    try {
        discoverPreferencesInSource('ReportReplacement.php', preferenceReplacingSource($id, $replaces));
    } catch (PreferenceConflictException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(PreferenceConflictException::class)
        ->and($caught->getMessage())->toBe(
            "Class 'Acme\\PreferenceMissing\\$id\\ReportReplacement' in module 'acme/spelling' has a #[Preference] "
            . "that replaces '$shown', but no class with this name exists",
        )
        ->and($caught->getContext())->toBe("While discovering Preferences in module 'acme/spelling'")
        ->and($caught->getSuggestion())->toBe($suggestion);
})->with([
    'a class of the app' => [
        'Acme\\Reports\\GoneReport',
        'Acme\\Reports\\GoneReport',
        'Fix the class name or the use line, or install the package that provides it. '
        . 'Remove the #[Preference] attribute if it is not wanted.',
    ],
    'a class of the app with a leading backslash' => [
        '\\Acme\\Reports\\GoneReport',
        'Acme\\Reports\\GoneReport',
        'Fix the class name or the use line, or install the package that provides it. '
        . 'Remove the #[Preference] attribute if it is not wanted.',
    ],
    'a Marko class of an installed package' => [
        'Marko\\View\\GoneView',
        'Marko\\View\\GoneView',
        'The package marko/view is installed, so the class name is probably wrong: fix it. '
        . 'If the class belongs to a driver package, install that package instead.',
    ],
    'a Marko class of a package that is not installed' => [
        'Marko\\Nope\\Gone',
        'Marko\\Nope\\Gone',
        'Install the package with: composer require marko/nope '
        . '(a package in require-dev is not there after composer install --no-dev). '
        . 'If the class name is wrong, fix it. Remove the #[Preference] attribute if it is not wanted.',
    ],
]);

it('skips a preference for a class of a suggested package that is not installed', function (): void {
    DiscoverySkips::clear();
    $id = 'Run' . bin2hex(random_bytes(6));

    $records = discoverPreferencesInSource(
        'ReportReplacement.php',
        preferenceReplacingSource($id, 'Marko\\Nope\\Gone'),
        '{"name": "acme/spelling", "suggest": {"marko/nope": "Adds the nope feature"}}',
    );
    $skips = DiscoverySkips::all();
    DiscoverySkips::clear();

    expect($records)->toBeEmpty()
        ->and($skips)->toHaveCount(1)
        ->and($skips[0]->filePath)->toEndWith('/src/ReportReplacement.php')
        ->and($skips[0]->className)->toBe("Acme\\PreferenceMissing\\$id\\ReportReplacement")
        ->and($skips[0]->missingClass)->toBe('Marko\\Nope\\Gone')
        ->and($skips[0]->missingPackage)->toBe('marko/nope');
});

it('skips a Preference on a missing class of a suggested third-party package', function (): void {
    DiscoverySkips::clear();
    $id = 'Run' . bin2hex(random_bytes(6));

    $records = discoverPreferencesInSource(
        'ReportReplacement.php',
        preferenceReplacingSource($id, 'Initech\\Loyalty\\PointsReport'),
        '{"name": "acme/spelling", "suggest": {"initech/loyalty": "Adds loyalty points"}}',
    );
    $skips = DiscoverySkips::all();
    DiscoverySkips::clear();

    expect($records)->toBeEmpty()
        ->and($skips)->toHaveCount(1)
        ->and($skips[0]->missingClass)->toBe('Initech\\Loyalty\\PointsReport')
        ->and($skips[0]->missingPackage)->toBe('initech/loyalty');
});

it('throws when the suggested package is installed and the replaced class does not exist', function (): void {
    DiscoverySkips::clear();
    $caught = null;

    try {
        discoverPreferencesInSource(
            'ReportReplacement.php',
            preferenceReplacingSource('Run' . bin2hex(random_bytes(6)), 'Marko\\View\\GoneView'),
            '{"name": "acme/spelling", "suggest": {"marko/view": "Renders reports"}}',
        );
    } catch (PreferenceConflictException $e) {
        $caught = $e;
    }
    $skips = DiscoverySkips::all();
    DiscoverySkips::clear();

    expect($caught)->toBeInstanceOf(PreferenceConflictException::class)
        ->and($caught->getMessage())->toContain("replaces 'Marko\\View\\GoneView'")
        ->and($skips)->toBeEmpty();
});

it('skips a preference whose replaced class was skipped', function (bool $readBefore): void {
    DiscoverySkips::clear();
    $namespace = 'Acme\\PreferenceSkipped\\Run' . bin2hex(random_bytes(6));
    $files = [
        'Replaced.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "class Replaced extends \\Marko\\Nope\\Foo\n{\n}\n",
        'ReportReplacement.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "use Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: Replaced::class)]\nclass ReportReplacement\n{\n}\n",
    ];

    $records = discoverPreferencesWithAutoloader(
        $namespace,
        $files,
        '{"name": "acme/spelling", "suggest": {"marko/nope": "Adds the nope feature"}}',
        $readBefore
            ? fn (string $srcDir): bool => new ClassFileParser()->loadClass(
                "$srcDir/Replaced.php",
                "$namespace\\Replaced",
            )
            : null,
    );
    $skipped = [];

    foreach (DiscoverySkips::all() as $skip) {
        $skipped[basename($skip->filePath)] = "$skip->className needs $skip->missingClass ($skip->missingPackage)";
    }
    ksort($skipped);
    DiscoverySkips::clear();

    expect($records)->toBeEmpty()
        ->and($skipped)->toBe([
            'Replaced.php' => "$namespace\\Replaced needs Marko\\Nope\\Foo (marko/nope)",
            'ReportReplacement.php' => "$namespace\\ReportReplacement needs Marko\\Nope\\Foo (marko/nope)",
        ]);
})->with([
    'the file of the replaced class is read before' => [true],
    'the file of the replaced class is not read yet' => [false],
]);

it('reports the missing parent of a replaced class', function (
    string $parent,
    string $expectedType,
): void {
    $namespace = 'Acme\\PreferenceParent\\Run' . bin2hex(random_bytes(6));
    $files = [
        'Replaced.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "class Replaced extends \\$parent\n{\n}\n",
        'ReportReplacement.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "use Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: Replaced::class)]\nclass ReportReplacement\n{\n}\n",
    ];
    $caught = null;

    try {
        discoverPreferencesWithAutoloader($namespace, $files, '{"name": "acme/spelling"}');
    } catch (Throwable $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf($expectedType)
        ->and($caught->getMessage())->toContain($parent);

    if ($caught instanceof ModuleException) {
        expect($caught->getMessage())->toBe(
            "Class '$namespace\\Replaced' cannot be loaded: it needs '$parent', which does not exist",
        )
            ->and($caught->getContext())->toEndWith('/src/Replaced.php')
            ->and($caught->getPrevious())->toBeInstanceOf(Error::class);
    }
})->with([
    'a missing Marko parent' => ['Marko\\Nope\\Foo', ModuleException::class],
    'a missing parent that is not a Marko class' => ['Vendor\\Missing\\Base', Error::class],
]);

it('replaces a class whose name is written with a leading backslash', function (): void {
    $records = discoverPreferencesInSource(
        'ReportReplacement.php',
        preferenceReplacingSource('Run' . bin2hex(random_bytes(6)), '\\stdClass'),
    );

    expect($records)->toHaveCount(1)
        ->and($records[0]->replaces)->toBe(stdClass::class);
});

it('still accepts a Preference on an abstract class', function (): void {
    $content = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\PreferenceSpelling\OnAbstract;

use Marko\Core\Attributes\Preference;

#[Preference(replaces: \FilterIterator::class)]
class EvenFilter extends \FilterIterator
{
    public function accept(): bool
    {
        return true;
    }
}

PHP;
    $records = discoverPreferencesInSource('EvenFilter.php', $content);

    expect($records)->toHaveCount(1)
        ->and($records[0]->replaces)->toBe(FilterIterator::class);
});
