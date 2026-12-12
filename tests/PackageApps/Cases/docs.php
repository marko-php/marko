<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Docs\Contract\DocsSearchInterface;
use Marko\DocsFts\FtsSearch;
use Marko\DocsFts\Indexing\FtsIndexBuilder;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Docs\HelpDesk;

return new PackageCase(
    with: ['docs-fts'],
    files: [
        ...packageAppModule('PackageApps\\Docs\\', <<<'PHP'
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
        'app/package-app/src/HelpDesk.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Docs;

            use Marko\Docs\Contract\DocsSearchInterface;
            use Marko\Docs\ValueObject\DocsQuery;

            readonly class HelpDesk
            {
                public function __construct(
                    private DocsSearchInterface $docsSearch,
                ) {}

                public function answer(
                    string $question,
                ): ?string {
                    $results = $this->docsSearch->search(new DocsQuery($question, limit: 1));

                    return $results === []
                        ? null
                        : "{$results[0]->title} ({$results[0]->pageId})";
                }
            }
            PHP,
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

        $helpDesk = $app->container->get(HelpDesk::class);

        expect($app->container->get(DocsSearchInterface::class))->toBeInstanceOf(FtsSearch::class)
            ->and($helpDesk->answer('routes'))->toBe('Routing guide (guide/routing)')
            ->and($helpDesk->answer('tagged'))->toBe('Caching guide (guide/caching)')
            ->and($helpDesk->answer('nonexistent'))->toBeNull();
    },
);
