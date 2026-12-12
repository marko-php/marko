<?php

declare(strict_types=1);

use Marko\Core\Exceptions\ModuleException;
use Marko\Testing\TestCase;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

// ---------------------------------------------------------------------------

it('extends the phpunit test case so it works as a Pest base via uses()', function (): void {
    expect(new TestCase('test'))->toBeInstanceOf(PhpUnitTestCase::class);
});

it('registers app module autoloaders so an App namespaced class resolves in tests', function (): void {
    $fixtureRoot = dirname(__DIR__, 2) . '/fixtures/project-root';

    $tc = new class ('test') extends TestCase
    {
        public static string $root = '';

        protected function projectRoot(): string
        {
            return self::$root;
        }
    };

    $tc::$root = $fixtureRoot;
    $tc->setUp();

    expect(class_exists('App\Home\HomeService', true))->toBeTrue();
});

it('resolves a class from a module in the modules directory', function (): void {
    $fixtureRoot = dirname(__DIR__, 2) . '/fixtures/project-root';

    $tc = new class ('test') extends TestCase
    {
        public static string $root = '';

        protected function projectRoot(): string
        {
            return self::$root;
        }
    };

    $tc::$root = $fixtureRoot;
    $tc->setUp();

    expect(class_exists('Blog\BlogService', true))->toBeTrue();
});

it('locates the project root when running from a nested module tests directory', function (): void {
    $nestedRoot = dirname(__DIR__, 2) . '/fixtures/nested-project';

    $tc = new class ('test') extends TestCase
    {
        public static string $root = '';

        protected function projectRoot(): string
        {
            return self::$root;
        }
    };

    $tc::$root = $nestedRoot;
    $tc->setUp();

    expect(class_exists('App\Accounts\AccountService', true))->toBeTrue();
});

it('does not require a session or database driver to be installed', function (): void {
    // TestCase must be usable without session/database dependencies.
    $fixtureRoot = dirname(__DIR__, 2) . '/fixtures/project-root';

    $tc = new class ('test') extends TestCase
    {
        public static string $root = '';

        protected function projectRoot(): string
        {
            return self::$root;
        }
    };

    $tc::$root = $fixtureRoot;

    expect(fn () => $tc->setUp())->not->toThrow(Throwable::class);
});

it('registers autoloaders only once across multiple test cases', function (): void {
    // Unique root with no modules so we can count cleanly
    $uniqueRoot = dirname(__DIR__, 2) . '/fixtures/project-root-once';

    if (!is_dir($uniqueRoot . '/vendor')) {
        mkdir($uniqueRoot . '/vendor', 0777, true);
    }

    $makeTC = static function (): TestCase {
        return new class ('test') extends TestCase
        {
            public static string $root = '';

            protected function projectRoot(): string
            {
                return self::$root;
            }

            public function callRegister(): void
            {
                $this->registerModuleAutoloaders();
            }
        };
    };

    $tc1 = $makeTC();
    $tc1::$root = $uniqueRoot;

    $tc2 = $makeTC();
    $tc2::$root = $uniqueRoot;

    $tc1->callRegister();
    $after1 = count(spl_autoload_functions());

    $tc2->callRegister();
    $after2 = count(spl_autoload_functions());

    // Second call must not add more autoloaders
    expect($after2)->toBe($after1);
});

it(
    'does not error and resolves nothing when run from a package dir whose root has no app or modules modules',
    function (): void {
        // Simulate running from within the marko monorepo where vendor/ exists but app/ and modules/ do not
        $monoRepoRoot = dirname(__DIR__, 5); // packages/testing/tests/Unit/TestCase -> monorepo root

        $tc = new class ('test') extends TestCase
        {
            public static string $root = '';

            protected function projectRoot(): string
            {
                return self::$root;
            }
        };

        $tc::$root = $monoRepoRoot;

        expect(fn () => $tc->setUp())->not->toThrow(Throwable::class);
    },
);

it(
    'has registered the autoloaders by the time the test body runs so an App class resolves inside the test closure',
    function (): void {
        // HomeService was registered by the setUp() of an earlier test in this process.
        // This closure body executes after setUp(), confirming registration timing is sufficient.
        expect(class_exists('App\Home\HomeService'))->toBeTrue();
    },
);

/**
 * Build a temporary project with one module app/x and run $test with its root and a fresh namespace.
 *
 * @param callable(string, string): void $test Receives the project root and the module namespace
 */
function withBrokenModuleProject(
    string $manifest,
    callable $test,
): void {
    $root = sys_get_temp_dir() . '/marko-broken-module-' . bin2hex(random_bytes(8));
    $namespace = 'BrokenModule' . bin2hex(random_bytes(6));

    mkdir($root . '/vendor', 0777, true);
    mkdir($root . '/app/x/src', 0777, true);

    file_put_contents($root . '/app/x/composer.json', json_encode([
        'name' => 'app/x',
        'extra' => ['marko' => ['module' => true]],
        'autoload' => ['psr-4' => [$namespace . '\\' => 'src/']],
    ]));
    file_put_contents($root . '/app/x/module.php', $manifest);
    file_put_contents(
        $root . '/app/x/src/Thing.php',
        "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\nclass Thing {}\n",
    );

    try {
        $test($root, $namespace);
    } finally {
        foreach (['/app/x/src/Thing.php', '/app/x/composer.json', '/app/x/module.php'] as $file) {
            unlink($root . $file);
        }

        foreach (['/app/x/src', '/app/x', '/app', '/vendor', ''] as $directory) {
            rmdir($root . $directory);
        }
    }
}

function brokenModuleTestCase(
    string $root,
): TestCase {
    $testCase = new class ('test') extends TestCase
    {
        public static string $root = '';

        protected function projectRoot(): string
        {
            return self::$root;
        }
    };

    $testCase::$root = $root;

    return $testCase;
}

it('reports the module error again in the next test after a failed registration', function (): void {
    withBrokenModuleProject('<?php return 5;', function (string $root): void {
        $message = "Invalid module manifest for 'x': module.php must return an array";

        expect(fn () => brokenModuleTestCase($root)->setUp())
            ->toThrow(ModuleException::class, $message)
            ->and(fn () => brokenModuleTestCase($root)->setUp())
            ->toThrow(ModuleException::class, $message);
    });
});

it('registers the modules on the next call once the broken module is fixed', function (): void {
    withBrokenModuleProject('<?php return 5;', function (string $root, string $namespace): void {
        expect(fn () => brokenModuleTestCase($root)->setUp())->toThrow(ModuleException::class);

        file_put_contents($root . '/app/x/module.php', '<?php return [];');

        brokenModuleTestCase($root)->setUp();

        expect(class_exists($namespace . '\Thing', true))->toBeTrue();
    });
});

it('registers the autoloaders once when registration succeeds', function (): void {
    withBrokenModuleProject('<?php return [];', function (string $root, string $namespace): void {
        $before = count(spl_autoload_functions());

        brokenModuleTestCase($root)->setUp();
        $afterFirst = count(spl_autoload_functions());

        brokenModuleTestCase($root)->setUp();
        $afterSecond = count(spl_autoload_functions());

        expect($afterFirst)->toBe($before + 1)
            ->and($afterSecond)->toBe($afterFirst)
            ->and(class_exists($namespace . '\Thing', true))->toBeTrue();
    });
});
