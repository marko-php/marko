<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Sqlite\Sql\SqliteGenerator;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Contracts\OnceNotificationInterface;
use Marko\Notification\Database\Entity\DatabaseNotification;
use Marko\Notification\Database\Entity\NotificationClaim;
use Marko\Notification\Database\Tests\Fixtures\ClaimNotifiable;

/*
 * A real booted app with the real module.php of marko/notification and marko/notification-database, SQLite in
 * memory and both tables created from their entities.
 */

const ONCE_BOOT_PACKAGES = [
    'core',
    'config',
    'clock',
    'database',
    'database-sqlite',
    'notification',
    'notification-database',
    'pagination',
];

readonly class OnceBootNotification implements OnceNotificationInterface
{
    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['database'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): never {
        throw new LogicException('Not a mail notification');
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return ['order_id' => 42];
    }

    public function onceKey(
        NotifiableInterface $notifiable,
    ): string {
        return 'order-shipped:42';
    }
}

/**
 * Link the packages into a temporary project's vendor/marko, the way a booted app sees them.
 *
 * @param array<string, string> $files Contents of project files, by path relative to the project
 */
function onceBootProject(
    array $files,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-notification-once-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (ONCE_BOOT_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    foreach ($files as $path => $contents) {
        file_put_contents("$base/$path", $contents);
    }

    return $base;
}

/**
 * Delete a project built by onceBootProject(). Symlinks are unlinked, never followed.
 */
function onceBootCleanup(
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
            onceBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Boot the project and create the notifications and notification_claims tables from their entities.
 *
 * @param array<string, string> $extraFiles Contents of project files besides the database config
 */
function onceBootApp(
    object $test,
    array $extraFiles = [],
): ConnectionInterface {
    $test->base = onceBootProject([
        'config/database.php' => "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
        ...$extraFiles,
    ]);
    $test->app = Application::boot($test->base);

    $connection = $test->app->container->get(ConnectionInterface::class);
    $generator = new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC'));
    $tables = [];

    foreach ([DatabaseNotification::class, NotificationClaim::class] as $entity) {
        $table = new SchemaBuilder()->build(new EntityMetadataFactory()->parse($entity));
        $tables[$table->name] = $table;
    }

    foreach ($generator->generateUp(new SchemaDiff(tablesToCreate: $tables)) as $sql) {
        $connection->execute($sql);
    }

    return $connection;
}

beforeEach(function (): void {
    $this->base = null;
    $this->app = null;
    $this->savedEnv = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->base !== null) {
        onceBootCleanup($this->base);
    }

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

it('delivers a once notification once in a booted app', function (): void {
    $connection = onceBootApp($this);
    $sender = $this->app->container->get(NotificationSenderInterface::class);

    $sender->send(new ClaimNotifiable(), new OnceBootNotification());
    $sender->send(new ClaimNotifiable(), new OnceBootNotification());

    expect($connection->query('SELECT id FROM notifications'))->toHaveCount(1)
        ->and($connection->query('SELECT id FROM notification_claims'))->toHaveCount(1);
});

it('delivers a once notification once in a booted app that keeps claims forever', function (): void {
    $connection = onceBootApp($this, [
        'config/notification-database.php' => "<?php\n\nreturn ['claim_retention_days' => null];\n",
    ]);
    $sender = $this->app->container->get(NotificationSenderInterface::class);

    $sender->send(new ClaimNotifiable(), new OnceBootNotification());
    $connection->execute("UPDATE notification_claims SET claimed_at = '2000-01-01 00:00:00'");
    $sender->send(new ClaimNotifiable(), new OnceBootNotification());

    expect($connection->query('SELECT id FROM notifications'))->toHaveCount(1);
});
