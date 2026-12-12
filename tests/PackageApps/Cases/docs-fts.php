<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Docs\Contract\DocsSearchInterface;
use Marko\Docs\ValueObject\DocsNavEntry;
use Marko\Docs\ValueObject\DocsQuery;
use Marko\Docs\ValueObject\DocsResult;
use Marko\DocsFts\FtsSearch;
use Marko\DocsFts\Indexing\FtsIndexBuilder;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\DocsFts\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\DocsFts\FtsSearch;
            use Marko\DocsMarkdown\MarkdownRepository;

            return [
                'arguments' => [
                    MarkdownRepository::class => ['docsPath' => dirname(__DIR__, 2) . '/docs'],
                    FtsSearch::class => ['indexPath' => dirname(__DIR__, 2) . '/storage/docs.sqlite'],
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
        // docs-fts:build writes into the package folder, so the index is built into the project's storage/
        $app->container->get(FtsIndexBuilder::class)->build(getcwd() . '/storage/docs.sqlite');

        $search = $app->container->get(DocsSearchInterface::class);
        $results = $search->search(new DocsQuery('tagged'));
        $nav = array_map(fn (DocsNavEntry $entry): string => $entry->id, $search->listNav());

        expect($search)->toBeInstanceOf(FtsSearch::class)
            ->and($search->driverName())->toBe('docs-fts')
            ->and(array_map(fn (DocsResult $result): string => $result->pageId, $results))->toBe(['guide/caching'])
            ->and($results[0]->title)->toBe('Caching guide')
            ->and($results[0]->excerpt)->toContain('<mark>tagged</mark>')
            ->and($search->getPage('guide/routing')->title)->toBe('Routing guide')
            ->and($search->getPage('guide/routing')->content)->toContain('Routes map a URL')
            ->and($nav)->toBe(['guide/caching', 'guide/routing', 'intro']);
    },
);
