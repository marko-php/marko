<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Scheduler\Exceptions\SchedulerException;
use Marko\Scheduler\Mutex\FileTaskMutex;
use Marko\Scheduler\Mutex\TaskMutexInterface;
use Marko\Scheduler\ScheduledTask;
use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;
use Time\Duration;

beforeEach(function (): void {
    $this->basePath = sys_get_temp_dir() . '/marko-scheduler-mutex-' . bin2hex(random_bytes(6));
    $this->directory = $this->basePath . '/storage/framework';
    $this->clock = new FakeClock('@1700000000');
    $this->task = new ScheduledTask(fn (): null => null)
        ->everyMinute()
        ->description('Import feed')
        ->withoutOverlapping();
});

afterEach(function (): void {
    if (is_dir($this->basePath)) {
        exec('rm -rf ' . escapeshellarg($this->basePath));
    }
});

it('implements TaskMutexInterface', function (): void {
    expect(new FileTaskMutex($this->directory, $this->clock))->toBeInstanceOf(TaskMutexInterface::class);
});

it('acquires the mutex when no other holder exists', function (): void {
    $mutex = new FileTaskMutex($this->directory, $this->clock);

    expect($mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60)))->toBeTrue();
});

it('refuses to acquire a mutex held by another holder', function (): void {
    $holder = new FileTaskMutex($this->directory, $this->clock);
    $contender = new FileTaskMutex($this->directory, $this->clock);

    $holder->acquire($this->task->mutexName(), Duration::fromSeconds(60));

    expect($contender->acquire($this->task->mutexName(), Duration::fromSeconds(60)))->toBeFalse();
});

it('refuses to acquire the mutex twice through the same instance', function (): void {
    $mutex = new FileTaskMutex($this->directory, $this->clock);

    $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60));

    expect($mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60)))->toBeFalse();
});

it('lets another run take a file mutex once its Duration has passed', function (): void {
    $holder = new FileTaskMutex($this->directory, $this->clock);
    $contender = new FileTaskMutex($this->directory, $this->clock);
    $third = new FileTaskMutex($this->directory, $this->clock);

    $holder->acquire($this->task->mutexName(), Duration::fromSeconds(60));
    $this->clock->travel('+59 seconds');
    $beforeExpiry = $contender->acquire($this->task->mutexName(), Duration::fromSeconds(60));
    $this->clock->travel('+2 seconds');
    $afterExpiry = $contender->acquire($this->task->mutexName(), Duration::fromSeconds(60));

    expect($beforeExpiry)->toBeFalse()
        ->and($afterExpiry)->toBeTrue()
        ->and($third->acquire($this->task->mutexName(), Duration::fromSeconds(60)))->toBeFalse();
});

it('writes a file mutex that expires the given Duration from now', function (): void {
    $mutex = new FileTaskMutex($this->directory, $this->clock);

    $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(90));

    expect(file_get_contents($this->directory . '/' . $this->task->mutexName()))->toBe('1700000090');
});

it('treats a held mutex as stale once the injected clock passes its expiry', function (): void {
    $holder = new FileTaskMutex($this->directory, $this->clock);
    $observer = new FileTaskMutex($this->directory, $this->clock);

    $holder->acquire($this->task->mutexName(), Duration::fromSeconds(60));
    $this->clock->travel('+59 seconds');
    $beforeExpiry = $observer->exists($this->task->mutexName());
    $this->clock->travel('+1 second');
    $atExpiry = $observer->exists($this->task->mutexName());

    expect($beforeExpiry)->toBeTrue()
        ->and($atExpiry)->toBeFalse();
});

it('allows acquiring again after release', function (): void {
    $holder = new FileTaskMutex($this->directory, $this->clock);
    $contender = new FileTaskMutex($this->directory, $this->clock);

    $holder->acquire($this->task->mutexName(), Duration::fromSeconds(60));
    $holder->release($this->task->mutexName());

    expect($contender->acquire($this->task->mutexName(), Duration::fromSeconds(60)))->toBeTrue();
});

it('reports whether the mutex exists', function (): void {
    $holder = new FileTaskMutex($this->directory, $this->clock);
    $observer = new FileTaskMutex($this->directory, $this->clock);

    $beforeAcquire = $observer->exists($this->task->mutexName());
    $holder->acquire($this->task->mutexName(), Duration::fromSeconds(60));
    $whileHeld = $observer->exists($this->task->mutexName());
    $this->clock->travel('+61 seconds');
    $afterExpiry = $observer->exists($this->task->mutexName());
    $holder->release($this->task->mutexName());
    $afterRelease = $observer->exists($this->task->mutexName());

    expect($beforeAcquire)->toBeFalse()
        ->and($whileHeld)->toBeTrue()
        ->and($afterExpiry)->toBeFalse()
        ->and($afterRelease)->toBeFalse();
});

it('creates the mutex directory when missing', function (): void {
    $mutex = new FileTaskMutex($this->directory, $this->clock);

    $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60));

    expect(is_file($this->directory . '/' . $this->task->mutexName()))->toBeTrue();
});

it('binds TaskMutexInterface to FileTaskMutex under storage/framework in module.php', function (): void {
    $container = new Container();
    $container->instance(ProjectPaths::class, new ProjectPaths($this->basePath));
    $container->instance(ClockInterface::class, $this->clock);
    new BindingRegistry($container)->registerModule(new ManifestParser()->parse(dirname(__DIR__, 3)));

    $mutex = $container->get(TaskMutexInterface::class);
    $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60));

    expect($mutex)->toBeInstanceOf(FileTaskMutex::class)
        ->and(is_file($this->basePath . '/storage/framework/' . $this->task->mutexName()))->toBeTrue();
});

it(
    'throws SchedulerException with the StreamException as previous when the mutex directory cannot be created',
    function (): void {
        mkdir($this->basePath, 0755, true);
        file_put_contents($this->basePath . '/blocker', 'x');
        $mutex = new FileTaskMutex($this->basePath . '/blocker/mutex', $this->clock);

        try {
            $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60));
            $this->fail('Expected SchedulerException');
        } catch (SchedulerException $exception) {
            expect($exception->getMessage())->toContain('could not be created')
                ->and($exception->getContext())->toContain('Not a directory')
                ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class);
        }
    },
);

it(
    'throws SchedulerException naming the reason with the StreamException as previous and no PHP error when the mutex file cannot be opened',
    function (): void {
        mkdir($this->directory . '/' . $this->task->mutexName(), 0755, true);
        $mutex = new FileTaskMutex($this->directory, $this->clock);
        $errors = [];
        set_error_handler(function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $mutex->acquire($this->task->mutexName(), Duration::fromSeconds(60));
            $this->fail('Expected SchedulerException');
        } catch (SchedulerException $exception) {
            expect($exception->getMessage())->toContain('could not be opened')
                ->and($exception->getContext())->toContain('directory')
                ->and($exception->getPrevious())->toBeInstanceOf(StreamException::class)
                ->and($errors)->toBeEmpty();
        } finally {
            restore_error_handler();
        }
    },
);

it('rounds a sub-second file mutex expiry up to one second', function (): void {
    $mutex = new FileTaskMutex($this->directory, $this->clock);

    $mutex->acquire($this->task->mutexName(), Duration::fromMilliseconds(500));

    expect(file_get_contents($this->directory . '/' . $this->task->mutexName()))->toBe('1700000001');
});

it('still honours a file mutex written before the upgrade', function (): void {
    $name = $this->task->mutexName();
    mkdir($this->directory, 0755, true);
    $handle = fopen($this->directory . '/' . $name, 'c+');
    flock($handle, LOCK_EX);
    fwrite($handle, '1700000060');
    fflush($handle);
    $contender = new FileTaskMutex($this->directory, $this->clock);

    $this->clock->travel('+59 seconds');
    $beforeExpiry = $contender->acquire($name, Duration::fromSeconds(60));
    $this->clock->travel('+1 second');
    $atExpiry = $contender->acquire($name, Duration::fromSeconds(60));
    fclose($handle);

    expect($beforeExpiry)->toBeFalse()
        ->and($atExpiry)->toBeTrue();
});
