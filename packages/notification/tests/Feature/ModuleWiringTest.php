<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Feature;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;
use Marko\Notification\Channel\DatabaseChannel;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\Job\SendNotificationJob;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Notification\Tests\Fixtures\InMemoryClaimStore;
use Marko\Notification\Tests\Fixtures\OnceNotification;
use Marko\Queue\QueueInterface;
use Marko\Testing\Fake\FakeMailer;
use Marko\Testing\Fake\FakeNotificationSender;
use Marko\Testing\Fake\FakeQueue;
use RuntimeException;

const NOTIFICATION_WIRING_PROBE_MESSAGE = 'probe factory resolved';

const NOTIFICATION_WIRING_MAIL_PACKAGES = ['core', 'config', 'clock', 'log', 'log-file', 'mail', 'mail-log'];

const NOTIFICATION_WIRING_DATABASE_PACKAGES = ['core', 'config', 'clock', 'database', 'database-sqlite'];

/** Project files, by path relative to the project, that point the app at an in-memory SQLite database. */
const NOTIFICATION_WIRING_SQLITE_CONFIG = [
    'config/database.php' => "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
];

/**
 * Link packages into a temporary project's vendor/marko, the way a booted app sees them.
 *
 * @param array<string> $packages Package directory names, without notification
 */
function notificationWiringProject(
    array $packages,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-notification-wiring-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach ([...$packages, 'notification'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    return $base;
}

/**
 * Delete a project built by notificationWiringProject(). Symlinks are unlinked, never followed.
 */
function notificationWiringCleanup(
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
            notificationWiringCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Add an app module that binds the interface to a factory throwing a RuntimeException.
 */
function notificationWiringThrowingBinding(
    string $base,
    string $interface,
): void {
    mkdir("$base/app/probe", 0755, true);

    file_put_contents(
        "$base/app/probe/composer.json",
        '{"name":"app/probe","type":"marko-module","extra":{"marko":{"module":true}}}',
    );
    file_put_contents(
        "$base/app/probe/module.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['bindings' => ["
        . "\\$interface::class => function (): never { "
        . "throw new RuntimeException('" . NOTIFICATION_WIRING_PROBE_MESSAGE . "'); },"
        . "]];\n",
    );
}

/**
 * Boot a project that links the given packages and store the project and application on the test.
 *
 * @param array<string> $packages
 * @param ?string $throwingInterface An interface the app binds to a factory that throws when resolved
 * @param array<string, string> $files Contents of project files, by path relative to the project
 */
function notificationWiringBoot(
    object $test,
    array $packages,
    ?string $throwingInterface = null,
    array $files = [],
): Application {
    $test->base = notificationWiringProject($packages);

    foreach ($files as $path => $contents) {
        $directory = dirname($test->base . '/' . $path);

        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($test->base . '/' . $path, $contents);
    }

    if ($throwingInterface !== null) {
        notificationWiringThrowingBinding($test->base, $throwingInterface);
    }

    $test->app = Application::boot($test->base);

    return $test->app;
}

readonly class NotificationWiringNotifiable implements NotifiableInterface
{
    public function __construct(
        private int $id = 7,
    ) {}

    public function routeNotificationFor(
        string $channel,
    ): string {
        return 'alice@example.com';
    }

    public function getNotifiableId(): int
    {
        return $this->id;
    }

    public function getNotifiableType(): string
    {
        return 'user';
    }
}

readonly class NotificationWiringNotification implements NotificationInterface
{
    /**
     * @param array<string> $channels
     */
    public function __construct(
        private array $channels,
    ) {}

    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return $this->channels;
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return Message::create()->from('noreply@example.com')->subject('Welcome');
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return ['greeting' => 'hello'];
    }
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

    // marko/mail-log refuses to boot in production.
    $_ENV['MARKO_ENV'] = 'development';
    putenv('MARKO_ENV=development');
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->base !== null) {
        notificationWiringCleanup($this->base);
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

it('registers the mail channel on the manager the sender uses', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);

    expect($app->container->get(NotificationManager::class)->getRegisteredChannels())->toBe(['mail']);
});

it('adds no notification section to the config of a booted app', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);

    expect($app->container->get(ConfigRepositoryInterface::class)->has('notification'))->toBeFalse();
});

it('builds the sender when no queue driver is installed', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);

    expect($app->container->get(NotificationSenderInterface::class))->toBeInstanceOf(NotificationSender::class);
});

it('does not resolve MailerInterface while booting', function (): void {
    $app = notificationWiringBoot(
        $this,
        ['core', 'config', 'clock', 'mail'],
        MailerInterface::class,
    );
    $sender = $app->container->get(NotificationSenderInterface::class);

    expect($app->container->get(NotificationManager::class)->getRegisteredChannels())->toBe(['mail'])
        ->and(fn () => $sender->send(new NotificationWiringNotifiable(), new NotificationWiringNotification(['mail'])))
        ->toThrow(RuntimeException::class, NOTIFICATION_WIRING_PROBE_MESSAGE);
});

it('does not resolve ConnectionInterface while booting', function (): void {
    $app = notificationWiringBoot(
        $this,
        ['core', 'config', 'clock'],
        ConnectionInterface::class,
    );

    expect($app->container->get(NotificationManager::class)->getRegisteredChannels())->toBe(['database']);
});

it('registers the database channel on the manager the sender uses', function (): void {
    $app = notificationWiringBoot(
        $this,
        NOTIFICATION_WIRING_DATABASE_PACKAGES,
        files: NOTIFICATION_WIRING_SQLITE_CONFIG,
    );
    $manager = $app->container->get(NotificationManager::class);

    expect($manager->getRegisteredChannels())->toBe(['database'])
        ->and($manager->channel('database'))->toBeInstanceOf(DatabaseChannel::class);
});

it('sends a mail notification through the container-built sender', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);
    $mailer = new FakeMailer();
    $app->container->instance(MailerInterface::class, $mailer);

    $app->container->get(NotificationSenderInterface::class)->send(
        new NotificationWiringNotifiable(),
        new NotificationWiringNotification(['mail']),
    );

    expect($mailer->sent)->toHaveCount(1)
        ->and($mailer->sent[0]->to[0]->email)->toBe('alice@example.com');
});

it('gives the sender the claim store that is bound', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);
    $mailer = new FakeMailer();
    $app->container->instance(MailerInterface::class, $mailer);
    $app->container->instance(NotificationClaimStoreInterface::class, new InMemoryClaimStore());
    $sender = $app->container->get(NotificationSenderInterface::class);
    $notification = new OnceNotification('order-shipped:42', ['mail']);

    $sender->send(new NotificationWiringNotifiable(), $notification);
    $sender->send(new NotificationWiringNotifiable(), $notification);

    expect($mailer->sent)->toHaveCount(1);
});

it('throws for a once notification in a booted app without a claim store', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);
    $mailer = new FakeMailer();
    $app->container->instance(MailerInterface::class, $mailer);
    $sender = $app->container->get(NotificationSenderInterface::class);

    expect(fn () => $sender->send(
        new NotificationWiringNotifiable(),
        new OnceNotification('order-shipped:42', ['mail']),
    ))
        ->toThrow(NotificationException::class, NotificationClaimStoreInterface::class)
        ->and($mailer->sent)->toBeEmpty();
});

it('stores a database notification through the container-built sender', function (): void {
    $app = notificationWiringBoot(
        $this,
        NOTIFICATION_WIRING_DATABASE_PACKAGES,
        files: NOTIFICATION_WIRING_SQLITE_CONFIG,
    );
    $connection = $app->container->get(ConnectionInterface::class);
    $connection->execute(
        'CREATE TABLE notifications (id TEXT PRIMARY KEY, type TEXT NOT NULL, '
        . 'notifiable_type TEXT NOT NULL, notifiable_id TEXT NOT NULL, data TEXT NOT NULL, '
        . 'read_at TEXT NULL, created_at TEXT NOT NULL)',
    );

    $app->container->get(NotificationSenderInterface::class)->send(
        new NotificationWiringNotifiable(),
        new NotificationWiringNotification(['database']),
    );

    $rows = $connection->query('SELECT type, notifiable_type, notifiable_id, data FROM notifications');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['type'])->toBe(NotificationWiringNotification::class)
        ->and($rows[0]['notifiable_type'])->toBe('user')
        ->and($rows[0]['notifiable_id'])->toBe('7')
        ->and(json_decode($rows[0]['data'], true))->toBe(['greeting' => 'hello']);
});

it('throws NotificationException from queue() when no queue driver is installed', function (): void {
    $app = notificationWiringBoot($this, NOTIFICATION_WIRING_MAIL_PACKAGES);
    $sender = $app->container->get(NotificationSenderInterface::class);

    expect(fn () => $sender->queue(new NotificationWiringNotifiable(), new NotificationWiringNotification(['mail'])))
        ->toThrow(NotificationException::class);
});

it('queues a SendNotificationJob when a queue driver is bound', function (): void {
    $app = notificationWiringBoot($this, [...NOTIFICATION_WIRING_MAIL_PACKAGES, 'encryption', 'queue']);
    $queue = new FakeQueue();
    $app->container->instance(QueueInterface::class, $queue);

    $app->container->get(NotificationSenderInterface::class)->queue(
        new NotificationWiringNotifiable(),
        new NotificationWiringNotification(['mail']),
    );

    $queue->assertPushed(SendNotificationJob::class);
    expect($queue->pushed)->toHaveCount(1);
});

it('queues one mail job per recipient and one database job without resolving the mailer', function (): void {
    $app = notificationWiringBoot(
        $this,
        [...NOTIFICATION_WIRING_DATABASE_PACKAGES, 'mail', 'log', 'log-file', 'encryption', 'queue'],
        MailerInterface::class,
        NOTIFICATION_WIRING_SQLITE_CONFIG,
    );
    $queue = new FakeQueue();
    $app->container->instance(QueueInterface::class, $queue);
    $first = new NotificationWiringNotifiable();
    $second = new NotificationWiringNotifiable(8);

    $app->container->get(NotificationSenderInterface::class)->queue(
        [$first, $second],
        new NotificationWiringNotification(['mail', 'database']),
    );
    $jobs = array_map(fn (array $entry): SendNotificationJob => $entry['job'], $queue->pushed);

    expect($jobs)->toHaveCount(3)
        ->and(array_map(fn (SendNotificationJob $job): ?string => $job->channel, $jobs))
        ->toBe(['mail', 'mail', 'database'])
        ->and($jobs[0]->notifiables)->toBe($first)
        ->and($jobs[1]->notifiables)->toBe($second)
        ->and($jobs[2]->notifiables)->toBe([$first, $second]);
});

it('applies a ChannelResolver Preference to the real sender and the container-built fake', function (): void {
    $namespace = 'ChannelPreference' . bin2hex(random_bytes(6));
    $app = notificationWiringBoot(
        $this,
        [...NOTIFICATION_WIRING_MAIL_PACKAGES, 'encryption', 'queue'],
        files: [
            'app/switches/composer.json' => json_encode([
                'name' => 'app/switches',
                'require' => ['marko/notification' => '*'],
                'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
            'app/switches/src/NoDatabaseChannelResolver.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace $namespace;

                use Marko\\Core\\Attributes\\Preference;
                use Marko\\Notification\\ChannelResolver;
                use Marko\\Notification\\Contracts\\NotificationInterface;

                #[Preference(replaces: ChannelResolver::class)]
                class NoDatabaseChannelResolver extends ChannelResolver
                {
                    public function resolve(
                        array \$notifiables,
                        NotificationInterface \$notification,
                    ): array {
                        \$channelRecipients = parent::resolve(\$notifiables, \$notification);
                        unset(\$channelRecipients['database']);

                        return \$channelRecipients;
                    }
                }
                PHP,
        ],
    );
    $mailer = new FakeMailer();
    $queue = new FakeQueue();
    $app->container->instance(MailerInterface::class, $mailer);
    $app->container->instance(QueueInterface::class, $queue);
    $sender = $app->container->get(NotificationSenderInterface::class);
    $notifiable = new NotificationWiringNotifiable();
    $notification = new NotificationWiringNotification(['mail', 'database']);

    $sender->queue($notifiable, $notification);
    $jobs = array_map(fn (array $entry): SendNotificationJob => $entry['job'], $queue->pushed);

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->channel)->toBe('mail');

    $sender->send($notifiable, $notification);
    $fake = $app->container->get(FakeNotificationSender::class);
    $fake->send($notifiable, $notification);

    expect($mailer->sent)->toHaveCount(1)
        ->and($fake->notifications[0]['channels'])->toBe(['mail']);
});
