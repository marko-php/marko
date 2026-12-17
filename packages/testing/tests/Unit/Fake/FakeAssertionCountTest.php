<?php

declare(strict_types=1);

use Marko\Broadcasting\Channel;
use Marko\Core\Event\Event;
use Marko\Http\HttpResponse;
use Marko\Mail\Message;
use Marko\Process\ProcessResult;
use Marko\Queue\Job;
use Marko\Queue\UniqueJobInterface;
use Marko\Queue\UniqueUntil;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeBroadcaster;
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfirmationPrompter;
use Marko\Testing\Fake\FakeEncryptor;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeFilesystem;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Fake\FakeHttpClient;
use Marko\Testing\Fake\FakeLockFactory;
use Marko\Testing\Fake\FakeLogger;
use Marko\Testing\Fake\FakeMailer;
use Marko\Testing\Fake\FakeNotificationSender;
use Marko\Testing\Fake\FakeProcessRunner;
use Marko\Testing\Fake\FakeQueue;
use Marko\Testing\Fake\FakeRateLimiter;
use Marko\Testing\Fake\FakeSleeper;
use Marko\Testing\Fake\FakeUserPersister;
use Marko\Testing\Tests\Unit\Fake\NotificationFixtures\FixtureNotifiable;
use Marko\Testing\Tests\Unit\Fake\NotificationFixtures\FixtureOrderShipped;
use PHPUnit\Framework\Assert;
use Time\Duration;

class CountedEvent extends Event {}

class CountedJob extends Job
{
    public function handle(): void {}
}

class CountedUniqueJob extends Job implements UniqueJobInterface
{
    public function handle(): void {}

    public function uniqueId(): string
    {
        return '42';
    }

    public function uniqueFor(): Duration
    {
        return Duration::fromSeconds(60);
    }

    public function uniqueUntil(): UniqueUntil
    {
        return UniqueUntil::Processed;
    }
}

/**
 * One case per public assert method of the fakes. Each case prepares a fake and
 * returns a closure that makes a passing call.
 *
 * @return array<string, array{Closure(): Closure}>
 */
function fakeAssertionCountCases(): array
{
    return [
        'FakeEventDispatcher::assertDispatched' => [function (): Closure {
            $dispatcher = new FakeEventDispatcher();
            $dispatcher->dispatch(new CountedEvent());

            return fn () => $dispatcher->assertDispatched(CountedEvent::class);
        }],
        'FakeEventDispatcher::assertNotDispatched' => [function (): Closure {
            $dispatcher = new FakeEventDispatcher();

            return fn () => $dispatcher->assertNotDispatched(CountedEvent::class);
        }],
        'FakeEventDispatcher::assertDispatchedCount' => [function (): Closure {
            $dispatcher = new FakeEventDispatcher();
            $dispatcher->dispatch(new CountedEvent());

            return fn () => $dispatcher->assertDispatchedCount(CountedEvent::class, 1);
        }],
        'FakeLockFactory::assertAcquired' => [function (): Closure {
            $factory = new FakeLockFactory();
            $factory->create('report', Duration::fromSeconds(60))->acquire();

            return fn () => $factory->assertAcquired('report');
        }],
        'FakeLockFactory::assertNotAcquired' => [function (): Closure {
            $factory = new FakeLockFactory();

            return fn () => $factory->assertNotAcquired('report');
        }],
        'FakeLockFactory::assertReleased' => [function (): Closure {
            $factory = new FakeLockFactory();
            $lock = $factory->create('report', Duration::fromSeconds(60));
            $lock->acquire();
            $lock->release();

            return fn () => $factory->assertReleased('report');
        }],
        'FakeProcessRunner::assertRan' => [function (): Closure {
            $runner = new FakeProcessRunner();
            $runner->stub(['git'], new ProcessResult(stdout: 'clean'));
            $runner->run(['git', 'status']);

            return fn () => $runner->assertRan(['git', 'status']);
        }],
        'FakeProcessRunner::assertNotRan' => [function (): Closure {
            $runner = new FakeProcessRunner();

            return fn () => $runner->assertNotRan(['git', 'status']);
        }],
        'FakeProcessRunner::assertRanCount' => [function (): Closure {
            $runner = new FakeProcessRunner();
            $runner->stub(['git'], new ProcessResult(stdout: 'clean'));
            $runner->run(['git', 'status']);

            return fn () => $runner->assertRanCount(1);
        }],
        'FakeProcessRunner::assertNothingRan' => [
            fn (): Closure => new FakeProcessRunner()->assertNothingRan(...),
        ],
        'FakeNotificationSender::assertSentTo' => [function (): Closure {
            $sender = new FakeNotificationSender();
            $notifiable = new FixtureNotifiable(1);
            $sender->send($notifiable, new FixtureOrderShipped());

            return fn () => $sender->assertSentTo($notifiable, FixtureOrderShipped::class);
        }],
        'FakeNotificationSender::assertNotSentTo' => [function (): Closure {
            $sender = new FakeNotificationSender();

            return fn () => $sender->assertNotSentTo(new FixtureNotifiable(1), FixtureOrderShipped::class);
        }],
        'FakeNotificationSender::assertQueuedTo' => [function (): Closure {
            $sender = new FakeNotificationSender();
            $notifiable = new FixtureNotifiable(1);
            $sender->queue($notifiable, new FixtureOrderShipped());

            return fn () => $sender->assertQueuedTo($notifiable, FixtureOrderShipped::class);
        }],
        'FakeNotificationSender::assertNothingSent' => [
            fn (): Closure => new FakeNotificationSender()->assertNothingSent(...),
        ],
        'FakeNotificationSender::assertSentTimes' => [function (): Closure {
            $sender = new FakeNotificationSender();
            $sender->send(new FixtureNotifiable(1), new FixtureOrderShipped());

            return fn () => $sender->assertSentTimes(FixtureOrderShipped::class, 1);
        }],
        'FakeConfirmationPrompter::assertAsked' => [function (): Closure {
            $prompter = new FakeConfirmationPrompter([true]);
            $prompter->confirm('Continue?');

            return fn () => $prompter->assertAsked('Continue?');
        }],
        'FakeConfirmationPrompter::assertNothingAsked' => [
            fn (): Closure => new FakeConfirmationPrompter()->assertNothingAsked(...),
        ],
        'FakeCache::assertPut' => [function (): Closure {
            $cache = new FakeCache();
            $cache->set('key', 'value');

            return fn () => $cache->assertPut('key');
        }],
        'FakeCache::assertMissing' => [function (): Closure {
            $cache = new FakeCache();

            return fn () => $cache->assertMissing('key');
        }],
        'FakeHttpClient::assertSent' => [function (): Closure {
            $http = new FakeHttpClient();
            $http->stub('https://api.example.com/*', new HttpResponse(200, ''));
            $http->get('https://api.example.com/orders');

            return fn () => $http->assertSent();
        }],
        'FakeHttpClient::assertNotSent' => [function (): Closure {
            $http = new FakeHttpClient();

            return fn () => $http->assertNotSent(fn (): bool => true);
        }],
        'FakeHttpClient::assertSentCount' => [function (): Closure {
            $http = new FakeHttpClient();
            $http->stub('https://api.example.com/*', new HttpResponse(200, ''));
            $http->get('https://api.example.com/orders');

            return fn () => $http->assertSentCount(1);
        }],
        'FakeHttpClient::assertNothingSent' => [
            fn (): Closure => new FakeHttpClient()->assertNothingSent(...),
        ],
        'FakeBroadcaster::assertBroadcast' => [function (): Closure {
            $broadcaster = new FakeBroadcaster();
            $broadcaster->broadcast('orders', 'created', ['id' => 1]);

            return fn () => $broadcaster->assertBroadcast('orders', 'created');
        }],
        'FakeBroadcaster::assertNotBroadcast' => [function (): Closure {
            $broadcaster = new FakeBroadcaster();

            return fn () => $broadcaster->assertNotBroadcast(new Channel('orders'), 'created');
        }],
        'FakeBroadcaster::assertBroadcastCount' => [function (): Closure {
            $broadcaster = new FakeBroadcaster();
            $broadcaster->broadcast('orders', 'created', ['id' => 1]);

            return fn () => $broadcaster->assertBroadcastCount(1);
        }],
        'FakeBroadcaster::assertNothingBroadcast' => [
            fn (): Closure => new FakeBroadcaster()->assertNothingBroadcast(...),
        ],
        'FakeFilesystem::assertExists' => [function (): Closure {
            $disk = new FakeFilesystem(clock: new FakeClock(), public: false);
            $disk->write('a.txt', 'a');

            return fn () => $disk->assertExists('a.txt');
        }],
        'FakeFilesystem::assertMissing' => [function (): Closure {
            $disk = new FakeFilesystem(clock: new FakeClock(), public: false);

            return fn () => $disk->assertMissing('a.txt');
        }],
        'FakeFilesystem::assertContent' => [function (): Closure {
            $disk = new FakeFilesystem(clock: new FakeClock(), public: false);
            $disk->write('a.txt', 'a');

            return fn () => $disk->assertContent('a.txt', 'a');
        }],
        'FakeFilesystem::assertDirectoryEmpty' => [function (): Closure {
            $disk = new FakeFilesystem(clock: new FakeClock(), public: false);
            $disk->makeDirectory('empty');

            return fn () => $disk->assertDirectoryEmpty('empty');
        }],
        'FakeFilesystem::assertNoPendingUploads' => [
            fn (): Closure => new FakeFilesystem(clock: new FakeClock(), public: false)->assertNoPendingUploads(...),
        ],
        'FakeFilesystem::assertWrittenCount' => [function (): Closure {
            $disk = new FakeFilesystem(clock: new FakeClock(), public: false);
            $disk->write('a.txt', 'a');

            return fn () => $disk->assertWrittenCount(1);
        }],
        'FakeGuard::assertAuthenticated' => [function (): Closure {
            $guard = new FakeGuard();
            $guard->login(new FakeAuthenticatable());

            return fn () => $guard->assertAuthenticated();
        }],
        'FakeGuard::assertGuest' => [
            fn (): Closure => new FakeGuard()->assertGuest(...),
        ],
        'FakeGuard::assertAttempted' => [function (): Closure {
            $guard = new FakeGuard();
            $guard->attempt(['email' => 'a@example.com']);

            return fn () => $guard->assertAttempted();
        }],
        'FakeGuard::assertNotAttempted' => [
            fn (): Closure => new FakeGuard()->assertNotAttempted(...),
        ],
        'FakeGuard::assertLoggedOut' => [function (): Closure {
            $guard = new FakeGuard();
            $guard->logout();

            return fn () => $guard->assertLoggedOut();
        }],
        'FakeSleeper::assertSlept' => [function (): Closure {
            $sleeper = new FakeSleeper();
            $sleeper->sleep(100);

            return fn () => $sleeper->assertSlept(100);
        }],
        'FakeSleeper::assertNotSlept' => [
            fn (): Closure => new FakeSleeper()->assertNotSlept(...),
        ],
        'FakeQueue::assertPushed' => [function (): Closure {
            $queue = new FakeQueue();
            $queue->push(new CountedJob());

            return fn () => $queue->assertPushed(CountedJob::class);
        }],
        'FakeQueue::assertPushedOnce' => [function (): Closure {
            $queue = FakeQueue::withLockFactory(new FakeLockFactory());
            $queue->push(new CountedUniqueJob());

            return fn () => $queue->assertPushedOnce(CountedUniqueJob::class);
        }],
        'FakeQueue::assertSkipped' => [function (): Closure {
            $queue = FakeQueue::withLockFactory(new FakeLockFactory());
            $queue->push(new CountedUniqueJob());
            $queue->push(new CountedUniqueJob());

            return fn () => $queue->assertSkipped(CountedUniqueJob::class);
        }],
        'FakeQueue::assertNotPushed' => [function (): Closure {
            $queue = new FakeQueue();

            return fn () => $queue->assertNotPushed(CountedJob::class);
        }],
        'FakeQueue::assertPushedCount' => [function (): Closure {
            $queue = new FakeQueue();
            $queue->push(new CountedJob());

            return fn () => $queue->assertPushedCount(1);
        }],
        'FakeQueue::assertNothingPushed' => [
            fn (): Closure => new FakeQueue()->assertNothingPushed(...),
        ],
        'FakeClock::assertNowIs' => [function (): Closure {
            $clock = new FakeClock('2026-10-31 12:00:00');

            return fn () => $clock->assertNowIs('2026-10-31 12:00:00');
        }],
        'FakeUserPersister::assertPersisted' => [function (): Closure {
            $persister = new FakeUserPersister();
            $user = new FakeAuthenticatable();
            $persister->persist($user);

            return fn () => $persister->assertPersisted($user);
        }],
        'FakeUserPersister::assertNothingPersisted' => [
            fn (): Closure => new FakeUserPersister()->assertNothingPersisted(...),
        ],
        'FakeEncryptor::assertEncrypted' => [function (): Closure {
            $encryptor = new FakeEncryptor();
            $encryptor->encrypt('secret');

            return fn () => $encryptor->assertEncrypted();
        }],
        'FakeEncryptor::assertDecrypted' => [function (): Closure {
            $encryptor = new FakeEncryptor();
            $encryptor->decrypt($encryptor->encrypt('secret'));

            return fn () => $encryptor->assertDecrypted();
        }],
        'FakeEncryptor::assertNothingEncrypted' => [
            fn (): Closure => new FakeEncryptor()->assertNothingEncrypted(...),
        ],
        'FakeEncryptor::assertNothingDecrypted' => [
            fn (): Closure => new FakeEncryptor()->assertNothingDecrypted(...),
        ],
        'FakeMailer::assertSent' => [function (): Closure {
            $mailer = new FakeMailer();
            $mailer->send(Message::create()->to('test@example.com')->subject('Hello'));

            return fn () => $mailer->assertSent();
        }],
        'FakeMailer::assertNothingSent' => [
            fn (): Closure => new FakeMailer()->assertNothingSent(...),
        ],
        'FakeMailer::assertSentCount' => [function (): Closure {
            $mailer = new FakeMailer();
            $mailer->send(Message::create()->to('test@example.com')->subject('Hello'));

            return fn () => $mailer->assertSentCount(1);
        }],
        'FakeLogger::assertLogged' => [function (): Closure {
            $logger = new FakeLogger();
            $logger->info('Order shipped');

            return fn () => $logger->assertLogged('Order shipped');
        }],
        'FakeLogger::assertNothingLogged' => [
            fn (): Closure => new FakeLogger()->assertNothingLogged(...),
        ],
        'FakeRateLimiter::assertAttempted' => [function (): Closure {
            $limiter = new FakeRateLimiter();
            $limiter->attempt('login', 5, Duration::fromMinutes(1));

            return fn () => $limiter->assertAttempted('login');
        }],
        'FakeRateLimiter::assertNotAttempted' => [function (): Closure {
            $limiter = new FakeRateLimiter();

            return fn () => $limiter->assertNotAttempted('login');
        }],
    ];
}

it('counts a passed fake assertion with PHPUnit', function (Closure $prepare): void {
    $assertion = $prepare();
    $before = Assert::getCount();

    $assertion();

    $after = Assert::getCount();

    expect($after)->toBeGreaterThan($before);
})->with(fakeAssertionCountCases());

it('has a count case for every fake assertion', function (): void {
    $assertions = [];

    foreach (glob(dirname(__DIR__, 3) . '/src/Fake/*.php') as $file) {
        $class = new ReflectionClass('Marko\\Testing\\Fake\\' . basename($file, '.php'));

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                $method->class === $class->name
                && str_starts_with($method->name, 'assert')
            ) {
                $assertions[] = $class->getShortName() . '::' . $method->name;
            }
        }
    }

    $missing = array_values(array_diff($assertions, array_keys(fakeAssertionCountCases())));

    Assert::assertSame([], $missing, 'Add a case to fakeAssertionCountCases() for: ' . implode(', ', $missing));
});
