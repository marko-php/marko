<?php

declare(strict_types=1);

use Marko\Amphp\Command\MessageHandlerInterface;
use Marko\Config\ConfigRepository;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\DevServer\Detection\PubSubDetector;
use Marko\PubSub\Message;
use Marko\PubSub\Redis\Driver\RedisSubscriber;
use Marko\PubSub\SubscriberInterface;

// ---------------------------------------------------------------------------
// Shared devserver test helpers (loaded via composer autoload-dev.files)
// ---------------------------------------------------------------------------

if (!function_exists('devserverWaitUntil')) {
    /**
     * The PubSubDetector of an app, resolved from a real container and a real config.
     *
     * The defaults are a complete app: a bound subscriber, a bound message handler and one channel. Each
     * argument leaves out exactly one of the three. Neither bound class is ever built.
     *
     * @param list<string>|null $channels The amphp.channels value, or null for an app with no amphp config at all
     */
    function devserverPubSubDetector(
        bool $subscriber = true,
        bool $handler = true,
        ?array $channels = ['orders'],
    ): PubSubDetector {
        $container = new Container();
        $config = new ConfigRepository(
            $channels === null
                ? []
                : ['amphp' => ['channels' => $channels]],
        );

        $container->instance(ContainerInterface::class, $container);
        $container->instance(ConfigRepositoryInterface::class, $config);

        if ($subscriber) {
            $container->bind(SubscriberInterface::class, RedisSubscriber::class);
        }

        if ($handler) {
            $container->bind(MessageHandlerInterface::class, DevserverPubSubMessageHandler::class);
        }

        return $container->get(PubSubDetector::class);
    }

    /**
     * The PubSubDetector of an app that has none of pub/sub: no driver, no handler and no amphp config.
     */
    function devserverEmptyPubSubDetector(): PubSubDetector
    {
        return devserverPubSubDetector(subscriber: false, handler: false, channels: null);
    }

    /**
     * Poll a condition until it holds or the deadline passes.
     *
     * Returns true as soon as the condition holds, false when the deadline passes first.
     * Tests assert on the result instead of sleeping a fixed time and hoping the OS was fast.
     */
    function devserverWaitUntil(
        callable $condition,
        float $timeoutSeconds = 5.0,
        int $intervalMicros = 10_000,
    ): bool {
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            if ($condition()) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep($intervalMicros);
        }
    }

    /**
     * Whether any process in the given process group is still alive.
     */
    function devserverProcessGroupAlive(
        int $pgid,
    ): bool {
        return @posix_kill(-$pgid, 0);
    }

    /**
     * Whether a process is gone, counting an unreaped zombie as gone.
     *
     * A process orphaned by stop() is re-parented to init and stays a zombie until init reaps it, and
     * posix_kill($pid, 0) succeeds on a zombie. Under load that makes an immediate "no longer exists"
     * assertion race the reaper, so a zombie is treated as dead.
     */
    function devserverProcessGone(
        int $pid,
    ): bool {
        if (!posix_kill($pid, 0)) {
            return true;
        }

        return str_starts_with(trim((string) shell_exec('ps -o stat= -p ' . $pid)), 'Z');
    }

    /**
     * A unique temp file path a test process can touch to signal it is ready.
     */
    function devserverMarkerPath(): string
    {
        return sys_get_temp_dir() . '/marko-devserver-ready-' . bin2hex(random_bytes(6));
    }

    /**
     * The PID a test process wrote to a marker file, or 0 while the file is missing or still empty.
     */
    function devserverMarkerPid(
        string $marker,
    ): int {
        clearstatcache(true, $marker);

        if (!is_file($marker)) {
            return 0;
        }

        return (int) file_get_contents($marker);
    }

    /**
     * Stop a detached process group and wait until it is gone, so no process outlives the test.
     */
    function devserverStopDetached(
        int $pid,
    ): void {
        @posix_kill(-$pid, SIGTERM);

        if (!devserverWaitUntil(fn (): bool => !devserverProcessGroupAlive($pid))) {
            @posix_kill(-$pid, SIGKILL);
            devserverWaitUntil(fn (): bool => !devserverProcessGroupAlive($pid));
        }
    }

    /**
     * Listen on an ephemeral port, so tests never collide under --parallel.
     *
     * @return array{0: resource, 1: int}
     */
    function devserverListen(
        string $address = '127.0.0.1',
    ): array {
        $server = stream_socket_server("tcp://$address:0", $errno, $errstr);

        if ($server === false) {
            throw new RuntimeException("Cannot listen on $address: $errstr");
        }

        $name = (string) stream_socket_get_name($server, false);

        return [$server, (int) substr($name, (int) strrpos($name, ':') + 1)];
    }

    /**
     * The first and last port of a parallel worker's slice of the 20000-29999 test range.
     *
     * The range sits below every ephemeral range (Linux starts at 32768, macOS and Windows at 49152), so the
     * kernel never hands one of these ports to another process implicitly. 100 slices of 100 ports each.
     *
     * @return array{0: int, 1: int}
     */
    function devserverPortSlice(
        string $token,
    ): array {
        $index = (ctype_digit($token) ? (int) $token : crc32($token)) % 100;
        $first = 20000 + $index * 100;

        return [$first, $first + 99];
    }

    /**
     * Whether a port can be bound right now, without a warning PHPUnit would report.
     */
    function devserverPortIsFree(
        string $address,
        int $port,
    ): bool {
        set_error_handler(static fn (): bool => true);

        try {
            $server = stream_socket_server("tcp://$address:$port");
        } finally {
            restore_error_handler();
        }

        if ($server === false) {
            return false;
        }

        fclose($server);

        return true;
    }

    /**
     * The first port in a slice that can be bound, starting at the cursor.
     *
     * @param string $address The address to probe, with IPv6 literals bracketed
     * @param int $cursor Where to start looking; moved past the returned port
     */
    function devserverFreePortIn(
        string $address,
        int $first,
        int $last,
        int &$cursor,
    ): int {
        $size = $last - $first + 1;

        for ($offset = 0; $offset < $size; $offset++) {
            $port = $first + ($cursor - $first + $offset) % $size;

            if (devserverPortIsFree($address, $port)) {
                $cursor = $port + 1;

                return $port;
            }
        }

        throw new RuntimeException("No free port in $first-$last on $address");
    }

    /**
     * A port from this worker's own slice that was free a moment ago.
     *
     * @param string $address The address to probe, with IPv6 literals bracketed
     */
    function devserverFreePort(
        string $address = '127.0.0.1',
    ): int {
        static $cursor = null;

        [$first, $last] = devserverPortSlice((string) (getenv('TEST_TOKEN') ?: getmypid()));
        // A random start keeps two concurrent runs (another worktree, `composer ci` next to
        // `composer test`), whose workers share tokens and so slices, from probing the same port
        $cursor ??= random_int($first, $last);

        return devserverFreePortIn($address, $first, $last, $cursor);
    }

    /**
     * The body of a GET request, or false while nothing answers (without a warning PHPUnit would report).
     */
    function devserverHttpGet(
        string $url,
    ): string|false {
        set_error_handler(static fn (): bool => true);

        try {
            return file_get_contents($url);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * A PID that belonged to a process which has exited and been reaped, so nothing is alive under it.
     */
    function devserverDeadPid(): int
    {
        $proc = proc_open([PHP_BINARY, '-r', 'exit(0);'], [], $pipes);
        $pid = proc_get_status($proc)['pid'];
        proc_close($proc);

        return $pid;
    }

    /**
     * Whether this machine can listen on the IPv6 loopback address.
     */
    function devserverHasIpv6Loopback(): bool
    {
        $server = @stream_socket_server('tcp://[::1]:0');

        if ($server === false) {
            return false;
        }

        fclose($server);

        return true;
    }
}

use Marko\DevServer\Process\PidFile;

/**
 * A message handler that does nothing, bound where a test needs the listener's handler to exist.
 */
class DevserverPubSubMessageHandler implements MessageHandlerInterface
{
    public function handle(
        Message $message,
    ): void {}
}

/**
 * A PidFile that never signals a real process.
 *
 * Every signal goes through the protected sendSignal() seam, which only records the call and answers from
 * the scripted state. Use it for any test that involves a pid <= 1 or a pid the test did not start itself.
 */
class RecordingPidFile extends PidFile
{
    /** @var array<int, array{0: int, 1: int}> Every sendSignal() call as [target, signal] */
    public array $signals = [];

    public function __construct(
        string $projectRoot,
        private readonly bool $processAlive = false,
        private readonly int|false $groupLeader = false,
        private readonly bool $groupAlive = false,
    ) {
        parent::__construct($projectRoot);
    }

    /**
     * The recorded calls that delivered a real signal (anything but the signal-0 existence probe).
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public function delivered(): array
    {
        return array_values(array_filter($this->signals, fn (array $call): bool => $call[1] !== 0));
    }

    protected function sendSignal(
        int $target,
        int $signal,
    ): bool {
        $this->signals[] = [$target, $signal];

        return $target > 0
            ? $this->processAlive
            : $this->groupAlive;
    }

    protected function processGroupOf(
        int $pid,
    ): int|false {
        return $this->groupLeader;
    }
}
