<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use App\SaveSafety\Entity\Post;
use App\SaveSafety\Entity\User;
use App\SaveSafety\Entity\UserBilling;
use App\SaveSafety\Entity\UserSettings;
use App\SaveSafety\Repository\PostRepository;
use App\SaveSafety\Repository\UserRepository;
use DateTimeImmutable;
use Marko\Core\Application;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\TransactionConflictException;
use Marko\Database\Repository\Repository;
use RuntimeException;
use Throwable;
use WeakReference;

class RollbackTestConflictException extends TransactionConflictException {}

#[Table('rollback_notes')]
class RollbackNote extends Entity
{
    #[Column(primaryKey: true, length: 20)]
    public string $code;

    #[Column]
    public string $body = '';
}

/**
 * @extends Repository<RollbackNote>
 */
class RollbackNoteRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackNote::class;
}

#[Table('rollback_stamps')]
#[Timestamps]
class RollbackStamp extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $title = '';

    #[Column]
    public DateTimeImmutable $createdAt;

    #[Column]
    public DateTimeImmutable $updatedAt;
}

/**
 * @extends Repository<RollbackStamp>
 */
class RollbackStampRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackStamp::class;
}

#[Table('rollback_locked')]
#[Timestamps(updatedAt: null)]
class RollbackLocked extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $title = '';

    #[Column]
    public readonly DateTimeImmutable $createdAt;
}

/**
 * @extends Repository<RollbackLocked>
 */
class RollbackLockedRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackLocked::class;
}

#[Table('rollback_hooked')]
class RollbackHooked extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id {
        set(int $value) {
            $this->id = $value;
        }
    }

    #[Column]
    public string $name = '';
}

/**
 * @extends Repository<RollbackHooked>
 */
class RollbackHookedRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackHooked::class;
}

#[Table('rollback_items')]
class RollbackItem extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public int $id;

    #[Column]
    public string $name = '';
}

/**
 * @extends Repository<RollbackItem>
 */
class RollbackItemRepository extends Repository
{
    protected const string ENTITY_CLASS = RollbackItem::class;
}

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose app/ links to the
 * fixture app module, with an in-memory SQLite database.
 */
function rollbackTestProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-rollback-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'clock', 'database', 'database-sqlite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    symlink("$root/packages/database-sqlite/tests/Fixtures/SaveSafetyApp", "$base/app");

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );

    return $base;
}

/**
 * Delete a project built by rollbackTestProject(). Symlinks are unlinked, never followed.
 */
function rollbackTestCleanup(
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
            rollbackTestCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Create the posts table of the fixture app by hand.
 */
function rollbackTestTables(
    Application $app,
): ConnectionInterface {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE save_safety_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(50) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'draft\')',
    );

    return $connection;
}

/**
 * Create the tables of the entities defined in this file.
 */
function rollbackTestOwnTables(
    ConnectionInterface $connection,
): void {
    $connection->execute('CREATE TABLE rollback_notes (code VARCHAR(20) PRIMARY KEY, body VARCHAR(50) NOT NULL)');
    $connection->execute(
        'CREATE TABLE rollback_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE rollback_locked (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(50) NOT NULL, created_at TIMESTAMP NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE rollback_hooked (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(50) NOT NULL)',
    );
    $connection->execute(
        'CREATE TABLE rollback_stamps (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(50) NOT NULL, created_at TIMESTAMP NOT NULL, updated_at TIMESTAMP NOT NULL)',
    );
}

/**
 * Run the callback in a transaction and roll it back by throwing out of it.
 */
function rollbackTestRolledBack(
    TransactionInterface $transaction,
    callable $callback,
): void {
    try {
        $transaction->transaction(function () use ($callback): never {
            $callback();

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
        // The transaction is rolled back
    }
}

describe('Repository rollback', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = rollbackTestProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        rollbackTestCleanup($this->base);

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
    });

    it('inserts an entity built outside the callback when the transaction is retried', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Retried';
        $runs = 0;

        $transaction->transaction(function () use ($posts, $post, &$runs): void {
            $runs++;
            $posts->save($post);

            if ($runs === 1) {
                throw new RollbackTestConflictException('conflict');
            }
        }, attempts: 3, backoff: 0);

        expect($runs)->toBe(2)
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'Retried']],
            )
            ->and($post->id)->not->toBeNull();
    });

    it('writes a change to a loaded entity when the transaction is retried', function (): void {
        $connection = rollbackTestTables($this->app);
        $connection->execute('INSERT INTO save_safety_posts (title, status) VALUES (\'Original\', \'published\')');
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        /** @var Post $post */
        $post = $posts->find(1);
        $post->title = 'Changed';
        $runs = 0;

        $transaction->transaction(function () use ($posts, $post, &$runs): void {
            $runs++;
            $posts->save($post);

            if ($runs === 1) {
                throw new RollbackTestConflictException('conflict');
            }
        }, attempts: 3, backoff: 0);

        expect($runs)->toBe(2)
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => 1, 'title' => 'Changed']],
            );
    });

    it('inserts an entity with its own key when the transaction is retried', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        rollbackTestOwnTables($connection);
        $notes = $this->app->container->get(RollbackNoteRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $note = new RollbackNote();
        $note->code = 'abc';
        $note->body = 'First';
        $runs = 0;

        $transaction->transaction(function () use ($notes, $note, &$runs): void {
            $runs++;
            $notes->save($note);

            if ($runs === 1) {
                throw new RollbackTestConflictException('conflict');
            }
        }, attempts: 3, backoff: 0);

        expect($runs)->toBe(2)
            ->and($connection->query('SELECT code, body FROM rollback_notes'))->toBe(
                [['code' => 'abc', 'body' => 'First']],
            );
    });

    it('inserts an entity again after its transaction was rolled back', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Rolled back';
        rollbackTestRolledBack($transaction, fn () => $posts->save($post));
        $keyInBetween = $post->id;

        $posts->save($post);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'Rolled back']],
            );
    });

    it('does not write to another row that got the rolled-back key', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $rolledBack = new Post();
        $rolledBack->title = 'Rolled back';
        rollbackTestRolledBack($transaction, fn () => $posts->save($rolledBack));

        $other = new Post();
        $other->title = 'Other';
        $posts->save($other);

        $rolledBack->title = 'Saved after';
        $posts->save($rolledBack);

        expect($other->id)->toBe(1)
            ->and($rolledBack->id)->toBe(2)
            ->and($connection->query('SELECT id, title FROM save_safety_posts ORDER BY id'))->toBe(
                [['id' => 1, 'title' => 'Other'], ['id' => 2, 'title' => 'Saved after']],
            );
    });

    it('unsets a generated key that had no value before the insert', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        rollbackTestOwnTables($connection);
        $items = $this->app->container->get(RollbackItemRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $item = new RollbackItem();
        $item->name = 'Rolled back';
        rollbackTestRolledBack($transaction, fn () => $items->save($item));
        $keyInBetween = isset($item->id);

        $items->save($item);

        expect($keyInBetween)->toBeFalse()
            ->and($connection->query('SELECT id, name FROM rollback_items'))->toBe(
                [['id' => $item->id, 'name' => 'Rolled back']],
            );
    });

    it('restores an entity that was saved twice in the rolled-back transaction', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'First';
        rollbackTestRolledBack($transaction, function () use ($posts, $post): void {
            $posts->save($post);
            $post->title = 'Second';
            $posts->save($post);
        });
        $keyInBetween = $post->id;

        $posts->save($post);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'Second']],
            );
    });

    it('restores an entity saved in a released savepoint when the outer transaction rolls back', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'In savepoint';
        rollbackTestRolledBack($transaction, function () use ($transaction, $posts, $post): void {
            $transaction->transaction(fn () => $posts->save($post));
        });
        $keyInBetween = $post->id;

        $posts->save($post);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'In savepoint']],
            );
    });

    it('restores only what was saved in a rolled-back savepoint', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Inserted outside';
        $keys = [];

        $transaction->transaction(function () use ($transaction, $posts, $post, &$keys): void {
            $posts->save($post);
            $inserted = $post->id;

            $post->title = 'Changed inside';
            rollbackTestRolledBack($transaction, fn () => $posts->save($post));
            $keys = [$inserted, $post->id];

            $posts->save($post);
        });

        expect($keys)->toBe([1, 1])
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => 1, 'title' => 'Changed inside']],
            );
    });

    it('restores the companions of an entity', function (): void {
        $connection = rollbackTestTables($this->app);
        $connection->execute(
            'CREATE TABLE save_safety_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email VARCHAR(50) NOT NULL, plan VARCHAR(20), customer_id VARCHAR(20), theme VARCHAR(20))',
        );
        $connection->execute('INSERT INTO save_safety_users (email) VALUES (\'a@example.com\')');
        $users = $this->app->container->get(UserRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $created = new User();
        $created->email = 'new@example.com';
        $createdSettings = new UserSettings();
        $createdSettings->theme = 'dark';
        $createdBilling = new UserBilling();
        $createdBilling->plan = 'pro';
        $created->attachCompanion($createdSettings);
        $created->attachCompanion($createdBilling);

        /** @var User $loaded */
        $loaded = $users->find(1);

        /** @var UserSettings $loadedSettings */
        $loadedSettings = $loaded->companion(UserSettings::class);
        $loadedSettings->theme = 'dark';
        $runs = 0;

        $transaction->transaction(function () use ($users, $created, $loaded, &$runs): void {
            $runs++;
            $users->save($created);
            $users->save($loaded);

            if ($runs === 1) {
                throw new RollbackTestConflictException('conflict');
            }
        }, attempts: 3, backoff: 0);

        expect($runs)->toBe(2)
            ->and($connection->query('SELECT id, email, theme, plan FROM save_safety_users ORDER BY id'))->toBe([
                ['id' => 1, 'email' => 'a@example.com', 'theme' => 'dark', 'plan' => null],
                ['id' => $created->id, 'email' => 'new@example.com', 'theme' => 'dark', 'plan' => 'pro'],
            ]);
    });

    it('restores the entities of a rolled-back insertBatch', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $first = new Post();
        $first->title = 'First';
        $second = new Post();
        $second->title = 'Second';

        rollbackTestRolledBack($transaction, fn () => $posts->insertBatch([$first, $second]));
        $keysInBetween = [$first->id, $second->id];

        $posts->save($first);
        $posts->save($second);

        expect($keysInBetween)->toBe([null, null])
            ->and($connection->query('SELECT id, title FROM save_safety_posts ORDER BY id'))->toBe(
                [['id' => $first->id, 'title' => 'First'], ['id' => $second->id, 'title' => 'Second']],
            );
    });

    it('resets the timestamps the repository filled and keeps the ones the app set', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        rollbackTestOwnTables($connection);
        $stamps = $this->app->container->get(RollbackStampRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $filled = new RollbackStamp();
        $filled->title = 'Filled';
        $set = new RollbackStamp();
        $set->title = 'Set';
        $set->createdAt = new DateTimeImmutable('2020-01-02 03:04:05');

        rollbackTestRolledBack($transaction, function () use ($stamps, $filled, $set): void {
            $stamps->save($filled);
            $stamps->save($set);
        });

        expect(isset($filled->createdAt))->toBeFalse()
            ->and(isset($filled->updatedAt))->toBeFalse()
            ->and(isset($set->updatedAt))->toBeFalse()
            ->and($set->createdAt->format('Y-m-d H:i:s'))->toBe('2020-01-02 03:04:05');
    });

    it('keeps a timestamp the app set between two saves of the rolled-back transaction', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        rollbackTestOwnTables($connection);
        $stamps = $this->app->container->get(RollbackStampRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $stamp = new RollbackStamp();
        $stamp->title = 'Stamped';

        rollbackTestRolledBack($transaction, function () use ($stamps, $stamp): void {
            $stamps->save($stamp);
            $stamp->createdAt = new DateTimeImmutable('2020-01-02 03:04:05');
            $stamps->save($stamp);
        });

        $stamps->save($stamp);

        expect($connection->query('SELECT created_at FROM rollback_stamps'))->toBe(
            [['created_at' => '2020-01-02 03:04:05']],
        );
    });

    it('keeps a property the app changed after the save', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        rollbackTestOwnTables($connection);
        $stamps = $this->app->container->get(RollbackStampRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $stamp = new RollbackStamp();
        $stamp->title = 'Saved';

        rollbackTestRolledBack($transaction, function () use ($stamps, $stamp): void {
            $stamps->save($stamp);
            $stamp->title = 'Changed after';
            $stamp->updatedAt = new DateTimeImmutable('2021-02-03 04:05:06');
        });

        $keyInBetween = $stamp->id;
        $stamps->save($stamp);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT title, updated_at FROM rollback_stamps'))->toBe(
                [['title' => 'Changed after', 'updated_at' => '2021-02-03 04:05:06']],
            );
    });

    it('keeps a key the app set after the save', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Saved';

        rollbackTestRolledBack($transaction, function () use ($posts, $post): void {
            $posts->save($post);
            $post->id = 99;
        });

        $exception = null;

        try {
            $posts->save($post);
        } catch (EntityRowMissingException $caught) {
            $exception = $caught;
        }

        expect($post->id)->toBe(99)
            ->and($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 0]]);
    });

    it('restores entities when the connection is reset', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);

        $post = new Post();
        $post->title = 'Abandoned';
        $connection->beginTransaction();
        $posts->save($post);
        $connection->reset();
        $keyInBetween = $post->id;

        $posts->save($post);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'Abandoned']],
            );
    });

    it('restores entities before the afterRollback callbacks run', function (): void {
        rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Rolled back';
        $seen = 'not run';

        rollbackTestRolledBack($transaction, function () use ($transaction, $posts, $post, &$seen): void {
            $posts->save($post);
            $transaction->afterRollback(function () use ($post, &$seen): void {
                $seen = $post->id;
            });
        });

        expect($seen)->toBeNull();
    });

    it('restores entities when an afterRollback callback throws', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Rolled back';

        rollbackTestRolledBack($transaction, function () use ($transaction, $posts, $post): void {
            $posts->save($post);
            $transaction->afterRollback(function (): never {
                throw new RuntimeException('callback failed');
            });
        });
        $keyInBetween = $post->id;

        $posts->save($post);

        expect($keyInBetween)->toBeNull()
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => $post->id, 'title' => 'Rolled back']],
            );
    });

    it('inserts an entity that an afterRollback callback saves again', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Rolled back';
        $other = new Post();
        $other->title = 'Other';

        rollbackTestRolledBack($transaction, function () use ($transaction, $posts, $post, $other): void {
            $posts->save($post);
            $transaction->afterRollback(function () use ($posts, $post, $other): void {
                $posts->save($other);
                $posts->save($post);
            });
        });

        expect($other->id)->toBe(1)
            ->and($post->id)->toBe(2)
            ->and($connection->query('SELECT id, title FROM save_safety_posts ORDER BY id'))->toBe(
                [['id' => 1, 'title' => 'Other'], ['id' => 2, 'title' => 'Rolled back']],
            );
    });

    it('restores the other entities when a property cannot be reset', function (): void {
        $connection = rollbackTestTables($this->app);
        rollbackTestOwnTables($connection);
        $locked = $this->app->container->get(RollbackLockedRepository::class);
        $items = $this->app->container->get(RollbackItemRepository::class);
        $hooks = $this->app->container->get(RollbackHookedRepository::class);
        $posts = $this->app->container->get(PostRepository::class);

        $hooked = new RollbackHooked();
        $hooked->name = 'Hooked key';
        $first = new RollbackLocked();
        $first->title = 'Readonly created-at';
        $unset = new RollbackItem();
        $unset->name = 'Key unset by the app';
        $last = new Post();
        $last->title = 'Last';

        $connection->beginTransaction();
        $locked->save($first);
        $hooks->save($hooked);
        $items->save($unset);
        unset($unset->id);
        $posts->save($last);

        $failure = null;

        try {
            $connection->rollback();
        } catch (Throwable $caught) {
            $failure = $caught;
        }

        expect($failure)->toBeNull()
            ->and($first->id)->toBeNull()
            ->and($last->id)->toBeNull()
            ->and(isset($unset->id))->toBeFalse()
            ->and(isset($hooked->id))->toBeTrue();
    });

    it('leaves an entity alone when its transaction commits', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Committed';
        $transaction->transaction(fn () => $posts->save($post));
        $changesAfterCommit = $connection->query('SELECT total_changes() AS n');

        $posts->save($post);
        $changesAfterResave = $connection->query('SELECT total_changes() AS n');

        $other = new Post();
        $other->title = 'Other';
        rollbackTestRolledBack($transaction, fn () => $posts->save($other));

        expect($post->id)->toBe(1)
            ->and($changesAfterResave)->toBe($changesAfterCommit)
            ->and($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
                [['id' => 1, 'title' => 'Committed']],
            );
    });

    it('can collect an entity that was saved in an open transaction', function (): void {
        $connection = rollbackTestTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);

        $saveInTransaction = function () use ($posts): WeakReference {
            $post = new Post();
            $post->title = 'Collectable';
            $posts->save($post);

            return WeakReference::create($post);
        };

        $connection->beginTransaction();
        $open = $saveInTransaction();
        gc_collect_cycles();
        $collectedWhileOpen = $open->get() === null;
        $connection->commit();

        $connection->beginTransaction();
        $rolledBack = $saveInTransaction();
        $connection->rollback();
        gc_collect_cycles();

        $connection->beginTransaction();
        $committed = $saveInTransaction();
        $connection->commit();
        gc_collect_cycles();

        expect($collectedWhileOpen)->toBeTrue()
            ->and($rolledBack->get())->toBeNull()
            ->and($committed->get())->toBeNull();
    });
});
