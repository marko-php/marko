<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\DatabaseSqlite\Entity\Note;
use PackageApps\DatabaseSqlite\Repository\NoteRepository;

return new PackageCase(
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\DatabaseSqlite\\'),
        'app/package-app/src/Entity/Note.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\DatabaseSqlite\Entity;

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

            namespace PackageApps\DatabaseSqlite\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\DatabaseSqlite\Entity\Note;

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
        $connection = $app->container->get(ConnectionInterface::class);

        expect($connection)->toBeInstanceOf(SqliteConnection::class)
            ->and($connection->driverName())->toBe('sqlite');

        migratePackageApp($app);

        $notes = $app->container->get(NoteRepository::class);
        $note = new Note();
        $note->body = 'Remember the milk';
        $notes->save($note);

        $found = $notes->find($note->id);

        // A second PDO handle reads the file itself, not the app's connection.
        $file = new PDO('sqlite:' . getcwd() . '/storage/database.sqlite');
        $rows = $file->query('SELECT id, body FROM notes')->fetchAll(PDO::FETCH_ASSOC);

        expect($found->body)->toBe('Remember the milk')
            ->and($rows)->toBe([['id' => $note->id, 'body' => 'Remember the milk']]);
    },
);
