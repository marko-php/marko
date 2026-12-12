<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\DocsMarkdown\Exceptions\DocsMarkdownException;
use Marko\DocsMarkdown\MarkdownRepository;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\DocsMarkdown\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\DocsMarkdown\MarkdownRepository;

            return [
                'arguments' => [
                    MarkdownRepository::class => ['docsPath' => dirname(__DIR__, 2) . '/docs'],
                ],
            ];
            PHP),
        'docs/intro.md' => <<<'MD'
            ---
            title: Introduction
            ---

            # Introduction

            Start here.
            MD,
        'docs/guide/caching.md' => <<<'MD'
            ---
            title: Caching guide
            ---

            # Caching guide

            Remember expensive results with the tagged cache.
            MD,
        'docs/guide/routing.md' => <<<'MD'
            ---
            title: Routing guide
            ---

            # Routing guide

            Routes map a URL to a controller action.
            MD,
    ],
    use: function (Application $app): void {
        $repository = $app->container->get(MarkdownRepository::class);

        expect($repository->listAllPages())->toBe(['guide/caching', 'guide/routing', 'intro'])
            ->and($repository->getRawMarkdown('guide/caching'))->toContain(
                'Remember expensive results with the tagged cache.',
            )
            ->and(fn () => $repository->getRawMarkdown('guide/missing'))
            ->toThrow(DocsMarkdownException::class, "Markdown page 'guide/missing' not found");
    },
);
