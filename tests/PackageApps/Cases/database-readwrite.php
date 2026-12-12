<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\DatabaseReadwrite\Entity\Note;
use PackageApps\DatabaseReadwrite\Repository\NoteRepository;

// The docs name the PostgreSQL and MySQL drivers. Two SQLite files stand in for the servers, so the case can
// look into each node: write.sqlite is the primary and read.sqlite is the replica.
return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'readwrite',
                'connections' => [
                    'write' => [
                        'driver' => 'sqlite',
                        'database' => dirname(__DIR__) . '/storage/write.sqlite',
                    ],
                    'read' => [
                        [
                            'driver' => 'sqlite',
                            'database' => dirname(__DIR__) . '/storage/read.sqlite',
                        ],
                    ],
                ],
            ];
            PHP,
        ...packageAppModule('PackageApps\\DatabaseReadwrite\\'),
        'app/package-app/src/Entity/Note.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\DatabaseReadwrite\Entity;

            use Marko\Database\Attributes\Column;
            use Marko\Database\Attributes\Table;
            use Marko\Database\Entity\Entity;

            #[Table('notes')]
            class Note extends Entity
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int $id = null;

                #[Column(length: 255)]
                public string $body = '';
            }
            PHP,
        'app/package-app/src/Repository/NoteRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\DatabaseReadwrite\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\DatabaseReadwrite\Entity\Note;

            /**
             * @extends Repository<Note>
             */
            class NoteRepository extends Repository
            {
                protected const string ENTITY_CLASS = Note::class;
            }
            PHP,
    ],
    use: function (Application $app): void {
        $storage = getcwd() . '/storage';
        $bodies = fn (): array => $app->container->get(ConnectionInterface::class)
            ->query('SELECT body FROM notes');

        // A separate PDO fills the replica, so the app can only see the row by reading from it.
        $replica = new PDO('sqlite:' . $storage . '/read.sqlite');
        $replica->exec('CREATE TABLE notes (body VARCHAR(255))');
        $replica->exec("INSERT INTO notes (body) VALUES ('On the replica')");

        expect($bodies())->toBe([['body' => 'On the replica']]);

        migratePackageApp($app);

        $note = new Note();
        $note->body = 'On the primary';
        $app->container->get(NoteRepository::class)->save($note);

        $diff = runIntegrationCommand($app, 'db:diff');

        expect($bodies())->toBe([['body' => 'On the primary']])
            ->and($diff['exitCode'])->toBe(0, $diff['output']);

        $primary = new PDO('sqlite:' . $storage . '/write.sqlite');
        $replicaTables = $replica->query("SELECT name FROM sqlite_master WHERE type = 'table'")
            ->fetchAll(PDO::FETCH_COLUMN);

        expect($primary->query('SELECT body FROM notes')->fetchAll(PDO::FETCH_COLUMN))->toBe(['On the primary'])
            ->and($replicaTables)->toBe(['notes']);
    },
);
