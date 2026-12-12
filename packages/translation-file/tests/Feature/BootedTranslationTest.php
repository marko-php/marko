<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\RequestStateResetter;
use Marko\Translation\Contracts\TranslationLoaderInterface;
use Marko\Translation\Contracts\TranslatorInterface;
use Marko\Translation\Exceptions\TranslationException;
use Marko\Translation\File\Loader\FileTranslationLoader;

readonly class LocaleSwitchingService
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    public function switchTo(
        string $locale,
    ): void {
        $this->translator->setLocale($locale);
    }
}

readonly class GreetingService
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {}

    public function greet(): string
    {
        return $this->translator->get('messages.hi');
    }
}

/**
 * Build a project whose vendor/marko/* link to this monorepo (the packages
 * needed to boot and translate), with a fixed locale so APP_LOCALE cannot
 * change the result, plus the given modules and project lang files.
 *
 * @param array<string, array{name: string, require?: list<string>, lang?: array<string, array<string, mixed>>, moduleFile?: string}> $modules
 *   Keyed by the module directory below the project root (vendor/acme/blog, modules/x/blog,
 *   app/blog). `lang` maps "locale/group" to the array that lang file returns.
 * @param array<string, array<string, mixed>> $projectLang Same mapping for the project's own lang/ folder
 */
function fileTranslationProject(
    array $modules = [],
    array $projectLang = [],
    string $locale = 'en',
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-file-translation-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['config', 'core', 'routing', 'translation', 'translation-file'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/translation.php",
        "<?php\n\nreturn ['locale' => '$locale', 'fallback_locale' => 'en'];\n",
    );

    foreach ($modules as $directory => $module) {
        fileTranslationWriteModule($base, $directory, $module);
    }

    fileTranslationWriteLang("$base/lang", $projectLang);

    return $base;
}

/**
 * @param array{name: string, require?: list<string>, lang?: array<string, array<string, mixed>>, moduleFile?: string} $module
 */
function fileTranslationWriteModule(
    string $base,
    string $directory,
    array $module,
): void {
    $composer = ['name' => $module['name'], 'extra' => ['marko' => ['module' => true]]];

    if (($module['require'] ?? []) !== []) {
        $composer['require'] = array_fill_keys($module['require'], '*');
    }

    mkdir("$base/$directory", 0755, true);
    file_put_contents("$base/$directory/composer.json", json_encode($composer));

    fileTranslationWriteLang("$base/$directory/lang", $module['lang'] ?? []);

    if (isset($module['moduleFile'])) {
        file_put_contents("$base/$directory/module.php", $module['moduleFile']);
    }
}

/**
 * A module.php whose boot callback registers a namespace on the loader type given.
 * The folder is $base/shared-lang, outside every module's lang/ folder.
 *
 * @param class-string $loaderType
 */
function fileTranslationBootModuleFile(
    string $loaderType,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        return [
            'boot' => function (\\$loaderType \$loader): void {
                \$loader->addNamespace('extras', dirname(__DIR__, 2) . '/shared-lang');
            },
        ];
        PHP;
}

/**
 * @param array<string, array<string, mixed>> $files "locale/group" => the array the file returns
 */
function fileTranslationWriteLang(
    string $directory,
    array $files,
): void {
    foreach ($files as $name => $translations) {
        $path = "$directory/$name.php";

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, '<?php return ' . var_export($translations, true) . ';');
    }
}

/**
 * The names of the project's own modules in the order the repository returns them.
 *
 * @return list<string>
 */
function fileTranslationLoadOrder(
    ModuleRepositoryInterface $repository,
): array {
    return array_values(array_filter(
        array_map(
            fn (ModuleManifest $module): string => $module->name,
            $repository->all(),
        ),
        fn (string $name): bool => in_array($name, ['acme/blog', 'app/blog', 'x/blog'], true),
    ));
}

/**
 * Remove a project. Symlinks are unlinked, never followed into packages/.
 */
function fileTranslationCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            fileTranslationCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Booted file translations', function (): void {
    beforeEach(function (): void {
        $this->projects = [];
    });

    afterEach(function (): void {
        foreach ($this->projects as $project) {
            fileTranslationCleanup($project);
        }
    });

    it('resolves the translator in a booted app', function (): void {
        $base = $this->projects[] = fileTranslationProject();

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator)->toBeInstanceOf(TranslatorInterface::class);
    });

    it('reads a module\'s own lang folder', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts' => ['title' => 'Blog post']]],
        ]);

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator->get('posts.title'))->toBe('Blog post');
    });

    it('reads a module\'s lang folder through its short name as the namespace', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'lang' => ['en/posts' => ['title' => 'Blog post']]],
        ]);

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator->get('blog::posts.title'))->toBe('Blog post');
    });

    it(
        'lets an app translation override the same key from a vendor module, whatever order the modules load in',
        function (
            array $vendorRequire,
            array $loadOrder,
        ): void {
            $base = $this->projects[] = fileTranslationProject([
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'require' => $vendorRequire,
                    'lang' => ['en/posts' => ['title' => 'Vendor title', 'intro' => 'Vendor intro']],
                ],
                'app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts' => ['title' => 'App title']]],
            ]);

            $container = Application::boot($base)->container;
            $translator = $container->get(TranslatorInterface::class);

            expect(fileTranslationLoadOrder($container->get(ModuleRepositoryInterface::class)))->toBe($loadOrder)
                ->and($translator->get('posts.title'))->toBe('App title')
                ->and($translator->get('posts.intro'))->toBe('Vendor intro');
        },
    )->with([
        'no require' => [[], ['acme/blog', 'app/blog']],
        'vendor requires app' => [['app/blog'], ['app/blog', 'acme/blog']],
    ]);

    it('lets the project lang folder override a module', function (): void {
        $base = $this->projects[] = fileTranslationProject(
            modules: [
                'app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts' => ['title' => 'App title']]],
            ],
            projectLang: ['en/posts' => ['title' => 'Project title']],
        );

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator->get('posts.title'))->toBe('Project title');
    });

    it('throws when two modules of the same source define the same key differently', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'lang' => ['en/posts' => ['title' => 'Blog title']]],
            'vendor/acme/shop' => ['name' => 'acme/shop', 'lang' => ['en/posts' => ['title' => 'Shop title']]],
        ]);

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        try {
            $translator->get('posts.title');
            $thrown = null;
        } catch (TranslationException $exception) {
            $thrown = $exception;
        }

        $details = $thrown?->getMessage() . ' ' . $thrown?->getContext();

        expect($thrown)->toBeInstanceOf(TranslationException::class)
            ->and($details)->toContain('posts.title')
            ->and($details)->toContain("$base/vendor/acme/blog/lang/en/posts.php")
            ->and($details)->toContain("$base/vendor/acme/shop/lang/en/posts.php");
    });

    it('lets an app module settle a conflict between two packages', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'lang' => ['en/posts' => ['title' => 'Blog title']]],
            'vendor/acme/shop' => ['name' => 'acme/shop', 'lang' => ['en/posts' => ['title' => 'Shop title']]],
            'app/site' => ['name' => 'app/site', 'lang' => ['en/posts' => ['title' => 'Site title']]],
        ]);

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator->get('posts.title'))->toBe('Site title');
    });

    it('uses a namespace registered through the loader interface in a boot callback', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'app/widgets' => [
                'name' => 'app/widgets',
                'moduleFile' => fileTranslationBootModuleFile(TranslationLoaderInterface::class),
            ],
        ]);
        fileTranslationWriteLang("$base/shared-lang", ['en/footer' => ['copyright' => 'All rights reserved']]);

        $container = Application::boot($base)->container;

        expect($container->get(TranslatorInterface::class)->get('extras::footer.copyright'))
            ->toBe('All rights reserved')
            ->and($container->get(TranslationLoaderInterface::class))
            ->toBe($container->get(TranslationLoaderInterface::class));
    });

    it(
        'shares the locale between services',
        function (
            bool $switcherFirst,
        ): void {
            $base = $this->projects[] = fileTranslationProject(
                projectLang: [
                    'en/messages' => ['hi' => 'Hello'],
                    'fr/messages' => ['hi' => 'Bonjour'],
                ],
            );
            $container = Application::boot($base)->container;

            if ($switcherFirst) {
                $switcher = $container->get(LocaleSwitchingService::class);
                $greeter = $container->get(GreetingService::class);
            } else {
                $greeter = $container->get(GreetingService::class);
                $switcher = $container->get(LocaleSwitchingService::class);
            }

            $before = $greeter->greet();
            $switcher->switchTo('fr');

            expect($before)->toBe('Hello')
                ->and($greeter->greet())->toBe('Bonjour');
        },
    )->with([
        'switcher resolved first' => [true],
        'greeter resolved first' => [false],
    ]);

    it('restores the configured locale on reset', function (): void {
        $base = $this->projects[] = fileTranslationProject(
            projectLang: [
                'en/messages' => ['hi' => 'Hello'],
                'fr/messages' => ['hi' => 'Bonjour'],
            ],
            locale: 'fr',
        );
        $container = Application::boot($base)->container;
        $switcher = $container->get(LocaleSwitchingService::class);
        $greeter = $container->get(GreetingService::class);

        $switcher->switchTo('en');
        $changed = $greeter->greet();

        new RequestStateResetter($container)->reset();

        expect($changed)->toBe('Hello')
            ->and($greeter->greet())->toBe('Bonjour')
            ->and($container->get(TranslatorInterface::class)->getLocale())->toBe('fr');
    });

    it('uses a namespace registered in a boot callback', function (): void {
        $base = $this->projects[] = fileTranslationProject([
            'app/widgets' => [
                'name' => 'app/widgets',
                'moduleFile' => fileTranslationBootModuleFile(FileTranslationLoader::class),
            ],
        ]);
        fileTranslationWriteLang("$base/shared-lang", ['en/footer' => ['copyright' => 'All rights reserved']]);

        $translator = Application::boot($base)->container->get(TranslatorInterface::class);

        expect($translator->get('extras::footer.copyright'))->toBe('All rights reserved');
    });
});
