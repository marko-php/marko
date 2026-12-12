<?php

declare(strict_types=1);

use Marko\Translation\Exceptions\TranslationException;
use Marko\Translation\File\Loader\FileTranslationLoader;

/**
 * Write lang files below a directory.
 *
 * @param array<string, array<string, mixed>> $files "locale/group" => the array the file returns
 */
function moduleTranslationsWrite(
    string $directory,
    array $files,
): void {
    foreach ($files as $name => $translations) {
        $path = "$directory/lang/$name.php";

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, '<?php return ' . var_export($translations, true) . ';');
    }
}

function moduleTranslationsCleanup(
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
            moduleTranslationsCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Module translations', function (): void {
    beforeEach(function (): void {
        $this->base = sys_get_temp_dir() . '/marko-module-translations-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0755, true);
    });

    afterEach(function (): void {
        moduleTranslationsCleanup($this->base);
    });

    it('merges nested keys from modules of different sources', function (): void {
        moduleTranslationsWrite("$this->base/app/blog", [
            'en/messages' => ['auth' => ['login' => 'App login']],
        ]);
        moduleTranslationsWrite("$this->base/modules/x/blog", [
            'en/messages' => ['auth' => ['login' => 'Modules login', 'reset' => 'Modules reset']],
        ]);
        moduleTranslationsWrite("$this->base/vendor/acme/blog", [
            'en/messages' => ['auth' => ['login' => 'Vendor login', 'reset' => 'Vendor reset', 'logout' => 'Vendor logout']],
        ]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: [
                'app/blog' => "$this->base/app/blog",
                'x/blog' => "$this->base/modules/x/blog",
                'acme/blog' => "$this->base/vendor/acme/blog",
            ],
            moduleTiers: ['app/blog' => 2, 'x/blog' => 1, 'acme/blog' => 0],
        );

        expect($loader->load('en', 'messages'))->toBe([
            'auth' => ['login' => 'App login', 'reset' => 'Modules reset', 'logout' => 'Vendor logout'],
        ]);
    });

    it('accepts two modules of the same source that define a key with the same value', function (): void {
        moduleTranslationsWrite("$this->base/vendor/acme/blog", [
            'en/messages' => ['auth' => ['login' => 'Log in', 'blog' => 'Blog only']],
        ]);
        moduleTranslationsWrite("$this->base/vendor/acme/shop", [
            'en/messages' => ['auth' => ['login' => 'Log in', 'shop' => 'Shop only']],
        ]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: [
                'acme/blog' => "$this->base/vendor/acme/blog",
                'acme/shop' => "$this->base/vendor/acme/shop",
            ],
            moduleTiers: ['acme/blog' => 0, 'acme/shop' => 0],
        );

        expect($loader->load('en', 'messages'))->toBe([
            'auth' => ['login' => 'Log in', 'blog' => 'Blog only', 'shop' => 'Shop only'],
        ]);
    });

    it('lets the project lang folder settle a conflict between two modules', function (): void {
        moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/posts' => ['title' => 'Blog title']]);
        moduleTranslationsWrite("$this->base/vendor/acme/shop", ['en/posts' => ['title' => 'Shop title']]);
        moduleTranslationsWrite($this->base, ['en/posts' => ['title' => 'Project title']]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: [
                'acme/blog' => "$this->base/vendor/acme/blog",
                'acme/shop' => "$this->base/vendor/acme/shop",
            ],
            moduleTiers: ['acme/blog' => 0, 'acme/shop' => 0],
        );

        expect($loader->load('en', 'posts'))->toBe(['title' => 'Project title']);
    });

    it(
        'lets a higher source settle two different strings with an array',
        function (array $blog, array $shop, array $project): void {
            moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/posts' => $blog]);
            moduleTranslationsWrite("$this->base/vendor/acme/shop", ['en/posts' => $shop]);
            moduleTranslationsWrite($this->base, ['en/posts' => $project]);

            $loader = new FileTranslationLoader(
                basePath: $this->base,
                modulePaths: [
                    'acme/blog' => "$this->base/vendor/acme/blog",
                    'acme/shop' => "$this->base/vendor/acme/shop",
                ],
                moduleTiers: ['acme/blog' => 0, 'acme/shop' => 0],
            );

            expect($loader->load('en', 'posts'))->toBe($project);
        },
    )->with([
        'a top-level key' => [
            ['title' => 'Blog'],
            ['title' => 'Shop'],
            ['title' => ['short' => 'Project']],
        ],
        'a nested key' => [
            ['card' => ['title' => 'Blog']],
            ['card' => ['title' => 'Shop']],
            ['card' => ['title' => ['short' => 'Project']]],
        ],
        'an empty array' => [
            ['title' => 'Blog'],
            ['title' => 'Shop'],
            ['title' => []],
        ],
    ]);

    it(
        'still throws when one module sets a string, the other an array, and a higher source an array',
        function (): void {
            moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/posts' => ['title' => 'Blog']]);
            moduleTranslationsWrite("$this->base/vendor/acme/shop", ['en/posts' => ['title' => ['short' => 'Shop']]]);
            moduleTranslationsWrite($this->base, ['en/posts' => ['title' => ['short' => 'Project']]]);

            $loader = new FileTranslationLoader(
                basePath: $this->base,
                modulePaths: [
                    'acme/blog' => "$this->base/vendor/acme/blog",
                    'acme/shop' => "$this->base/vendor/acme/shop",
                ],
                moduleTiers: ['acme/blog' => 0, 'acme/shop' => 0],
            );

            expect(fn () => $loader->load('en', 'posts'))->toThrow(TranslationException::class);
        },
    );

    it('prefers a registered namespace over a module with the same short name', function (): void {
        moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/posts' => ['title' => 'Module title']]);
        moduleTranslationsWrite("$this->base/elsewhere", ['en/posts' => ['title' => 'Registered title']]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: ['acme/blog' => "$this->base/vendor/acme/blog"],
            moduleTiers: ['acme/blog' => 0],
        );
        $loader->addNamespace('blog', "$this->base/elsewhere/lang");

        expect($loader->load('en', 'posts', 'blog'))->toBe(['title' => 'Registered title']);
    });

    it(
        'throws when two modules of the same source and short name define a namespaced key differently',
        function (): void {
            moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/errors' => ['404' => 'Not found']]);
            moduleTranslationsWrite("$this->base/vendor/other/blog", ['en/errors' => ['404' => 'Missing']]);

            $loader = new FileTranslationLoader(
                basePath: $this->base,
                modulePaths: [
                    'acme/blog' => "$this->base/vendor/acme/blog",
                    'other/blog' => "$this->base/vendor/other/blog",
                ],
                moduleTiers: ['acme/blog' => 0, 'other/blog' => 0],
            );

            try {
                $loader->load('en', 'errors', 'blog');
                $thrown = null;
            } catch (TranslationException $exception) {
                $thrown = $exception;
            }

            $details = $thrown?->getMessage() . ' ' . $thrown?->getContext();

            expect($thrown)->toBeInstanceOf(TranslationException::class)
                ->and($details)->toContain('blog::errors.404')
                ->and($details)->toContain("$this->base/vendor/acme/blog/lang/en/errors.php")
                ->and($details)->toContain("$this->base/vendor/other/blog/lang/en/errors.php");
        },
    );

    it('suggests only an app module to settle a namespaced conflict', function (): void {
        moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/errors' => ['404' => 'Not found']]);
        moduleTranslationsWrite("$this->base/vendor/other/blog", ['en/errors' => ['404' => 'Missing']]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: [
                'acme/blog' => "$this->base/vendor/acme/blog",
                'other/blog' => "$this->base/vendor/other/blog",
            ],
            moduleTiers: ['acme/blog' => 0, 'other/blog' => 0],
        );

        try {
            $loader->load('en', 'errors', 'blog');
            $suggestion = '';
        } catch (TranslationException $exception) {
            $suggestion = $exception->getSuggestion();
        }

        expect($suggestion)
            ->toContain('app module')
            ->toContain("short name 'blog'")
            ->toContain('rename')
            ->not->toContain('lang/ folder');
    });

    it('lets an app module settle two different strings with an array for a namespaced key', function (): void {
        moduleTranslationsWrite("$this->base/vendor/acme/blog", ['en/errors' => ['404' => 'Not found']]);
        moduleTranslationsWrite("$this->base/vendor/other/blog", ['en/errors' => ['404' => 'Missing']]);
        moduleTranslationsWrite("$this->base/app/blog", ['en/errors' => ['404' => ['title' => 'Gone']]]);

        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: [
                'acme/blog' => "$this->base/vendor/acme/blog",
                'other/blog' => "$this->base/vendor/other/blog",
                'app/blog' => "$this->base/app/blog",
            ],
            moduleTiers: ['acme/blog' => 0, 'other/blog' => 0, 'app/blog' => 2],
        );

        expect($loader->load('en', 'errors', 'blog'))->toBe(['404' => ['title' => 'Gone']]);
    });

    it('throws for a namespace that is neither registered nor a module name', function (): void {
        $loader = new FileTranslationLoader(
            basePath: $this->base,
            modulePaths: ['acme/blog' => "$this->base/vendor/acme/blog"],
            moduleTiers: ['acme/blog' => 0],
        );

        expect(fn () => $loader->load('en', 'posts', 'shop'))
            ->toThrow(TranslationException::class, "Translation namespace 'shop' is not registered");
    });
});
