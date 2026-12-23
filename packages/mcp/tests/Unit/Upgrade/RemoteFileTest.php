<?php

declare(strict_types=1);

use Marko\Core\Support\ErrorCapture;
use Marko\Mcp\Exceptions\UpgradeException;
use Marko\Mcp\Upgrade\RemoteFile;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;

/**
 * One local PHP server for this file: "start" runs it, "url" and "requests" ask about it, "stop" removes it.
 *
 * @return string the base address on "start" and "url", the requested paths, one per line, on "requests"
 */
function remoteFileServer(
    string $action,
): string {
    static $process, $url, $directory;

    if ($action === 'url') {
        return $url;
    }

    if ($action === 'requests') {
        return (string) file_get_contents("$directory/requests.log");
    }

    if ($action === 'stop') {
        proc_terminate($process);
        proc_close($process);
        unlink("$directory/requests.log");
        unlink("$directory/server.log");
        rmdir($directory);

        return '';
    }

    $directory = sys_get_temp_dir() . '/marko-remote-file-' . bin2hex(random_bytes(8));
    mkdir($directory);
    touch("$directory/requests.log");

    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
    fclose($probe);

    $environment = array_filter(
        getenv(),
        fn (string $name): bool => !str_starts_with($name, 'PEST_PARALLEL')
            && !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true),
        ARRAY_FILTER_USE_KEY,
    );
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__DIR__, 2) . '/Fixtures/remote-file-router.php'],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', "$directory/server.log", 'w'],
            2 => ['file', "$directory/server.log", 'w'],
        ],
        $pipes,
        $directory,
        [...$environment, 'REMOTE_FILE_REQUEST_LOG' => "$directory/requests.log"],
    );

    try {
        $deadline = microtime(true) + 10;

        while (
            ($connection = ErrorCapture::run($refusal, fn (): mixed => stream_socket_client("tcp://127.0.0.1:$port")))
            === false
        ) {
            Assert::assertLessThan(
                $deadline,
                microtime(true),
                $refusal . "\n" . file_get_contents("$directory/server.log"),
            );
            usleep(20000);
        }

        fclose($connection);
    } catch (AssertionFailedError $e) {
        // A server that never answered is not left behind
        remoteFileServer('stop');

        throw $e;
    }

    return $url = "http://127.0.0.1:$port";
}

/**
 * Downloads from the local server, which has no https.
 */
function remoteFileFetch(
    string $path,
): string {
    $remoteFile = new class () extends RemoteFile
    {
        public function fetch(
            string $url,
        ): string {
            return parent::fetch($url);
        }
    };

    return $remoteFile->fetch(remoteFileServer('url') . $path);
}

beforeAll(fn (): string => remoteFileServer('start'));

afterAll(fn (): string => remoteFileServer('stop'));

describe('RemoteFile', function (): void {
    it('refuses an address that is not https', function (string $url): void {
        $remoteFile = new class () extends RemoteFile
        {
            public int $fetches = 0;

            protected function fetch(
                string $url,
            ): string {
                $this->fetches++;

                return '';
            }
        };

        expect(fn (): string => $remoteFile->get($url))
            ->toThrow(UpgradeException::class, "Refusing to download $url: the address is not https")
            ->and($remoteFile->fetches)->toBe(0);
    })->with(['http://example.com/a', 'ftp://example.com/a', 'file:///etc/hosts', '/etc/hosts']);

    it('returns the body of a successful answer', function (): void {
        expect(remoteFileFetch('/guide'))->toBe("# Upgrading\n")
            // Nothing about the app is sent
            ->and(remoteFileFetch('/user-agent'))->toBe('marko-mcp');
    });

    it('refuses a status other than 200', function (string $path, int $status): void {
        expect(fn (): string => remoteFileFetch($path))->toThrow(
            UpgradeException::class,
            'Cannot download ' . remoteFileServer('url') . "$path: the server answered with status $status",
        );
    })->with([['/missing', 404], ['/broken', 500], ['/no-content', 204]]);

    it('marks a missing file with the status as the code of the exception', function (): void {
        expect(fn (): string => remoteFileFetch('/missing'))->toThrow(
            function (UpgradeException $e): void {
                expect($e->getCode())->toBe(404);
            },
        );
    });

    it('does not follow a redirect', function (): void {
        expect(fn (): string => remoteFileFetch('/moved'))
            ->toThrow(UpgradeException::class, 'the server answered with status 302')
            ->and(remoteFileServer('requests'))->toContain("/moved\n")
            ->not->toContain('/target');
    });

    it('refuses a file over the size limit', function (): void {
        $limit = 2 * 1024 * 1024;

        expect(strlen(remoteFileFetch("/bytes/$limit")))->toBe($limit)
            ->and(fn (): string => remoteFileFetch('/bytes/' . ($limit + 1)))->toThrow(
                UpgradeException::class,
                'Cannot download ' . remoteFileServer('url') . '/bytes/' . ($limit + 1)
                    . ": the file is larger than $limit bytes",
            );
    });

    it('refuses a download that ends early', function (string $path): void {
        expect(fn (): string => remoteFileFetch($path))->toThrow(
            UpgradeException::class,
            'Cannot download ' . remoteFileServer('url') . "$path: the download ended after 3 of 100 bytes",
        );
    })->with(['/short', '/short-lower-case']);

    it('says what to do when a download fails', function (string $url, string $reason): void {
        $remoteFile = new class () extends RemoteFile
        {
            public function fetch(
                string $url,
            ): string {
                return parent::fetch($url);
            }
        };
        // None of these leaves the machine: a closed port, a host name too long to look up,
        // and a scheme without a wrapper, as https is without the openssl extension
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $closedPort = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $url = str_replace('{closed}', $closedPort, $url);

        expect(fn (): string => $remoteFile->fetch($url))->toThrow(
            function (UpgradeException $e) use ($url, $reason): void {
                expect($e->getMessage())->toStartWith("Cannot download $url: ")
                    ->and(substr_count($e->getMessage(), $reason))->toBe(1)
                    ->and($e->getSuggestion())->toContain('Check the connection')
                    ->toContain('openssl')
                    ->toContain('allow_url_fopen')
                    ->toContain('https://marko.build/docs/guides/upgrading/');
            },
        );
    })->with([
        'refused connection' => ['http://{closed}/guide', 'Connection refused'],
        'unknown host' => ['http://' . str_repeat('a', 300) . '/guide', 'getaddrinfo'],
        'no wrapper' => ['nowrapper://example/guide', 'Unable to find the wrapper'],
    ]);
});
