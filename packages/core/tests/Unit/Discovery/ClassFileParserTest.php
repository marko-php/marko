<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\ModuleException;

it('extracts class name from file with namespace', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Services;

class UserService
{
    public function getUser(): void {}
}
PHP;
    file_put_contents($tempDir . '/UserService.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/UserService.php');

    expect($className)->toBe('App\\Services\\UserService');

    unlink($tempDir . '/UserService.php');
    rmdir($tempDir);
});

it('extracts class name from file without namespace', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

class GlobalClass
{
    public function doSomething(): void {}
}
PHP;
    file_put_contents($tempDir . '/GlobalClass.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/GlobalClass.php');

    expect($className)->toBe('GlobalClass');

    unlink($tempDir . '/GlobalClass.php');
    rmdir($tempDir);
});

it('returns null for file without class', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

function helper(): void {}
PHP;
    file_put_contents($tempDir . '/helpers.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/helpers.php');

    expect($className)->toBeNull();

    unlink($tempDir . '/helpers.php');
    rmdir($tempDir);
});

it('returns null for non-existent file', function (): void {
    $parser = new ClassFileParser();
    $className = $parser->extractClassName('/nonexistent/file.php');

    expect($className)->toBeNull();
});

it('finds php files recursively', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/subdir/nested', 0755, true);

    file_put_contents($tempDir . '/Root.php', '<?php class Root {}');
    file_put_contents($tempDir . '/subdir/Sub.php', '<?php class Sub {}');
    file_put_contents($tempDir . '/subdir/nested/Deep.php', '<?php class Deep {}');
    file_put_contents($tempDir . '/readme.txt', 'Not a PHP file');

    $parser = new ClassFileParser();
    $files = iterator_to_array($parser->findPhpFiles($tempDir));

    $filenames = array_map(fn (SplFileInfo $file): string => $file->getFilename(), $files);

    expect($files)->toHaveCount(3)
        ->and($filenames)->toContain('Root.php')
        ->toContain('Sub.php')
        ->toContain('Deep.php')
        ->not->toContain('readme.txt');

    // Cleanup
    unlink($tempDir . '/Root.php');
    unlink($tempDir . '/subdir/Sub.php');
    unlink($tempDir . '/subdir/nested/Deep.php');
    unlink($tempDir . '/readme.txt');
    rmdir($tempDir . '/subdir/nested');
    rmdir($tempDir . '/subdir');
    rmdir($tempDir);
});

it('returns empty iterator for non-existent directory', function (): void {
    $parser = new ClassFileParser();
    $files = iterator_to_array($parser->findPhpFiles('/nonexistent/directory'));

    expect($files)->toBeEmpty();
});

it('lists every PHP file of a directory through findPhpFilesWithAttributes', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/subdir', 0755, true);

    file_put_contents($tempDir . '/Attributed.php', '<?php #[Attribute] class Attributed {}');
    file_put_contents($tempDir . '/subdir/Plain.php', '<?php class Plain {}');
    file_put_contents($tempDir . '/readme.txt', 'Not a PHP file');

    $files = iterator_to_array(new ClassFileParser()->findPhpFilesWithAttributes($tempDir), false);

    $filenames = array_map(fn (SplFileInfo $file): string => $file->getFilename(), $files);

    expect($files)->toHaveCount(2)
        ->and($filenames)->toContain('Attributed.php')
        ->toContain('Plain.php');

    unlink($tempDir . '/Attributed.php');
    unlink($tempDir . '/subdir/Plain.php');
    unlink($tempDir . '/readme.txt');
    rmdir($tempDir . '/subdir');
    rmdir($tempDir);
});

it('yields nothing from findPhpFilesWithAttributes for a directory that does not exist', function (): void {
    $parser = new ClassFileParser();
    $files = iterator_to_array($parser->findPhpFilesWithAttributes('/nonexistent/directory'), false);

    expect($files)->toBeEmpty();
});

it('extracts the class name when a docblock above the class contains the word "class"', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Services;

/**
 * This docblock mentions the word class many times.
 * A class should be used for grouping. See class examples.
 */
class RealClass
{
    public function doSomething(): void {}
}
PHP;
    file_put_contents($tempDir . '/RealClass.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/RealClass.php');

    expect($className)->toBe('App\\Services\\RealClass');

    unlink($tempDir . '/RealClass.php');
    rmdir($tempDir);
});

it('extracts the class name when the file body contains the word "class" inside a string literal', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Http;

class Controller
{
    public function getDescription(): string
    {
        return 'This class is a controller class for handling requests';
    }
}
PHP;
    file_put_contents($tempDir . '/Controller.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/Controller.php');

    expect($className)->toBe('App\\Http\\Controller');

    unlink($tempDir . '/Controller.php');
    rmdir($tempDir);
});

it('returns the fully qualified name combining namespace and class', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace Vendor\Module\Domain;

class Entity
{
}
PHP;
    file_put_contents($tempDir . '/Entity.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/Entity.php');

    expect($className)->toBe('Vendor\\Module\\Domain\\Entity');

    unlink($tempDir . '/Entity.php');
    rmdir($tempDir);
});

it('extracts the name of a final class declaration', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Security;

final class FirewallRule
{
}
PHP;
    file_put_contents($tempDir . '/FirewallRule.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/FirewallRule.php');

    expect($className)->toBe('App\\Security\\FirewallRule');

    unlink($tempDir . '/FirewallRule.php');
    rmdir($tempDir);
});

it('extracts the name of an abstract class declaration', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Base;

abstract class AbstractHandler
{
}
PHP;
    file_put_contents($tempDir . '/AbstractHandler.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/AbstractHandler.php');

    expect($className)->toBe('App\\Base\\AbstractHandler');

    unlink($tempDir . '/AbstractHandler.php');
    rmdir($tempDir);
});

it('extracts the name of a readonly class declaration', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Dto;

readonly class UserDto
{
    public function __construct(
        public string $name,
    ) {}
}
PHP;
    file_put_contents($tempDir . '/UserDto.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/UserDto.php');

    expect($className)->toBe('App\\Dto\\UserDto');

    unlink($tempDir . '/UserDto.php');
    rmdir($tempDir);
});

it('extracts the name of an interface, a trait, and an enum declaration', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $interfaceCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Contracts;

interface HandlerInterface
{
}
PHP;
    $traitCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Concerns;

trait HasTimestamps
{
}
PHP;
    $enumCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Enums;

enum Status: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}
PHP;
    file_put_contents($tempDir . '/HandlerInterface.php', $interfaceCode);
    file_put_contents($tempDir . '/HasTimestamps.php', $traitCode);
    file_put_contents($tempDir . '/Status.php', $enumCode);

    $parser = new ClassFileParser();

    expect($parser->extractClassName($tempDir . '/HandlerInterface.php'))->toBe('App\\Contracts\\HandlerInterface')
        ->and($parser->extractClassName($tempDir . '/HasTimestamps.php'))->toBe('App\\Concerns\\HasTimestamps')
        ->and($parser->extractClassName($tempDir . '/Status.php'))->toBe('App\\Enums\\Status');

    unlink($tempDir . '/HandlerInterface.php');
    unlink($tempDir . '/HasTimestamps.php');
    unlink($tempDir . '/Status.php');
    rmdir($tempDir);
});

it('returns null for a file that declares no class, interface, trait, or enum', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Helpers;

function formatDate(
    string $date,
): string {
    return date('Y-m-d', strtotime($date));
}

const VERSION = '1.0.0';
PHP;
    file_put_contents($tempDir . '/helpers.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/helpers.php');

    expect($className)->toBeNull();

    unlink($tempDir . '/helpers.php');
    rmdir($tempDir);
});

it(
    'ignores ::class constant references and new class anonymous-class expressions when no real top-level type is declared',
    function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0755, true);

        $code = <<<'PHP'
<?php

    declare(strict_types=1);

    namespace App\Factories;

    use App\Contracts\HandlerInterface;

    function makeHandler(): HandlerInterface
{
    $type = HandlerInterface::class;

        return new class () implements HandlerInterface {};
}
PHP;
        file_put_contents($tempDir . '/factories.php', $code);

        $parser = new ClassFileParser();
        $className = $parser->extractClassName($tempDir . '/factories.php');

        expect($className)->toBeNull();

        unlink($tempDir . '/factories.php');
        rmdir($tempDir);
    },
);

it('handles deeply nested namespaces', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace Vendor\Package\Domain\Entity\User;

class UserEntity
{
}
PHP;
    file_put_contents($tempDir . '/UserEntity.php', $code);

    $parser = new ClassFileParser();
    $className = $parser->extractClassName($tempDir . '/UserEntity.php');

    expect($className)->toBe('Vendor\\Package\\Domain\\Entity\\User\\UserEntity');

    unlink($tempDir . '/UserEntity.php');
    rmdir($tempDir);
});

/**
 * Write PHP source to a temporary file, run the callback on its path, then remove it.
 */
function withClassFileParserSource(
    string $code,
    callable $callback,
    ?string $composerJson = null,
): mixed {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    $path = $tempDir . '/Source.php';
    file_put_contents($path, $code);

    if ($composerJson !== null) {
        file_put_contents($tempDir . '/composer.json', $composerJson);
    }

    try {
        return $callback($path);
    } finally {
        unlink($path);

        if ($composerJson !== null) {
            unlink($tempDir . '/composer.json');
        }

        rmdir($tempDir);
    }
}

it('extracts every class declared in a file', function (): void {
    $code = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Admin;

class FirstSection {}

interface SectionMarker {}

final class SecondSection {}

enum Kind: string
{
    case One = 'one';
}
PHP;

    $classNames = withClassFileParserSource(
        $code,
        fn (string $path): array => new ClassFileParser()->extractClassNames($path),
    );

    expect($classNames)->toBe([
        'App\\Admin\\FirstSection',
        'App\\Admin\\SectionMarker',
        'App\\Admin\\SecondSection',
        'App\\Admin\\Kind',
    ]);
});

it('qualifies each class with the namespace it is declared in', function (): void {
    $code = <<<'PHP'
<?php

namespace App\First {
    class Alpha {}
}

namespace App\Second {
    class Beta {}
}
PHP;

    $classNames = withClassFileParserSource(
        $code,
        fn (string $path): array => new ClassFileParser()->extractClassNames($path),
    );

    expect($classNames)->toBe(['App\\First\\Alpha', 'App\\Second\\Beta']);
});

it('skips anonymous classes and ::class references when extracting every class', function (): void {
    $code = <<<'PHP'
<?php

namespace App\Services;

class Factory
{
    public function make(): object
    {
        $name = self::class;

        return new class {};
    }
}

class Other {}
PHP;

    $classNames = withClassFileParserSource(
        $code,
        fn (string $path): array => new ClassFileParser()->extractClassNames($path),
    );

    expect($classNames)->toBe(['App\\Services\\Factory', 'App\\Services\\Other']);
});

it('returns an empty list for a file with no class', function (): void {
    $code = <<<'PHP'
<?php

declare(strict_types=1);

function helper(): string
{
    return 'class';
}
PHP;

    $classNames = withClassFileParserSource(
        $code,
        fn (string $path): array => new ClassFileParser()->extractClassNames($path),
    );

    expect($classNames)->toBeEmpty();
});

it('returns an unqualified name for a class in the global namespace block', function (): void {
    $code = <<<'PHP'
<?php

namespace App\Scoped {
    class Scoped {}
}

namespace {
    class GlobalScoped {}
}
PHP;

    $classNames = withClassFileParserSource(
        $code,
        fn (string $path): array => new ClassFileParser()->extractClassNames($path),
    );

    expect($classNames)->toBe(['App\\Scoped\\Scoped', 'GlobalScoped']);
});

it('keeps extractClassName returning the first declared class', function (): void {
    $code = <<<'PHP'
<?php

namespace App\Services;

class First {}

class Second {}
PHP;

    $className = withClassFileParserSource(
        $code,
        fn (string $path): ?string => new ClassFileParser()->extractClassName($path),
    );

    expect($className)->toBe('App\\Services\\First');
});

describe('loadClass for a missing Marko class', function (): void {
    it('throws when a file needs a Marko class that does not exist', function (
        string $declaration,
        string $missingClass,
        string $environment,
    ): void {
        $previousEnvironment = getenv('APP_ENV');
        putenv('APP_ENV=' . $environment);
        $shortName = 'Broken' . bin2hex(random_bytes(6));
        $className = 'App\\Reports\\' . $shortName;
        $code = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Reports;

$declaration
PHP;
        $code = str_replace('NAME', $shortName, $code);
        $parser = new ClassFileParser();
        $caught = null;
        $path = '';

        try {
            withClassFileParserSource(
                $code,
                function (string $file) use ($parser, $className, &$path): void {
                    $path = $file;
                    $parser->loadClass($file, $className);
                },
            );
        } catch (ModuleException $e) {
            $caught = $e;
        } finally {
            putenv($previousEnvironment === false ? 'APP_ENV' : 'APP_ENV=' . $previousEnvironment);
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain($className)
            ->and($caught->getMessage())->toContain($missingClass)
            ->and($caught->getContext())->toContain($path)
            ->and($caught->getSuggestion())->toBe(
                'Install the package with: composer require marko/nope '
                . '(a package in require-dev is not there after composer install --no-dev). '
                . 'If the class name is wrong, fix it. '
                . 'If the integration is optional, list the package under "suggest" in the module\'s composer.json.',
            )
            ->and($caught->getPrevious())->toBeInstanceOf(Error::class);
    })->with([
        'parent class' => ['class NAME extends \\Marko\\Nope\\Foo {}', 'Marko\\Nope\\Foo', 'development'],
        'interface' => ['class NAME implements \\Marko\\Nope\\FooInterface {}', 'Marko\\Nope\\FooInterface', 'development'],
        'trait' => ['class NAME { use \\Marko\\Nope\\FooTrait; }', 'Marko\\Nope\\FooTrait', 'development'],
        'nested namespace' => ['class NAME extends \\Marko\\Nope\\Middleware\\Foo {}', 'Marko\\Nope\\Middleware\\Foo', 'development'],
        'production environment' => ['class NAME extends \\Marko\\Nope\\Foo {}', 'Marko\\Nope\\Foo', 'production'],
    ]);

    it('still throws when the missing class is not a Marko class', function (): void {
        $shortName = 'Broken' . bin2hex(random_bytes(6));
        $code = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Skips;

class $shortName extends \\Vendor\\Missing\\Base {}
PHP;
        $parser = new ClassFileParser();

        expect(fn (): mixed => withClassFileParserSource(
            $code,
            fn (string $path): bool => $parser->loadClass($path, 'App\\Skips\\' . $shortName),
        ))->toThrow(Error::class, 'Vendor\\Missing\\Base')
            ->and($parser->skippedFiles())->toBeEmpty();
    });
});

/**
 * Load a class that extends a missing Marko class, inside a module whose composer.json is given.
 *
 * @return array{loaded: bool, path: string}
 */
function loadClassFromModuleSuggesting(
    ClassFileParser $parser,
    string $missingClass,
    string $composerJson,
): array {
    $shortName = 'Optional' . bin2hex(random_bytes(6));
    $className = 'App\\Reports\\' . $shortName;
    $code = <<<PHP
<?php

declare(strict_types=1);

namespace App\\Reports;

class $shortName extends \\$missingClass {}
PHP;

    return withClassFileParserSource(
        $code,
        fn (string $path): array => [
            'loaded' => $parser->loadClass($path, $className),
            'path' => $path,
        ],
        $composerJson,
    );
}

describe('loadClass for a suggested package', function (): void {
    beforeEach(function (): void {
        DiscoverySkips::clear();
    });

    afterEach(function (): void {
        DiscoverySkips::clear();
    });

    it('skips a file when its module suggests the missing package and it is not installed', function (): void {
        $parser = new ClassFileParser();
        $result = loadClassFromModuleSuggesting(
            $parser,
            'Marko\\Nope\\Foo',
            '{"name": "acme/module", "suggest": {"marko/nope": "Adds the nope feature"}}',
        );

        expect($result['loaded'])->toBeFalse()
            ->and($parser->skippedFiles())->toHaveCount(1)
            ->and($parser->skippedFiles()[0]->filePath)->toBe($result['path'])
            ->and($parser->skippedFiles()[0]->missingClass)->toBe('Marko\\Nope\\Foo')
            ->and($parser->skippedFiles()[0]->missingPackage)->toBe('marko/nope')
            ->and(DiscoverySkips::all())->toHaveCount(1);
    });

    it('still throws for a class file with a missing third-party parent class', function (): void {
        $parser = new ClassFileParser();

        expect(fn (): array => loadClassFromModuleSuggesting(
            $parser,
            'Initech\\Loyalty\\BasePlugin',
            '{"name": "acme/module", "suggest": {"initech/loyalty": "Adds loyalty points"}}',
        ))->toThrow(Error::class, 'Initech\\Loyalty\\BasePlugin')
            ->and($parser->skippedFiles())->toBeEmpty()
            ->and(DiscoverySkips::all())->toBeEmpty();
    });

    it('records every skipped class of one file', function (): void {
        $parser = new ClassFileParser();

        withClassFileParserSource(
            '<?php return [];',
            function (string $path) use ($parser): void {
                $parser->skipForSuggestedPackage($path, 'Initech\\Loyalty\\A', 'Initech\\Loyalty\\A');
                $parser->skipForSuggestedPackage($path, 'Initech\\Loyalty\\B', 'Initech\\Loyalty\\B');
            },
            '{"name": "acme/module", "suggest": {"initech/loyalty": "Adds loyalty points"}}',
        );
        $classNames = fn (array $skips): array => array_map(
            fn (DiscoverySkip $skip): string => $skip->className,
            $skips,
        );
        $expected = ['Initech\\Loyalty\\A', 'Initech\\Loyalty\\B'];

        expect($classNames($parser->skippedFiles()))->toBe($expected)
            ->and($classNames(DiscoverySkips::all()))->toBe($expected);
    });

    it('throws when the suggested package is installed and the class name is wrong', function (): void {
        $parser = new ClassFileParser();
        $caught = null;

        try {
            loadClassFromModuleSuggesting(
                $parser,
                'Marko\\View\\Nope',
                '{"name": "acme/module", "suggest": {"marko/view": "Renders templates"}}',
            );
        } catch (ModuleException $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain('Marko\\View\\Nope')
            ->and($caught->getSuggestion())->toBe(
                'The package marko/view is installed, so the class name is probably wrong: fix it. '
                . 'If the class belongs to a driver package, install that package instead.',
            )
            ->and($parser->skippedFiles())->toBeEmpty();
    });

    it('throws when an installed package is suggested in another case', function (): void {
        $parser = new ClassFileParser();

        expect(fn (): array => loadClassFromModuleSuggesting(
            $parser,
            'Marko\\View\\Nope',
            '{"name": "acme/module", "suggest": {"Marko/View": "Renders templates"}}',
        ))->toThrow(ModuleException::class)
            ->and($parser->skippedFiles())->toBeEmpty();
    });

    it(
        'skips a file that needs a suggested driver package while its base package is installed',
        function (): void {
            $parser = new ClassFileParser();
            $result = loadClassFromModuleSuggesting(
                $parser,
                'Marko\\Cache\\NopeStore\\X',
                '{"name": "acme/module", "suggest": {"marko/cache-nopestore": "Stores reports"}}',
            );

            expect($result['loaded'])->toBeFalse()
                ->and($parser->skippedFiles())->toHaveCount(1)
                ->and($parser->skippedFiles()[0]->missingPackage)->toBe('marko/cache-nopestore');
        },
    );

    it('ignores the suggest list of a composer.json above the module', function (): void {
        $rootDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        $moduleDir = $rootDir . '/module';
        mkdir($moduleDir, 0755, true);
        file_put_contents($rootDir . '/composer.json', '{"name": "acme/app", "suggest": {"marko/nope": "Adds nope"}}');
        file_put_contents($moduleDir . '/composer.json', '{"name": "acme/module"}');
        $shortName = 'Optional' . bin2hex(random_bytes(6));
        file_put_contents($moduleDir . '/Source.php', <<<PHP
<?php

declare(strict_types=1);

namespace App\\Reports;

class $shortName extends \\Marko\\Nope\\Foo {}
PHP);

        try {
            expect(fn (): bool => new ClassFileParser()
                ->loadClass($moduleDir . '/Source.php', 'App\\Reports\\' . $shortName))
                ->toThrow(ModuleException::class, 'Marko\\Nope\\Foo');
        } finally {
            unlink($moduleDir . '/Source.php');
            unlink($moduleDir . '/composer.json');
            unlink($rootDir . '/composer.json');
            rmdir($moduleDir);
            rmdir($rootDir);
        }
    });
});

/**
 * Load a class that is written in the given namespace with the given body, and return what loadClass() throws.
 *
 * @return array{caught: ?ModuleException, path: string, className: string}
 */
function loadClassWithBody(
    string $body,
    string $namespace = 'App\\Reports',
): array {
    $shortName = 'Checked' . bin2hex(random_bytes(6));
    $className = ($namespace === '' ? '' : $namespace . '\\') . $shortName;
    $namespaceLine = $namespace === '' ? '' : "namespace $namespace;";
    $code = "<?php\n\ndeclare(strict_types=1);\n\n$namespaceLine\n\n" . str_replace('NAME', $shortName, $body);
    $parser = new ClassFileParser();
    $result = ['caught' => null, 'path' => '', 'className' => $className];

    try {
        withClassFileParserSource(
            $code,
            function (string $path) use ($parser, $className, &$result): void {
                $result['path'] = (string) realpath($path);
                $parser->loadClass($path, $className);
            },
        );
    } catch (ModuleException $e) {
        $result['caught'] = $e;
    }

    return $result;
}

/**
 * Run the callback while an autoloader serves the given class from the given source.
 */
function withAutoloadedClass(
    string $className,
    string $code,
    callable $callback,
): mixed {
    return withClassFileParserSource($code, function (string $path) use ($className, $callback): mixed {
        $autoloader = function (string $name) use ($className, $path): void {
            if ($name === $className) {
                require_once $path;
            }
        };
        spl_autoload_register($autoloader);

        try {
            return $callback($path);
        } finally {
            spl_autoload_unregister($autoloader);
        }
    });
}

describe('loadClass for the attributes of a class', function (): void {
    it('throws when a Marko attribute of a discovered class does not exist', function (
        string $body,
        string $subject,
    ): void {
        $result = loadClassWithBody($body);
        $caught = $result['caught'];

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class 'Marko\\Nope\\Attributes\\Missing' on "
                . str_replace('NAME', $result['className'], $subject) . ' does not exist',
            )
            ->and($caught->getContext())->toBe('While loading ' . $result['path'])
            ->and($caught->getSuggestion())->toBe(
                'Install the package with: composer require marko/nope '
                . '(a package in require-dev is not there after composer install --no-dev). '
                . 'If the class name is wrong, fix it. Remove the attribute if it is not wanted.',
            );
    })->with([
        'on the class' => [
            "#[\\Marko\\Nope\\Attributes\\Missing]\nclass NAME {}",
            'class NAME',
        ],
        'on a method' => [
            "class NAME {\n    #[\\Marko\\Nope\\Attributes\\Missing]\n    public function run(): void {}\n}",
            'method NAME::run()',
        ],
        'on a parameter' => [
            "class NAME {\n    public function run(#[\\Marko\\Nope\\Attributes\\Missing] int \$id): void {}\n}",
            'parameter $id of NAME::run()',
        ],
        'on a property' => [
            "class NAME {\n    #[\\Marko\\Nope\\Attributes\\Missing]\n    public int \$count = 0;\n}",
            'property NAME::$count',
        ],
    ]);

    it('throws when a Marko attribute is misspelled and its package is installed', function (): void {
        $result = loadClassWithBody("#[\\Marko\\Core\\Attributes\\Obsever]\nclass NAME {}");
        $caught = $result['caught'];

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class 'Marko\\Core\\Attributes\\Obsever' on class " . $result['className'] . ' does not exist',
            )
            ->and($caught->getSuggestion())->toBe(
                'The package marko/core is installed, so the class name is probably wrong: fix it. '
                . 'If the class belongs to a driver package, install that package instead.',
            );
    });

    it('throws when the use line of a Marko attribute is missing', function (
        string $namespace,
        string $attribute,
        string $useLine,
    ): void {
        $result = loadClassWithBody("#[$attribute]\nclass NAME {}", $namespace);
        $caught = $result['caught'];
        $resolved = ($namespace === '' ? '' : $namespace . '\\') . $attribute;

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class '$resolved' on class " . $result['className'] . ' does not exist',
            )
            ->and($caught->getContext())->toBe('While loading ' . $result['path'])
            ->and($caught->getSuggestion())->toBe(
                "The use line is missing: a short name is looked up in the namespace of the class. Add: $useLine",
            );
    })->with([
        'the observer attribute' => ['App\\Reports', 'Observer', 'use Marko\\Core\\Attributes\\Observer;'],
        'an attribute of another package' => ['App\\Reports', 'Get', 'use Marko\\Routing\\Attributes\\Get;'],
        'the seeder attribute' => ['App\\Reports', 'Seeder', 'use Marko\\Database\\Seed\\Seeder;'],
        'a class without a namespace' => ['', 'Observer', 'use Marko\\Core\\Attributes\\Observer;'],
        'a class in a Marko namespace' => ['Marko\\Reports', 'Observer', 'use Marko\\Core\\Attributes\\Observer;'],
    ]);

    it('throws when a trait of a discovered class has a Marko attribute without its use line', function (
        string $attribute,
        string $attributeClass,
    ): void {
        $suffix = bin2hex(random_bytes(6));
        $attributeClass = str_replace('SUFFIX', $suffix, $attributeClass);
        $traitName = "App\\Shared$suffix\\Timed";
        $traitCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Shared$suffix;\n\ntrait Timed\n{\n"
            . "    #[$attribute]\n    public function run(): void {}\n}\n";
        $parser = new ClassFileParser();
        $caught = null;
        $traitPath = '';

        withClassFileParserSource($traitCode, function (string $path) use (&$traitPath): void {
            $traitPath = (string) realpath($path);
            require_once $path;
        });

        $classCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Reports$suffix;\n\n"
            . "class Report\n{\n    use \\$traitName;\n}\n";

        try {
            withClassFileParserSource(
                $classCode,
                fn (string $path): bool => $parser->loadClass($path, "App\\Reports$suffix\\Report"),
            );
        } catch (ModuleException $e) {
            $caught = $e;
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class '$attributeClass' on method $traitName::run() does not exist",
            )
            ->and($caught->getContext())->toBe('While loading ' . $traitPath);
    })->with([
        'a short name without its use line' => ['Observer', 'App\\Shared' . 'SUFFIX\\Observer'],
        'a Marko name that does not exist' => ['\\Marko\\Nope\\Attributes\\Missing', 'Marko\\Nope\\Attributes\\Missing'],
    ]);

    it('ignores missing attributes that are not from Marko', function (
        string $attribute,
        string $template,
    ): void {
        $suffix = bin2hex(random_bytes(6));
        $attribute = str_replace('SUFFIX', $suffix, $attribute);
        $vendorAttribute = "Vendor\\Fixture$suffix\\Needy";
        $vendorCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Vendor\\Fixture$suffix;\n\n"
            . "#[\\Attribute]\nclass Needy extends \\Vendor\\Nope\\Base {}\n";

        $result = withAutoloadedClass(
            $vendorAttribute,
            $vendorCode,
            fn (): array => loadClassWithBody(str_replace('ATTR', $attribute, $template)),
        );

        expect($result['caught'])->toBeNull();
    })->with([
        'a JetBrains attribute' => ['\\JetBrains\\PhpStorm\\Pure'],
        'a PHPStan name' => ['\\PHPStan\\Nope\\Marker'],
        'Override in the namespace of the class' => ['Override'],
        'an app attribute' => ['Missing'],
        'an attribute of another vendor whose parent class is missing' => ['\\Vendor\\Fixture' . 'SUFFIX\\Needy'],
    ])->with([
        'on the class' => ["#[ATTR]\nclass NAME {}"],
        'on a method' => ["class NAME {\n    #[ATTR]\n    public function run(): void {}\n}"],
        'on a parameter' => ["class NAME {\n    public function run(#[ATTR] int \$id): void {}\n}"],
        'on a property' => ["class NAME {\n    #[ATTR]\n    public int \$count = 0;\n}"],
    ]);

    it('checks a class that was already loaded', function (): void {
        $shortName = 'Loaded' . bin2hex(random_bytes(6));
        $className = 'App\\Reports\\' . $shortName;
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Reports;\n\n"
            . "#[\\Marko\\Nope\\Attributes\\Missing]\nclass $shortName {}\n";
        $parser = new ClassFileParser();

        expect(fn (): mixed => withClassFileParserSource(
            $code,
            function (string $path) use ($parser, $className): bool {
                require_once $path;

                return $parser->loadClass($path, $className);
            },
        ))->toThrow(ModuleException::class, "Attribute class 'Marko\\Nope\\Attributes\\Missing' on class ");
    });

    it('does not throw for a class that passed before', function (): void {
        $suffix = bin2hex(random_bytes(6));
        $className = "App\\Reports\\Passed$suffix";
        $code = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Reports;\n\n"
            . "#[\\Marko\\Core\\Attributes\\Observer(event: 'x')]\nclass Passed$suffix {}\n";
        $parser = new ClassFileParser();

        $loaded = withClassFileParserSource(
            $code,
            fn (string $path): array => [
                $parser->loadClass($path, $className),
                $parser->loadClass($path, $className),
            ],
        );

        expect($loaded)->toBe([true, true]);
    });

    it('leaves the error of an own attribute whose parent is missing to its own file', function (): void {
        $suffix = bin2hex(random_bytes(6));
        $namespace = "App\\Reports$suffix";
        $attributeCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "#[\\Attribute]\nclass Vendored extends \\Vendor\\Missing\\Base {}\n";
        $parser = new ClassFileParser();

        $run = fn (): mixed => withAutoloadedClass(
            "$namespace\\Vendored",
            $attributeCode,
            function (string $attributePath) use ($parser, $namespace): bool {
                $result = loadClassWithBody("#[Vendored]\nclass NAME {}", $namespace);

                expect($result['caught'])->toBeNull();

                return $parser->loadClass($attributePath, "$namespace\\Vendored");
            },
        );

        expect($run)->toThrow(Error::class, 'Vendor\\Missing\\Base');
    });

    it('rethrows an error of a Marko attribute that is not a missing class', function (): void {
        $suffix = bin2hex(random_bytes(6));
        $attributeName = "Marko\\Fixture$suffix\\Attributes\\Broken";
        $attributeCode = "<?php\n\ndeclare(strict_types=1);\n\nthrow new \\Error('broken attribute file');\n";

        expect(fn (): mixed => withAutoloadedClass(
            $attributeName,
            $attributeCode,
            fn (): array => loadClassWithBody("#[\\$attributeName]\nclass NAME {}"),
        ))->toThrow(Error::class, 'broken attribute file');
    });

    it('finds no missing attribute in the packages of this repository', function (): void {
        $parser = new ClassFileParser();
        $problems = [];
        $checked = 0;

        foreach (glob(dirname(__DIR__, 4) . '/*/src') ?: [] as $sourceDirectory) {
            foreach ($parser->findPhpFiles($sourceDirectory) as $file) {
                foreach ($parser->extractClassNames($file->getPathname()) as $className) {
                    try {
                        $parser->loadClass($file->getPathname(), $className);
                        $checked++;
                    } catch (ModuleException $e) {
                        $problems[] = $e->getMessage();
                    }
                }
            }
        }

        expect($problems)->toBeEmpty(implode("\n", $problems))
            ->and($checked)->toBeGreaterThan(500);
    });

    it('throws when the parent class of a Marko attribute does not exist', function (): void {
        $suffix = bin2hex(random_bytes(6));
        $attributeName = "Marko\\Fixture$suffix\\Attributes\\Needy";
        $attributeCode = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Marko\\Fixture$suffix\\Attributes;\n\n"
            . "#[\\Attribute]\nclass Needy extends \\Marko\\Nope\\Base {}\n";
        $result = withAutoloadedClass(
            $attributeName,
            $attributeCode,
            fn (): array => loadClassWithBody("#[\\$attributeName]\nclass NAME {}"),
        );
        $caught = $result['caught'];

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toBe(
                "Attribute class '$attributeName' on class " . $result['className']
                . " cannot be loaded: it needs 'Marko\\Nope\\Base', which does not exist",
            )
            ->and($caught->getContext())->toBe('While loading ' . $result['path'])
            ->and($caught->getSuggestion())->toBe(
                'Install the package with: composer require marko/nope '
                . '(a package in require-dev is not there after composer install --no-dev). '
                . 'If the class name is wrong, fix it. Remove the attribute if it is not wanted.',
            )
            ->and($caught->getPrevious())->toBeInstanceOf(Error::class);
    });
});

describe('readSource', function (): void {
    it('returns the contents of a readable source file', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/Readable.php', '<?php echo 1;');

        try {
            expect((new ClassFileParser())->readSource($tempDir . '/Readable.php'))->toBe('<?php echo 1;');
        } finally {
            unlink($tempDir . '/Readable.php');
            rmdir($tempDir);
        }
    });

    it(
        'throws ModuleException naming the path with the StreamException as previous when a source file cannot be read',
        function (): void {
            $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
            mkdir($tempDir, 0755, true);
            $file = $tempDir . '/Locked.php';
            file_put_contents($file, '<?php echo 1;');
            chmod($file, 0000);

            try {
                (new ClassFileParser())->readSource($file);
                $this->fail('Expected ModuleException');
            } catch (ModuleException $e) {
                expect($e->getMessage())->toContain($file)
                    ->and($e->getContext())->toContain('Permission denied')
                    ->and($e->getPrevious())->toBeInstanceOf(StreamException::class);
            } finally {
                chmod($file, 0644);
                unlink($file);
                rmdir($tempDir);
            }
        },
    )->skip(fn () => function_exists('posix_geteuid')
        && posix_geteuid() === 0, 'root can read any file');

    it('returns an empty source for a dangling symlink', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir, 0755, true);
        $link = $tempDir . '/.#Lock.php';
        symlink($tempDir . '/does-not-exist', $link);
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;

            return true;
        });

        try {
            expect((new ClassFileParser())->readSource($link))->toBe('')
                ->and($errors)->toBeEmpty();
        } finally {
            restore_error_handler();
            unlink($link);
            rmdir($tempDir);
        }
    })->skip(PHP_OS_FAMILY === 'Windows', 'symlinks need privileges on Windows');
});

it('throws ModuleException when extracting class names from an unreadable file', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    $file = $tempDir . '/Locked.php';
    file_put_contents($file, '<?php namespace App; class Locked {}');
    chmod($file, 0000);

    try {
        expect(fn (): array => (new ClassFileParser())->extractClassNames($file))
            ->toThrow(ModuleException::class, $file);
    } finally {
        chmod($file, 0644);
        unlink($file);
        rmdir($tempDir);
    }
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

it('reads the namespace a file declares', function (string $source, string $expected): void {
    $file = sys_get_temp_dir() . '/marko_namespace_' . bin2hex(random_bytes(8)) . '.php';
    file_put_contents($file, $source);

    try {
        expect(new ClassFileParser()->declaredNamespace($file))->toBe($expected);
    } finally {
        unlink($file);
    }
})->with([
    'a namespace' => ["<?php\nnamespace App\\Reports;\nreturn 1;", 'App\\Reports'],
    'no namespace' => ["<?php\nreturn 1;", ''],
]);
