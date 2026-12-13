<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use App\SaveSafety\Entity\Comment;
use App\SaveSafety\Entity\Post;
use App\SaveSafety\Entity\Secret;
use App\SaveSafety\Entity\User;
use App\SaveSafety\Entity\UserBilling;
use App\SaveSafety\Entity\UserSettings;
use App\SaveSafety\Repository\CommentRepository;
use App\SaveSafety\Repository\MembershipRepository;
use App\SaveSafety\Repository\PostRepository;
use App\SaveSafety\Repository\SecretRepository;
use App\SaveSafety\Repository\UserRepository;
use DateTimeImmutable;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\BatchInsertException;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Testing\Fake\FakeEncryptor;
use RuntimeException;

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose app/ links to the
 * fixture app module, with an in-memory SQLite database, for booting a real application.
 */
function saveSafetyProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-save-safety-' . bin2hex(random_bytes(6));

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
 * Delete a project built by saveSafetyProject(). Symlinks are unlinked, never followed.
 */
function saveSafetyCleanup(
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
            saveSafetyCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Run a console command on the booted application and return its exit code and output.
 *
 * @param array<string> $arguments
 *
 * @return array{exitCode: int, output: string}
 */
function saveSafetyRun(
    Application $app,
    string $command,
    array $arguments = [],
): array {
    $stream = fopen('php://memory', 'r+');
    $exitCode = $app->commandRunner->run(
        $command,
        new Input(['marko', $command, ...$arguments]),
        new Output($stream),
    );

    rewind($stream);
    $output = (string) stream_get_contents($stream);
    fclose($stream);

    return ['exitCode' => $exitCode, 'output' => $output];
}

/**
 * Create the tables of the fixture app by hand, so that the companion columns accept NULL,
 * and insert one published post and one user that has only an email.
 */
function saveSafetyTables(
    Application $app,
): ConnectionInterface {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE save_safety_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(50) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'draft\')',
    );
    $connection->execute(
        'CREATE TABLE save_safety_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email VARCHAR(50) NOT NULL, plan VARCHAR(20), customer_id VARCHAR(20), theme VARCHAR(20))',
    );
    $connection->execute(
        'INSERT INTO save_safety_posts (title, status) VALUES (\'Original\', \'published\')',
    );
    $connection->execute(
        'INSERT INTO save_safety_users (email) VALUES (\'a@example.com\')',
    );

    return $connection;
}

/**
 * Create the comments table by hand, with a default for the creation time.
 */
function saveSafetyCommentsTable(
    Application $app,
): ConnectionInterface {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE save_safety_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, body VARCHAR(50) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)',
    );

    return $connection;
}

describe('Repository save safety', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = saveSafetyProject();
        $this->app = Application::boot($this->base);
        // The fixture app has an #[Encrypted] entity, and migrating parses every entity.
        $this->app->container->instance(EncryptorInterface::class, new FakeEncryptor());
    });

    afterEach(function (): void {
        $this->app->shutdown();
        saveSafetyCleanup($this->base);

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

    it('refuses a repository for an entity with two primary key columns', function (): void {
        $exception = null;

        try {
            $this->app->container->get(MembershipRepository::class);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain('groupId')->toContain('memberId')
            ->and($exception->getSuggestion())->toContain('query builder');
    });

    it('still builds the schema of an entity with two primary key columns', function (): void {
        $migration = saveSafetyRun($this->app, 'db:migrate', ['--generate']);

        $primaryKey = $this->app->container->get(IntrospectorInterface::class)->getPrimaryKey(
            'save_safety_memberships',
        );

        expect($migration['exitCode'])->toBe(0, $migration['output'])
            ->and($primaryKey)->toBe(['group_id', 'member_id']);
    });

    it('throws when an entity loaded without its primary key is saved', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->query()->select('title', 'status')->where('id', '=', 1)->firstEntity();
        $post->title = 'Changed';

        $exception = null;

        try {
            $repository->save($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        /** @var Post $full */
        $full = $repository->find(1);
        $copy = clone $full;
        $copy->id = null;
        $repository->save($copy);

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain('id')
            ->and($connection->query('SELECT title FROM save_safety_posts WHERE id = 1'))->toBe(
                [['title' => 'Original']],
            )
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 2]]);
    });

    it('saves a changed property that was not selected', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->query()->select('id')->where('id', '=', 1)->firstEntity();
        $post->title = 'Changed';
        $repository->save($post);

        expect($connection->query('SELECT title FROM save_safety_posts WHERE id = 1'))->toBe([['title' => 'Changed']]);
    });

    it('does not write an unselected property that was not changed', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->query()->select('id', 'title')->where('id', '=', 1)->firstEntity();
        $post->title = 'Changed';
        $repository->save($post);

        expect($connection->query('SELECT title, status FROM save_safety_posts WHERE id = 1'))
            ->toBe([['title' => 'Changed', 'status' => 'published']]);
    });

    it('saves a companion property that was NULL in the database', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(UserRepository::class);

        /** @var User $user */
        $user = $repository->find(1);

        /** @var UserSettings $settings */
        $settings = $user->companion(UserSettings::class);
        $settings->theme = 'dark';

        /** @var UserBilling $billing */
        $billing = $user->companion(UserBilling::class);
        $billing->plan = 'pro';

        $repository->save($user);

        expect($connection->query('SELECT theme, plan FROM save_safety_users WHERE id = 1'))
            ->toBe([['theme' => 'dark', 'plan' => 'pro']]);
    });

    it('saves a companion attached to an entity that was loaded', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(UserRepository::class);

        /** @var User $user */
        $user = $repository->find(1);
        $billing = new UserBilling();
        $billing->plan = 'pro';
        $user->attachCompanion($billing);
        $repository->save($user);

        $first = $connection->query('SELECT plan FROM save_safety_users WHERE id = 1');

        /** @var User $partial */
        $partial = $repository->query()->select('id', 'email')->where('id', '=', 1)->firstEntity();
        $noCompanions = $partial->companions();

        $other = new UserBilling();
        $other->plan = 'team';
        $partial->attachCompanion($other);
        $repository->save($partial);

        expect($first)->toBe([['plan' => 'pro']])
            ->and($noCompanions)->toBeEmpty()
            ->and($connection->query('SELECT plan FROM save_safety_users WHERE id = 1'))->toBe([['plan' => 'team']]);
    });

    it('writes nothing when a loaded entity with companions is unchanged', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(UserRepository::class);

        /** @var User $user */
        $user = $repository->find(1);
        $companions = $user->companions();
        $before = $connection->query('SELECT total_changes() AS n');

        $repository->save($user);

        expect($companions)->toHaveCount(2)
            ->and($connection->query('SELECT total_changes() AS n'))->toBe($before)
            ->and($connection->query('SELECT theme FROM save_safety_users WHERE id = 1'))->toBe([['theme' => null]]);
    });

    it('fails with the database error when the columns of an attached companion do not exist', function (): void {
        $connection = saveSafetyTables($this->app);
        $connection->execute('ALTER TABLE save_safety_users DROP COLUMN plan');
        $repository = $this->app->container->get(UserRepository::class);

        /** @var User $user */
        $user = $repository->find(1);
        $hadBilling = $user->companion(UserBilling::class);

        $billing = new UserBilling();
        $billing->plan = 'pro';
        $user->attachCompanion($billing);

        $exception = null;

        try {
            $repository->save($user);
        } catch (QueryException $caught) {
            $exception = $caught;
        }

        expect($hadBilling)->toBeNull()
            ->and($exception)->toBeInstanceOf(QueryException::class)
            ->and($exception->getMessage())->toContain('plan');
    });

    it('lets the database fill an unset property that has a column default', function (): void {
        saveSafetyCommentsTable($this->app);
        $repository = $this->app->container->get(CommentRepository::class);

        $comment = new Comment();
        $comment->body = 'Hello';
        $repository->save($comment);

        $stillUnset = isset($comment->createdAt);

        /** @var Comment $loaded */
        $loaded = $repository->find($comment->id);
        $fixed = new DateTimeImmutable('2020-01-02 03:04:05');
        $comment->createdAt = $fixed;
        $repository->save($comment);

        /** @var Comment $reloaded */
        $reloaded = $repository->find($comment->id);

        expect($stillUnset)->toBeFalse()
            ->and($loaded->createdAt)->toBeInstanceOf(DateTimeImmutable::class)
            ->and($reloaded->createdAt->format('Y-m-d H:i:s'))->toBe('2020-01-02 03:04:05');
    });

    it('fills an unset property with a default in insertBatch', function (): void {
        $connection = saveSafetyCommentsTable($this->app);
        $repository = $this->app->container->get(CommentRepository::class);

        $first = new Comment();
        $first->body = 'One';
        $second = new Comment();
        $second->body = 'Two';
        $repository->insertBatch([$first, $second]);

        $rows = $connection->query('SELECT id, created_at FROM save_safety_comments ORDER BY id');

        $withDate = new Comment();
        $withDate->body = 'Three';
        $withDate->createdAt = new DateTimeImmutable('2020-01-02 03:04:05');
        $withoutDate = new Comment();
        $withoutDate->body = 'Four';

        $exception = null;

        try {
            $repository->insertBatch([$withDate, $withoutDate]);
        } catch (BatchInsertException $caught) {
            $exception = $caught;
        }

        $count = $connection->query('SELECT COUNT(*) AS n FROM save_safety_comments');

        expect($rows)->toHaveCount(2)
            ->and($rows[0]['created_at'])->not->toBeNull()
            ->and($rows[1]['created_at'])->not->toBeNull()
            ->and($first->id)->toBe((int) $rows[0]['id'])
            ->and($second->id)->toBe((int) $rows[1]['id'])
            ->and($first->id)->not->toBe($second->id)
            ->and($exception)->toBeInstanceOf(BatchInsertException::class)
            ->and($exception->getMessage())->toContain('different column set')
            ->and($count)->toBe([['n' => 2]]);
    });

    it('names the entity and property when an unset property has no default', function (): void {
        $connection = saveSafetyCommentsTable($this->app);
        saveSafetyTables($this->app);
        $comments = $this->app->container->get(CommentRepository::class);
        $users = $this->app->container->get(UserRepository::class);

        $commentException = null;

        try {
            $comments->save(new Comment());
        } catch (EntityException $caught) {
            $commentException = $caught;
        }

        $user = new User();
        $user->email = 'b@example.com';
        $user->attachCompanion(new UserBilling());

        $companionException = null;

        try {
            $users->save($user);
        } catch (EntityException $caught) {
            $companionException = $caught;
        }

        expect($commentException)->toBeInstanceOf(EntityException::class)
            ->and($commentException->getMessage())->toContain(Comment::class)->toContain('body')
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_comments'))->toBe([['n' => 0]])
            ->and($companionException)->toBeInstanceOf(EntityException::class)
            ->and($companionException->getMessage())->toContain(UserBilling::class)->toContain('plan')
            ->and($companionException->getMessage())->not->toContain("entity '" . User::class . "'")
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_users'))->toBe([['n' => 1]]);
    });

    it('throws for an unset encrypted property whose column has a default', function (): void {
        $connection = $this->app->container->get(ConnectionInterface::class);
        $connection->execute(
            'CREATE TABLE save_safety_secrets (id INTEGER PRIMARY KEY AUTOINCREMENT, label VARCHAR(50) NOT NULL, value VARCHAR(255) NOT NULL DEFAULT \'unset\')',
        );
        $repository = $this->app->container->get(SecretRepository::class);

        $exception = null;

        try {
            $secret = new Secret();
            $secret->label = 'Note';
            $repository->save($secret);
        } catch (EntityException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityException::class)
            ->and($exception->getMessage())->toContain(Secret::class)->toContain('value')
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_secrets'))->toBe([['n' => 0]]);
    });

    it('throws when the primary key of a loaded entity was changed', function (): void {
        $connection = saveSafetyTables($this->app);
        $connection->execute('INSERT INTO save_safety_posts (title, status) VALUES (\'Second\', \'draft\')');
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->find(1);
        $post->id = 2;
        $post->title = 'Changed';

        $exception = null;

        try {
            $repository->save($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(Post::class)->toContain('id')
            ->and($connection->query('SELECT id, title FROM save_safety_posts ORDER BY id'))->toBe(
                [['id' => 1, 'title' => 'Original'], ['id' => 2, 'title' => 'Second']],
            );
    });

    it('throws when the row of a loaded entity was deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->find(1);
        $connection->execute('DELETE FROM save_safety_posts WHERE id = 1');
        $post->title = 'Changed';

        $exception = null;

        try {
            $repository->save($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->entityClass)->toBe(Post::class)
            ->and($exception->id)->toBe(1)
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 0]]);
    });

    it('throws when an entity with a made-up key is saved', function (): void {
        $connection = saveSafetyTables($this->app);
        $posts = $this->app->container->get(PostRepository::class);
        $users = $this->app->container->get(UserRepository::class);

        $post = new Post();
        $post->id = 999;
        $post->title = 'Made up';

        $postException = null;

        try {
            $posts->save($post);
        } catch (RepositoryException $caught) {
            $postException = $caught;
        }

        $user = new User();
        $user->id = 999;

        $userException = null;

        try {
            $users->save($user);
        } catch (RepositoryException $caught) {
            $userException = $caught;
        }

        expect($postException)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($postException->id)->toBe(999)
            ->and($userException)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($userException->entityClass)->toBe(User::class)
            ->and($userException->id)->toBe(999)
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 1]])
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_users'))->toBe([['n' => 1]]);
    });

    it('updates an existing row through an entity built by hand with its key', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        $post = new Post();
        $post->id = 1;
        $post->title = 'Built by hand';
        $repository->save($post);

        expect($connection->query('SELECT id, title FROM save_safety_posts'))->toBe(
            [['id' => 1, 'title' => 'Built by hand']],
        );
    });

    it('throws when only a companion changed and the row was deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(UserRepository::class);

        /** @var User $user */
        $user = $repository->find(1);

        /** @var UserSettings $settings */
        $settings = $user->companion(UserSettings::class);
        $settings->theme = 'dark';
        $connection->execute('DELETE FROM save_safety_users WHERE id = 1');

        $exception = null;

        try {
            $repository->save($user);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->entityClass)->toBe(User::class)
            ->and($exception->id)->toBe(1);
    });

    it('throws when an entity whose insert was rolled back is changed and saved again', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);
        $transaction = $this->app->container->get(TransactionInterface::class);

        $post = new Post();
        $post->title = 'Rolled back';

        try {
            $transaction->transaction(function () use ($repository, $post): void {
                $repository->save($post);

                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException) {
        }

        // The insert took the snapshot, so saving it unchanged runs no statement.
        $repository->save($post);
        $post->title = 'Changed after rollback';

        $exception = null;

        try {
            $repository->save($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(EntityRowMissingException::class)
            ->and($exception->entityClass)->toBe(Post::class)
            ->and($exception->id)->toBe($post->id)
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 1]]);
    });

    it('does not throw when a loaded entity without changes is saved after its row was deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->find(1);
        $connection->execute('DELETE FROM save_safety_posts WHERE id = 1');

        $repository->save($post);

        expect($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 0]]);
    });

    it('throws when an entity whose primary key was changed is deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $connection->execute('INSERT INTO save_safety_posts (title, status) VALUES (\'Second\', \'draft\')');
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->find(1);
        $post->id = 2;

        $exception = null;

        try {
            $repository->delete($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(Post::class)->toContain('id')
            ->and($connection->query('SELECT id, title FROM save_safety_posts ORDER BY id'))->toBe(
                [['id' => 1, 'title' => 'Original'], ['id' => 2, 'title' => 'Second']],
            );
    });

    it('throws when an entity loaded without its primary key is deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->query()->select('title', 'status')->where('id', '=', 1)->firstEntity();

        $exception = null;

        try {
            $repository->delete($post);
        } catch (RepositoryException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(RepositoryException::class)
            ->and($exception->getMessage())->toContain(Post::class)->toContain('id')
            ->and($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 1]]);
    });

    it('deletes an entity built by hand with its key', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        $post = new Post();
        $post->id = 1;
        $repository->delete($post);

        expect($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 0]]);
    });

    it('does not throw when an entity whose row is already gone is deleted', function (): void {
        $connection = saveSafetyTables($this->app);
        $repository = $this->app->container->get(PostRepository::class);

        /** @var Post $post */
        $post = $repository->find(1);
        $connection->execute('DELETE FROM save_safety_posts WHERE id = 1');

        $repository->delete($post);

        expect($connection->query('SELECT COUNT(*) AS n FROM save_safety_posts'))->toBe([['n' => 0]]);
    });
});
