<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\CircularDependencyException;

readonly class ObjectFactoryPlain
{
    /**
     * @param array<string, string> $options
     */
    public function __construct(
        public string $label = 'plain',
        public int $count = 0,
        public array $options = [],
    ) {}
}

readonly class ObjectFactoryReplacement extends ObjectFactoryPlain {}

readonly class ObjectFactoryReplacementTwo extends ObjectFactoryReplacement {}

readonly class ObjectFactorySlim extends ObjectFactoryPlain
{
    public function __construct(
        public string $other = 'other',
    ) {
        parent::__construct();
    }
}

interface ObjectFactoryMarker {}

class ObjectFactoryDep {}

class ObjectFactoryOther {}

class ObjectFactoryBoth extends ObjectFactoryDep implements ObjectFactoryMarker {}

class ObjectFactoryBare {}

readonly class ObjectFactoryNeedsDep
{
    public function __construct(
        public string $given,
        public ObjectFactoryDep $dep,
        public string $name = 'default',
    ) {}
}

readonly class ObjectFactoryTyped
{
    public function __construct(
        public ObjectFactoryDep $single,
        public ObjectFactoryDep|ObjectFactoryOther $either,
        public ObjectFactoryDep&ObjectFactoryMarker $both,
    ) {}
}

readonly class ObjectFactoryResolves
{
    public function __construct(
        public ObjectFactoryDep $fromName,
        public ObjectFactoryDep $fromClosure,
        public Closure $callback,
    ) {}
}

readonly class ObjectFactoryHolder
{
    public function __construct(
        public ObjectFactoryDep $dep,
    ) {}
}

readonly class ObjectFactoryOptional
{
    public function __construct(
        public ?ObjectFactoryDep $dep = null,
        public ?ObjectFactoryMarker $marker = null,
        public ?string $name = 'default',
    ) {}
}

readonly class ObjectFactoryInner
{
    public function __construct(
        public string $label = 'inner',
    ) {}
}

readonly class ObjectFactoryOuter
{
    public function __construct(
        public ObjectFactoryInner $inner,
        public string $label = 'outer',
    ) {}
}

readonly class ObjectFactoryThrows
{
    public function __construct(
        #[SensitiveParameter] public string $secret,
    ) {
        throw new RuntimeException('construction failed');
    }
}

readonly class ObjectFactoryThrowsUnmarked
{
    public function __construct(
        public string $secret,
    ) {
        throw new RuntimeException('construction failed');
    }
}

readonly class ObjectFactoryNeedsCircular
{
    public function __construct(
        public ObjectFactoryCircularChild $child,
        public string $label = 'needs',
    ) {}
}

readonly class ObjectFactoryCircularChild
{
    public function __construct(
        public ObjectFactoryNeedsCircular $parent,
    ) {}
}

/**
 * Source of the fixture classes for the booted-app tests, with {ns} standing for the test's unique
 * namespace.
 *
 * @return array<string, string>
 */
function objectFactorySources(): array
{
    return [
        'Disk' => "class Disk\n{\n    public function __construct(\n        public string \$root = 'none',\n"
            . "        public string \$mode = 'ro',\n    ) {}\n\n"
            . "    public function label(): string\n    {\n        return \$this->root;\n    }\n}",
        'FastDisk' => "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces: Disk::class)]\n"
            . 'class FastDisk extends Disk {}',
        'Maker' => "use Marko\\Core\\Container\\ObjectFactoryInterface;\n\nclass Maker\n{\n"
            . "    public function __construct(\n        public ObjectFactoryInterface \$objectFactory,\n    ) {}\n\n"
            . "    public function disk(string \$root): Disk\n    {\n"
            . "        return \$this->objectFactory->make(Disk::class, ['root' => \$root]);\n    }\n}",
        'DiskPlugin' => "use Marko\\Core\\Attributes\\After;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
            . "#[Plugin(target: Disk::class)]\nclass DiskPlugin\n{\n"
            . "    #[After]\n    public function label(string \$result): string\n    {\n"
            . "        return \$result . '+plugin';\n    }\n}",
    ];
}

/**
 * A project with one app module. The module.php source may use {ns}.
 *
 * @param array<string> $classes
 * @return array{base: string, ns: string}
 */
function objectFactoryProject(
    string $moduleSource,
    array $classes,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-object-factory-$id";
    $ns = "ObjectFactory$id";
    $sources = objectFactorySources();

    foreach (["$base/vendor", "$base/modules", "$base/app/shop/src"] as $dir) {
        mkdir($dir, 0755, true);
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$ns\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents(
        "$base/app/shop/module.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . str_replace('{ns}', $ns, $moduleSource) . ";\n",
    );

    foreach ($classes as $class) {
        file_put_contents(
            "$base/app/shop/src/$class.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\n" . $sources[$class] . "\n",
        );
    }

    return ['base' => $base, 'ns' => $ns];
}

function objectFactoryCleanup(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($dir);
}

function objectFactoryFailure(
    Closure $action,
): ?Throwable {
    try {
        $action();
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/**
 * Whether the secret appears in the message or in any frame argument of the exception or its previous ones.
 */
function objectFactoryLeaks(
    Throwable $exception,
    string $secret,
): bool {
    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        if (str_contains($current->getMessage(), $secret)) {
            return true;
        }

        foreach ($current->getTrace() as $frame) {
            $arguments = $frame['args'] ?? [];
            $found = false;

            array_walk_recursive($arguments, function (mixed $value) use ($secret, &$found): void {
                if (
                    is_string($value)
                    && str_contains($value, $secret)
                ) {
                    $found = true;
                }
            });

            if ($found) {
                return true;
            }
        }
    }

    return false;
}

describe('ObjectFactoryInterface in a booted app', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }

        if ($this->base !== null) {
            objectFactoryCleanup($this->base);
        }
    });

    it('builds the Preference of a class with runtime values', function (): void {
        $project = objectFactoryProject('[]', ['Disk', 'FastDisk', 'Maker']);
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $maker = $app->container->get($project['ns'] . '\\Maker');
        $first = $maker->disk('/first');
        $second = $maker->disk('/second');

        expect($first::class)->toBe($project['ns'] . '\\FastDisk')
            ->and($second::class)->toBe($project['ns'] . '\\FastDisk')
            ->and($first->root)->toBe('/first')
            ->and($second->root)->toBe('/second');
    });

    it('injects the object factory', function (): void {
        $project = objectFactoryProject('[]', ['Disk', 'Maker']);
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $maker = $app->container->get($project['ns'] . '\\Maker');

        expect($maker->objectFactory)->toBe($app->container)
            ->and($app->container->get(ObjectFactoryInterface::class))->toBe($app->container);
    });

    it('applies plugins to an object it builds', function (): void {
        $project = objectFactoryProject('[]', ['Disk', 'Maker', 'DiskPlugin']);
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $maker = $app->container->get($project['ns'] . '\\Maker');

        expect($maker->disk('/data')->label())->toBe('/data+plugin');
    });

    it('merges runtime values over the module\'s arguments', function (): void {
        $project = objectFactoryProject(
            "['arguments' => [\\{ns}\\Disk::class => ['root' => '/configured', 'mode' => 'rw']]]",
            ['Disk', 'Maker'],
        );
        $this->base = $project['base'];

        $app = Application::boot($project['base']);
        $disk = $app->container->get($project['ns'] . '\\Maker')->disk('/runtime');

        expect($disk->root)->toBe('/runtime')
            ->and($disk->mode)->toBe('rw');
    });
});

describe('ObjectFactoryInterface on a container', function (): void {
    it('builds the last Preference of a chain', function (): void {
        $preferences = new PreferenceRegistry();
        $preferences->register(ObjectFactoryPlain::class, ObjectFactoryReplacement::class);
        $preferences->register(ObjectFactoryReplacement::class, ObjectFactoryReplacementTwo::class);
        $container = new Container($preferences);

        $built = $container->make(ObjectFactoryPlain::class, ['label' => 'run', 'options' => ['mode' => 'rw']]);

        expect($built)->toBeInstanceOf(ObjectFactoryReplacementTwo::class)
            ->and($built->label)->toBe('run')
            ->and($built->options)->toBe(['mode' => 'rw']);
    });

    it('autowires parameters that were not passed', function (): void {
        $container = new Container();

        $built = $container->make(ObjectFactoryNeedsDep::class, ['given' => 'run']);

        expect($built->given)->toBe('run')
            ->and($built->dep)->toBeInstanceOf(ObjectFactoryDep::class)
            ->and($built->name)->toBe('default');
    });

    it('accepts an object as a runtime value', function (): void {
        $container = new Container();
        $object = new ObjectFactoryBoth();

        $built = $container->make(ObjectFactoryTyped::class, [
            'single' => $object,
            'either' => $object,
            'both' => $object,
        ]);

        expect($built->single)->toBe($object)
            ->and($built->either)->toBe($object)
            ->and($built->both)->toBe($object);
    });

    it('resolves a class name and calls a closure passed as a runtime value', function (): void {
        $container = new Container();
        $dep = new ObjectFactoryDep();
        $received = null;

        $built = $container->make(ObjectFactoryResolves::class, [
            'fromName' => ObjectFactoryBoth::class,
            'fromClosure' => function (ContainerInterface $given) use ($dep, &$received): ObjectFactoryDep {
                $received = $given;

                return $dep;
            },
            'callback' => fn (): Closure => fn (): string => 'inner',
        ]);

        expect($built->fromName)->toBeInstanceOf(ObjectFactoryBoth::class)
            ->and($received)->toBe($container)
            ->and($built->fromClosure)->toBe($dep)
            ->and(($built->callback)())->toBe('inner');
    });

    it('returns a new instance for a singleton class and leaves the shared one alone', function (): void {
        $container = new Container();
        $container->singleton(ObjectFactoryPlain::class);

        $shared = $container->get(ObjectFactoryPlain::class);
        $made = $container->make(ObjectFactoryPlain::class, ['label' => 'run']);

        expect($made)->not->toBe($shared)
            ->and($made->label)->toBe('run')
            ->and($container->get(ObjectFactoryPlain::class))->toBe($shared);

        $other = new Container();
        $other->singleton(ObjectFactoryPlain::class);

        $madeFirst = $other->make(ObjectFactoryPlain::class);
        $sharedAfter = $other->get(ObjectFactoryPlain::class);

        expect($sharedAfter)->not->toBe($madeFirst)
            ->and($other->get(ObjectFactoryPlain::class))->toBe($sharedAfter);
    });

    it('throws for an unknown parameter name', function (): void {
        $container = new Container();

        $failure = objectFactoryFailure(fn () => $container->make(ObjectFactoryPlain::class, ['lable' => 'x']));

        expect($failure)->toBeInstanceOf(ArgumentException::class)
            ->and($failure->getMessage())
            ->toContain(ObjectFactoryPlain::class)
            ->toContain('lable')
            ->and($failure->getSuggestion())
            ->toContain('label')
            ->toContain('count');
    });

    it('throws for a value of the wrong type', function (): void {
        $container = new Container();

        $literal = objectFactoryFailure(fn () => $container->make(ObjectFactoryPlain::class, ['count' => 'many']));
        $object = objectFactoryFailure(
            fn () => $container->make(ObjectFactoryHolder::class, ['dep' => new ObjectFactoryOther()]),
        );
        $unknownClass = objectFactoryFailure(
            fn () => $container->make(ObjectFactoryHolder::class, ['dep' => 'No\\Such\\Class']),
        );
        $otherClass = objectFactoryFailure(
            fn () => $container->make(ObjectFactoryHolder::class, ['dep' => ObjectFactoryOther::class]),
        );

        expect($literal)->toBeInstanceOf(ArgumentException::class)
            ->and($literal->getMessage())->toContain('count')->toContain('int')->toContain('string')
            ->and($object)->toBeInstanceOf(ArgumentException::class)
            ->and($object->getMessage())->toContain('dep')->toContain(ObjectFactoryDep::class)
            ->toContain(ObjectFactoryOther::class)
            ->and($unknownClass)->toBeInstanceOf(ArgumentException::class)
            ->and($unknownClass->getMessage())->toContain('dep')->toContain('string')->not->toContain('No\\Such')
            ->and($otherClass)->toBeInstanceOf(ArgumentException::class)
            ->and($otherClass->getMessage())->toContain(ObjectFactoryOther::class);
    });

    it('throws for a class bound to a closure', function (): void {
        $ran = false;
        $closure = function () use (&$ran): ObjectFactoryPlain {
            $ran = true;

            return new ObjectFactoryPlain();
        };

        $container = new Container();
        $container->bind(ObjectFactoryPlain::class, $closure);

        $withValues = objectFactoryFailure(fn () => $container->make(ObjectFactoryPlain::class, ['label' => 'x']));
        $withoutValues = objectFactoryFailure(fn () => $container->make(ObjectFactoryPlain::class));

        $preferences = new PreferenceRegistry();
        $preferences->register(ObjectFactoryPlain::class, ObjectFactoryReplacement::class);
        $replaced = new Container($preferences);
        $replaced->bind(ObjectFactoryReplacement::class, $closure);

        $afterPreference = objectFactoryFailure(fn () => $replaced->make(ObjectFactoryPlain::class));

        $bound = new Container($preferences);
        $bound->bind(ObjectFactoryMarker::class, ObjectFactoryPlain::class);
        $bound->bind(ObjectFactoryReplacement::class, $closure);

        $throughBinding = objectFactoryFailure(fn () => $bound->make(ObjectFactoryMarker::class));

        expect($withValues)->toBeInstanceOf(ArgumentException::class)
            ->and($withValues->getMessage())->toContain(ObjectFactoryPlain::class)->toContain('closure')
            ->and($withoutValues)->toBeInstanceOf(ArgumentException::class)
            ->and($afterPreference)->toBeInstanceOf(ArgumentException::class)
            ->and($afterPreference->getMessage())->toContain(ObjectFactoryReplacement::class)
            ->and($throughBinding)->toBeInstanceOf(ArgumentException::class)
            ->and($throughBinding->getMessage())->toContain(ObjectFactoryReplacement::class)
            ->and($ran)->toBeFalse();
    });

    it('throws for a value passed to a class without a constructor', function (): void {
        $container = new Container();

        $failure = objectFactoryFailure(fn () => $container->make(ObjectFactoryBare::class, ['label' => 'x']));

        expect($failure)->toBeInstanceOf(ArgumentException::class)
            ->and($failure->getMessage())->toContain(ObjectFactoryBare::class)->toContain('no constructor')
            ->and($container->make(ObjectFactoryBare::class))->toBeInstanceOf(ObjectFactoryBare::class);
    });

    it('names the replacement when a runtime value has no matching parameter on it', function (): void {
        $preferences = new PreferenceRegistry();
        $preferences->register(ObjectFactoryPlain::class, ObjectFactorySlim::class);
        $container = new Container($preferences);

        $failure = objectFactoryFailure(fn () => $container->make(ObjectFactoryPlain::class, ['label' => 'x']));

        expect($failure)->toBeInstanceOf(ArgumentException::class)
            ->and($failure->getMessage())->toContain(ObjectFactorySlim::class)->toContain('label')
            ->and($failure->getSuggestion())->toContain('other');
    });

    it('shares a singleton dependency between the objects it builds', function (): void {
        $container = new Container();
        $container->singleton(ObjectFactoryDep::class);

        $first = $container->make(ObjectFactoryNeedsDep::class, ['given' => 'one']);
        $second = $container->make(ObjectFactoryNeedsDep::class, ['given' => 'two']);

        expect($first)->not->toBe($second)
            ->and($first->dep)->toBe($second->dep)
            ->and($first->dep)->toBe($container->get(ObjectFactoryDep::class));
    });

    it('does not run the configured factory of a value that was passed', function (): void {
        $ran = false;
        $container = new Container();
        $container->setArguments(ObjectFactoryPlain::class, [
            'label' => function () use (&$ran): string {
                $ran = true;

                return 'configured';
            },
        ]);

        $built = $container->make(ObjectFactoryPlain::class, ['label' => 'run']);

        expect($built->label)->toBe('run')
            ->and($ran)->toBeFalse();
    });

    it('passes null instead of the configured value or an autowired object', function (): void {
        $container = new Container();
        $container->setArguments(ObjectFactoryOptional::class, ['name' => 'configured']);

        $built = $container->make(ObjectFactoryOptional::class, [
            'dep' => null,
            'marker' => null,
            'name' => null,
        ]);

        expect($built->dep)->toBeNull()
            ->and($built->marker)->toBeNull()
            ->and($built->name)->toBeNull();
    });

    it('does not pass runtime values on to a dependency with the same parameter name', function (): void {
        $container = new Container();

        $built = $container->make(ObjectFactoryOuter::class, ['label' => 'run']);

        expect($built->label)->toBe('run')
            ->and($built->inner->label)->toBe('inner');
    });

    it('throws a circular dependency exception when a dependency needs the class being built', function (): void {
        $container = new Container();

        $failure = objectFactoryFailure(fn () => $container->make(ObjectFactoryNeedsCircular::class));

        expect($failure)->toBeInstanceOf(CircularDependencyException::class);
    });

    it('keeps runtime values out of the stack trace of a failure', function (): void {
        $secret = 'S3CR3T-' . bin2hex(random_bytes(8));
        $saved = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $container = new Container();

            $unmarked = objectFactoryFailure(
                fn () => $container->make(ObjectFactoryThrowsUnmarked::class, ['secret' => $secret]),
            );
            $throwing = objectFactoryFailure(
                fn () => $container->make(ObjectFactoryThrows::class, ['secret' => $secret]),
            );
            $mismatch = objectFactoryFailure(
                fn () => $container->make(ObjectFactoryPlain::class, ['count' => $secret]),
            );
            $notAClass = objectFactoryFailure(
                fn () => $container->make(ObjectFactoryHolder::class, ['dep' => $secret]),
            );
            $factoryResult = objectFactoryFailure(
                fn () => $container->make(ObjectFactoryPlain::class, ['count' => fn (): string => $secret]),
            );
        } finally {
            ini_set('zend.exception_ignore_args', $saved === false ? '' : $saved);
        }

        expect(objectFactoryLeaks($unmarked, $secret))->toBeTrue()
            ->and($throwing)->toBeInstanceOf(RuntimeException::class)
            ->and(objectFactoryLeaks($throwing, $secret))->toBeFalse()
            ->and($mismatch)->toBeInstanceOf(ArgumentException::class)
            ->and(objectFactoryLeaks($mismatch, $secret))->toBeFalse()
            ->and($notAClass)->toBeInstanceOf(ArgumentException::class)
            ->and(objectFactoryLeaks($notAClass, $secret))->toBeFalse()
            ->and($factoryResult)->toBeInstanceOf(ArgumentException::class)
            ->and(objectFactoryLeaks($factoryResult, $secret))->toBeFalse();
    });

    it('keeps configured argument values out of the stack trace when get() fails', function (): void {
        $secret = 'S3CR3T-' . bin2hex(random_bytes(8));
        $saved = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $container = new Container();
            $container->setArguments(ObjectFactoryThrowsUnmarked::class, ['secret' => fn (): string => $secret]);
            $container->setArguments(ObjectFactoryThrows::class, ['secret' => fn (): string => $secret]);

            $unmarked = objectFactoryFailure(fn () => $container->get(ObjectFactoryThrowsUnmarked::class));
            $throwing = objectFactoryFailure(fn () => $container->get(ObjectFactoryThrows::class));
        } finally {
            ini_set('zend.exception_ignore_args', $saved === false ? '' : $saved);
        }

        expect(objectFactoryLeaks($unmarked, $secret))->toBeTrue()
            ->and($throwing)->toBeInstanceOf(RuntimeException::class)
            ->and(objectFactoryLeaks($throwing, $secret))->toBeFalse();
    });
});
