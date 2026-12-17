<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Feature;

use DateTimeImmutable;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Exceptions\UploadStoredException;
use Marko\Filesystem\Local\Exceptions\UploadStateException;
use Marko\Filesystem\Local\SignedUrl\LocalSignedUrls;

use function Marko\Filesystem\Local\Tests\Support\isolateDiscoveryEnvironment;
use function Marko\Filesystem\Local\Tests\Support\restoreDiscoveryEnvironment;
use function Marko\Filesystem\Local\Tests\Support\runWithoutRouting;
use function Marko\Filesystem\Local\Tests\Support\temporaryUrlCleanup;
use function Marko\Filesystem\Local\Tests\Support\temporaryUrlProject;

use Marko\Filesystem\Values\UploadSession;
use Marko\Routing\Http\FileResponse;

use Marko\Routing\Signing\UrlSignerInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Http\TestClient;
use Psr\Clock\ClockInterface;
use Time\Duration;

require_once __DIR__ . '/../Support/ProjectHelpers.php';

/**
 * The disks of a project that lets browsers upload to the disk "private".
 *
 * @param array<string, mixed> $settings Merged over the settings of the disk
 * @return array<string, array<string, mixed>>
 */
function uploadDisks(
    array $settings = [],
): array {
    return ['private' => [
        'driver' => 'local',
        'path' => 'storage/private',
        'signed_urls' => true,
        'uploads_path' => 'storage/uploads',
        ...$settings,
    ]];
}

/**
 * The request of a case of "a part URL that was changed": the valid URL, edited the way the case names.
 *
 * @param array{url: string, other: string, download: string, session: UploadSession} $given
 * @return array{method: string, url: string, headers: array<string, string>, body: string}
 */
function changedPartRequest(
    string $case,
    array $given,
    UrlSignerInterface $urlSigner,
    FakeClock $clock,
): array {
    $query = [];
    $download = [];
    parse_str((string) parse_url($given['url'], PHP_URL_QUERY), $query);
    parse_str((string) parse_url($given['download'], PHP_URL_QUERY), $download);
    $proof = ['expires' => 0, 'signature' => 0];
    $withQuery = static function (array $changed, string $route = 'part'): string {
        return "https://localhost/_storage/$route?" . http_build_query($changed);
    };
    $body = '0123456789';
    $headers = [];

    $url = match ($case) {
        'other part' => $withQuery(['part' => '2'] + $query),
        'other upload' => $withQuery(['upload' => $given['other']] + $query),
        'other disk' => $withQuery(['disk' => 'archive'] + $query),
        'later expiry' => $withQuery(['expires' => (string) ((int) $query['expires'] + 3600)] + $query),
        'no expires' => $urlSigner->signedRoute(
            LocalSignedUrls::PART_ROUTE,
            ['disk' => 'private', 'upload' => $given['session']->id, 'part' => 1],
        ),
        'an added part array' => $given['url'] . '&part[]=2',
        'a second part' => $given['url'] . '&part=2',
        'a download signature on the part route' => $withQuery(
            array_intersect_key(
                $download,
                $proof,
            ) + ['disk' => 'private', 'upload' => $given['session']->id, 'part' => '1'],
        ),
        'a part signature on the file route' => $withQuery(['path' => 'docs/big.bin'] + $query, 'file'),
        'values in the body' => $withQuery(array_intersect_key($query, $proof)),
        'after the expiry' => (static function () use ($clock, $given): string {
            $clock->travel('+6 minutes');

            return $given['url'];
        })(),
    };

    if ($case === 'values in the body') {
        $body = 'disk=private&upload=' . $given['session']->id . '&part=1';
        $headers = ['Content-Type' => 'application/octet-stream'];
    }

    return [
        'method' => $case === 'a part signature on the file route' ? 'GET' : 'PUT',
        'url' => $url,
        'headers' => $headers,
        'body' => $body,
    ];
}

describe('local direct uploads', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = isolateDiscoveryEnvironment();
        $this->base = null;
        $this->otherBase = null;
    });

    afterEach(function (): void {
        foreach ([$this->base, $this->otherBase] as $base) {
            if ($base !== null) {
                temporaryUrlCleanup($base);
            }
        }

        restoreDiscoveryEnvironment($this->savedEnv);
    });

    it('stores a file that was uploaded in parts through signed URLs', function (): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 25, 10);
        $send = fn (int $part, string $bytes) => $client->call(
            'PUT',
            $uploads->partUrl($session, $part, Duration::fromMinutes(5)),
            body: $bytes,
        );

        $statuses = [
            $send(3, 'KLMNO')->status(),
            $send(2, 'xxxxxxxxxx')->status(),
            $send(1, '0123456789')->status(),
            $send(2, 'ABCDEFGHIJ')->status(),
        ];
        $info = $uploads->completeUpload($session);

        expect($statuses)->toBe([204, 204, 204, 204])
            ->and($info->path)->toBe('docs/big.bin')
            ->and($info->size)->toBe(25)
            ->and($manager->disk('private')->read('docs/big.bin'))->toBe('0123456789ABCDEFGHIJKLMNO')
            ->and(array_diff(scandir($this->base . '/storage/uploads/private') ?: [], ['.', '..']))->toBeEmpty();
    });

    it('leaves nothing behind when an upload is aborted', function (): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        $url = $uploads->partUrl($session, 1, Duration::fromMinutes(5));
        $client->call('PUT', $url, body: '0123456789');

        $uploads->abortUpload($session);
        $afterwards = $client->call('PUT', $url, body: '0123456789');

        expect(array_diff(scandir($this->base . '/storage/uploads/private') ?: [], ['.', '..']))->toBeEmpty()
            ->and($afterwards->status())->toBe(404)
            ->and($manager->disk('private')->exists('docs/big.bin'))->toBeFalse();
    });

    it('answers 404 for a signed part number the upload does not have', function (string $part): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $uploads = $container->get(FilesystemManagerInterface::class)->capability(
            DirectUploadInterface::class,
            'private',
        );
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        // Signed by the app itself, so only the part number can stop it.
        $url = $container->get(UrlSignerInterface::class)->signedRoute(
            LocalSignedUrls::PART_ROUTE,
            ['disk' => 'private', 'upload' => $session->id, 'part' => $part],
            (new DateTimeImmutable())->modify('+5 minutes'),
        );

        $response = $client->call('PUT', $url, body: '0123456789');
        $files = array_diff(scandir($this->base . '/storage/uploads/private/' . $session->id) ?: [], ['.', '..']);

        expect($response->status())->toBe(404)
            ->and(array_values($files))->toBe(['lock', 'manifest.json']);
    })->with([
        'zero' => '0',
        'past the last' => '3',
        'letters' => 'abc',
        'a fraction' => '1.5',
        'negative' => '-1',
        'an exponent' => '1e0',
        'a leading space' => ' 1',
        'empty' => '',
    ]);

    it(
        'refuses a part with the wrong length or a body type PHP would parse',
        function (array $headers, string $body, int $status): void {
            $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
            $client = TestClient::boot($this->base);
            $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
                ->capability(DirectUploadInterface::class, 'private');
            $session = $uploads->beginUpload('docs/big.bin', 20, 10);

            $response = $client->call(
                'PUT',
                $uploads->partUrl($session, 1, Duration::fromMinutes(5)),
                headers: $headers,
                body: $body,
            );

            expect($response->status())->toBe($status)
                ->and(fn () => $uploads->completeUpload($session))->toThrow(
                    UploadException::class,
                    'parts missing: 1, 2',
                );
        },
    )->with([
        'no Content-Length' => [[], '', 411],
        'an empty Content-Length, as FPM passes it when absent' => [['Content-Length' => ''], '', 411],
        'a Content-Length that is not digits' => [['Content-Length' => '1e1'], '0123456789', 400],
        'a signed Content-Length' => [['Content-Length' => '+10'], '0123456789', 400],
        'a padded Content-Length' => [['Content-Length' => '010'], '0123456789', 400],
        'a Content-Length that is too long' => [[], '01234567890', 400],
        'a Content-Length that is too short' => [[], '012345678', 400],
        'a body shorter than its Content-Length' => [['Content-Length' => '10'], '01234', 400],
        'JSON' => [['Content-Type' => 'application/json'], '0123456789', 415],
        'JSON with a suffix' => [['Content-Type' => 'application/vnd.api+json'], '0123456789', 415],
        'a form' => [['Content-Type' => 'application/x-www-form-urlencoded'], '0123456789', 415],
        'a form with other case and parameters' => [
            ['Content-Type' => 'Application/X-WWW-Form-Urlencoded ; charset=UTF-8'],
            '0123456789',
            415,
        ],
        'a multipart form' => [['Content-Type' => 'multipart/form-data; boundary=x'], '0123456789', 415],
        'a multipart form in capitals' => [['Content-Type' => 'MULTIPART/FORM-DATA'], '0123456789', 415],
    ]);

    it('answers 409 for a part that is being written', function (string $busyFile): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
            ->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        $url = $uploads->partUrl($session, 1, Duration::fromMinutes(5));
        // Another request is writing this part, or completing the upload.
        $busy = fopen($this->base . '/storage/uploads/private/' . $session->id . '/' . $busyFile, 'c+b');
        flock($busy, LOCK_EX);

        $refused = $client->call('PUT', $url, body: '0123456789');
        flock($busy, LOCK_UN);
        fclose($busy);
        $accepted = $client->call('PUT', $url, body: '0123456789');

        expect($refused->status())->toBe(409)
            ->and($accepted->status())->toBe(204);
    })->with(['the part marker' => 'part-1', 'the upload lock' => 'lock']);

    it(
        'accepts a part without a CSRF token when marko/security is installed, and boots without it',
        function (): void {
            $guarded = temporaryUrlProject(
                disks: uploadDisks(),
                classes: [
                    'ProbeController' => <<<'PHP'
                    use Marko\Routing\Attributes\Put;
                    use Marko\Routing\Http\Response;

                    readonly class ProbeController
                    {
                        #[Put('/probe')]
                        public function update(): Response
                        {
                            return new Response('changed');
                        }
                    }
                    PHP,
                ],
                packages: ['security', 'session', 'session-file'],
            );
            $this->base = $guarded['base'];
            $client = TestClient::boot($this->base);
            $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
                ->capability(DirectUploadInterface::class, 'private');
            $session = $uploads->beginUpload('docs/big.bin', 10, 10);

            $probe = $client->call('PUT', 'https://localhost/probe');
            $part = $client->call('PUT', $uploads->partUrl($session, 1, Duration::fromMinutes(5)), body: '0123456789');

            $plain = temporaryUrlProject(disks: uploadDisks());
            $this->otherBase = $plain['base'];
            $plainClient = TestClient::boot($this->otherBase);
            $plainUploads = $plainClient->application()->container->get(FilesystemManagerInterface::class)
                ->capability(DirectUploadInterface::class, 'private');
            $plainSession = $plainUploads->beginUpload('docs/big.bin', 10, 10);
            $plainPart = $plainClient->call(
                'PUT',
                $plainUploads->partUrl($plainSession, 1, Duration::fromMinutes(5)),
                body: '0123456789',
            );

            expect($probe->status())->toBe(419)
                ->and($part->status())->toBe(204)
                ->and($plainPart->status())->toBe(204);
        },
    );

    it('refuses an upload path outside the disk or inside the uploads directory', function (string $path): void {
        // The root of the disk, storage, contains the uploads directory storage/uploads.
        $this->base = temporaryUrlProject(disks: uploadDisks(['path' => 'storage']))['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $manager = $container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $temporaryUrls = $manager->capability(TemporaryUrlInterface::class, 'private');

        expect(fn () => $uploads->beginUpload($path, 10, 10))->toThrow(PathException::class)
            ->and(fn () => $temporaryUrls->temporaryUrl($path, Duration::fromMinutes(5)))->toThrow(
                PathException::class,
            )
            ->and(is_dir($this->base . '/storage/uploads'))->toBeFalse();
    })->with([
        'outside the disk' => '../secret.bin',
        'a NUL byte' => "docs/a\0.bin",
        'a backslash traversal' => 'docs\\..\\..\\secret.bin',
        'the disk root' => '/',
        'the uploads directory' => 'uploads',
        'a file in the uploads directory' => 'uploads/part.bin',
        'the state of this disk' => 'uploads/private',
        'a dotted way in' => 'docs/../uploads/./private/x.bin',
        'a double slash' => 'uploads//private/x.bin',
        'a backslash way in' => 'uploads\\private\\x.bin',
    ]);

    it('refuses an upload path that ends in a slash', function (string $path): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $uploads = TestClient::boot($this->base)->application()->container->get(FilesystemManagerInterface::class)
            ->capability(DirectUploadInterface::class, 'private');

        try {
            $uploads->beginUpload($path, 10, 10);
            $failure = null;
        } catch (PathException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(PathException::class)
            ->and($failure->getContext())->toContain('not a directory')
            ->and(is_dir($this->base . '/storage/uploads'))->toBeFalse();
    })->with([
        'a file name' => 'docs/big.bin/',
        'a directory' => 'docs/',
    ]);

    it('serves no file of the uploads directory', function (): void {
        $this->base = temporaryUrlProject(disks: uploadDisks(['path' => 'storage']))['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $manager = $container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $manager->disk('private')->write('uploads-extra/ok.txt', 'fine');
        $session = $uploads->beginUpload('docs/big.bin', 10, 10);
        $client->call('PUT', $uploads->partUrl($session, 1, Duration::fromMinutes(5)), body: '0123456789');
        $signer = $container->get(UrlSignerInterface::class);
        $sign = static fn (string $path): string => $signer->signedRoute(
            LocalSignedUrls::FILE_ROUTE,
            ['disk' => 'private', 'path' => $path],
            (new DateTimeImmutable())->modify('+5 minutes'),
        );

        // Signed by the app itself, as a URL made before uploads_path was configured would be.
        $manifest = $client->get($sign('uploads/private/' . $session->id . '/manifest.json'));
        $data = $client->get($sign('uploads/private/' . $session->id . '/data'));
        $ordinary = $client->get($sign('uploads-extra/ok.txt'));

        expect($manifest->status())->toBe(404)
            ->and($manifest->response())->not->toBeInstanceOf(FileResponse::class)
            ->and($data->status())->toBe(404)
            ->and($ordinary->status())->toBe(200)
            ->and($ordinary->streamedContent())->toBe('fine');
    });

    it(
        'refuses a path that reaches the uploads directory through a symlink',
        function (string $use, string $target, string $infix): void {
            $this->base = temporaryUrlProject(disks: uploadDisks(['path' => 'storage']))['base'];
            $client = TestClient::boot($this->base);
            $container = $client->application()->container;
            $manager = $container->get(FilesystemManagerInterface::class);
            $uploads = $manager->capability(DirectUploadInterface::class, 'private');
            $session = $uploads->beginUpload('docs/big.bin', 10, 10);
            $client->call('PUT', $uploads->partUrl($session, 1, Duration::fromMinutes(5)), body: '0123456789');
            symlink($this->base . '/storage/' . $target, $this->base . '/storage/link');
            $path = 'link/' . $infix . $session->id . '/manifest.json';

            if ($use === 'serving') {
                $url = $container->get(UrlSignerInterface::class)->signedRoute(
                    LocalSignedUrls::FILE_ROUTE,
                    ['disk' => 'private', 'path' => $path],
                    (new DateTimeImmutable())->modify('+5 minutes'),
                );
                $response = $client->get($url);

                expect($response->status())->toBe(404)
                    ->and($response->response())->not->toBeInstanceOf(FileResponse::class);

                return;
            }

            $attempt = $use === 'beginning'
                ? fn () => $uploads->beginUpload($path, 10, 10)
                : fn () => $manager->capability(TemporaryUrlInterface::class, 'private')
                    ->temporaryUrl($path, Duration::fromMinutes(5));

            expect($attempt)->toThrow(PathException::class);
        },
    )->with([
        'beginning through a link to the uploads directory' => ['beginning', 'uploads', 'private/'],
        'beginning through a link inside it' => ['beginning', 'uploads/private', ''],
        'a temporary URL through a link to the uploads directory' => ['temporary url', 'uploads', 'private/'],
        'a temporary URL through a link inside it' => ['temporary url', 'uploads/private', ''],
        'serving through a link to the uploads directory' => ['serving', 'uploads', 'private/'],
        'serving through a link inside it' => ['serving', 'uploads/private', ''],
    ]);

    it('refuses a path that names the uploads directory in another letter case', function (string $path): void {
        $this->base = temporaryUrlProject(disks: uploadDisks(['path' => 'storage']))['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $uploads->beginUpload('docs/big.bin', 10, 10);
        $manager->disk('private')->write('probe.txt', 'x');

        if (!file_exists($this->base . '/storage/PROBE.TXT')) {
            $this->markTestSkipped(
                'This filesystem tells letter case apart, so Uploads is another directory than uploads.',
            );
        }

        expect(fn () => $uploads->beginUpload($path, 10, 10))->toThrow(PathException::class)
            ->and(fn () => $manager->capability(TemporaryUrlInterface::class, 'private')->temporaryUrl(
                $path,
                Duration::fromMinutes(5),
            ))->toThrow(PathException::class);
    })->with([
        'the uploads directory' => 'Uploads/x.bin',
        'the state of this disk' => 'UPLOADS/PRIVATE/x.bin',
    ]);

    it('still boots without marko/routing', function (array $environment, bool $logsTheSkip): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];

        ['output' => $output, 'errors' => $errors] = runWithoutRouting($this->base, <<<'PHP'
            $manager->disk('private')->write('note.txt', 'hello');

            try {
                $manager->capability(Marko\Filesystem\Contracts\DirectUploadInterface::class, 'private');
                $capability = 'built';
            } catch (Marko\Filesystem\Exceptions\FilesystemException $e) {
                $capability = $e->getSuggestion();
            }

            echo json_encode([
                'routing' => class_exists('Marko\\Routing\\Http\\Request'),
                'middleware' => class_exists('Marko\\Filesystem\\Local\\Upload\\ReceivePartMiddleware', false),
                'stored' => file_get_contents($base . '/storage/private/note.txt'),
                'capability' => $capability,
            ], JSON_THROW_ON_ERROR);
            PHP, $environment);
        $result = json_decode($output, true);

        expect($result)->toBeArray($output . $errors)
            ->and($result['routing'])->toBeFalse()
            ->and($result['stored'])->toBe('hello')
            ->and($result['capability'])->toContain('composer require marko/routing')
            ->and($result['middleware'])->toBeFalse()
            ->and(str_contains($errors, 'ReceivePartMiddleware'))->toBe($logsTheSkip, $errors);
    })->with([
        'outside production' => [['APP_ENV' => 'development'], true],
        'in production' => [['APP_ENV' => 'production'], false],
    ]);

    it(
        'refuses a part URL for a session that does not match, a part the upload does not have or a bad expiration',
        function (): void {
            $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
            $client = TestClient::boot($this->base);
            $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
                ->capability(DirectUploadInterface::class, 'private');
            $session = $uploads->beginUpload('docs/big.bin', 20, 10);
            $changed = new UploadSession(path: 'docs/other.bin', id: $session->id, size: 20, partSize: 10);
            $unknown = new UploadSession(path: 'docs/big.bin', id: str_repeat('a', 32), size: 20, partSize: 10);

            expect(fn () => $uploads->partUrl($changed, 1, Duration::fromMinutes(5)))->toThrow(
                UploadStateException::class,
            )
                ->and(fn () => $uploads->partUrl($unknown, 1, Duration::fromMinutes(5)))->toThrow(
                    UploadNotFoundException::class,
                )
                ->and(fn () => $uploads->partUrl($session, 0, Duration::fromMinutes(5)))->toThrow(
                    UploadException::class,
                    'Invalid part number',
                )
                ->and(fn () => $uploads->partUrl($session, 3, Duration::fromMinutes(5)))->toThrow(
                    UploadException::class,
                    'Invalid part number',
                )
                ->and(fn () => $uploads->partUrl($session, 1, Duration::fromSeconds(0)))->toThrow(
                    FilesystemException::class,
                    'Invalid temporary URL expiration',
                )
                ->and(fn () => $uploads->partUrl($session, 1, Duration::fromSeconds(604801)))->toThrow(
                    FilesystemException::class,
                    'Invalid temporary URL expiration',
                )
                ->and($uploads->partUrl($session, 2, Duration::fromSeconds(604800)))->toContain('part=2');
        },
    );

    it('keeps an upload alive while part URLs are asked for', function (): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $clock = new FakeClock('now');
        $container->instance(ClockInterface::class, $clock);
        $uploads = $container->get(FilesystemManagerInterface::class)->capability(
            DirectUploadInterface::class,
            'private',
        );
        $kept = $uploads->beginUpload('docs/kept.bin', 10, 10);
        $forgotten = $uploads->beginUpload('docs/forgotten.bin', 10, 10);

        $clock->travel('+6 days');
        $uploads->partUrl($kept, 1, Duration::fromHours(24));
        $clock->travel('+6 days');
        $uploads->beginUpload('docs/new.bin', 10, 10);

        expect($uploads->partUrl($kept, 1, Duration::fromMinutes(5)))->toContain('part=1')
            ->and(fn () => $uploads->partUrl($forgotten, 1, Duration::fromMinutes(5)))->toThrow(
                UploadNotFoundException::class,
            );
    });

    it('keeps the upload when the disk does not store the file', function (): void {
        $project = temporaryUrlProject(disks: uploadDisks(), classes: [
            'RefusingFilesystem' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Filesystem\Local\Filesystem\LocalFilesystem;

                #[Preference(replaces: LocalFilesystem::class)]
                readonly class RefusingFilesystem extends LocalFilesystem
                {
                    public function writeStream(
                        string $path,
                        mixed $resource,
                        array $options = [],
                    ): bool {
                        return false;
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 10, 10);
        $client->call('PUT', $uploads->partUrl($session, 1, Duration::fromMinutes(5)), body: '0123456789');

        expect(fn () => $uploads->completeUpload($session))->toThrow(FilesystemException::class, 'docs/big.bin')
            ->and(
                array_values(array_diff(scandir($this->base . '/storage/uploads/private') ?: [], ['.', '..'])),
            )->toBe(
                [$session->id],
            );
    });

    it('tells a stored upload apart when its information cannot be read', function (): void {
        $project = temporaryUrlProject(disks: uploadDisks(), classes: [
            'BlindFilesystem' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Filesystem\Exceptions\FileNotFoundException;
                use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
                use Marko\Filesystem\Values\FileInfo;

                #[Preference(replaces: LocalFilesystem::class)]
                readonly class BlindFilesystem extends LocalFilesystem
                {
                    public function info(
                        string $path,
                    ): FileInfo {
                        throw FileNotFoundException::forPath($path);
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 10, 10);
        $client->call('PUT', $uploads->partUrl($session, 1, Duration::fromMinutes(5)), body: '0123456789');

        expect(fn () => $uploads->completeUpload($session))->toThrow(UploadStoredException::class, 'docs/big.bin')
            ->and(file_get_contents($this->base . '/storage/private/docs/big.bin'))->toBe('0123456789')
            ->and(array_diff(scandir($this->base . '/storage/uploads/private') ?: [], ['.', '..']))->toBeEmpty();
    });

    it('answers a store failure by its type', function (string $throws, ?int $status): void {
        $project = temporaryUrlProject(disks: uploadDisks(), classes: [
            'FailingUploadStore' => <<<PHP
                use Marko\\Core\\Attributes\\Preference;
                use Marko\\Filesystem\\Exceptions\\FilesystemException;
                use Marko\\Filesystem\\Exceptions\\UploadNotFoundException;
                use Marko\\Filesystem\\Local\\Upload\\LocalUploadStore;
                use Marko\\Filesystem\\Values\\UploadSession;

                #[Preference(replaces: LocalUploadStore::class)]
                readonly class FailingUploadStore extends LocalUploadStore
                {
                    public function writePart(
                        UploadSession \$session,
                        int \$partNumber,
                        mixed \$source,
                    ): void {
                        throw $throws;
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $client = TestClient::boot($this->base);
        $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
            ->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        $url = $uploads->partUrl($session, 1, Duration::fromMinutes(5));

        $send = fn () => $client->call('PUT', $url, body: '0123456789')->status();

        if ($status === null) {
            expect($send)->toThrow(FilesystemException::class, 'The disk is full');

            return;
        }

        expect($send())->toBe($status);
    })->with([
        'an upload that is gone' => ['UploadNotFoundException::forId($session->id)', 404],
        'a disk that is full' => ["new FilesystemException(message: 'The disk is full')", null],
    ]);

    it('checks the body type before the signature and the signature before the upload', function (): void {
        $this->base = temporaryUrlProject(disks: uploadDisks())['base'];
        $client = TestClient::boot($this->base);
        $uploads = $client->application()->container->get(FilesystemManagerInterface::class)
            ->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        $url = $uploads->partUrl($session, 1, Duration::fromMinutes(5));
        $forged = $url . '&forged=1';
        $uploads->abortUpload($session);

        $json = $client->call('PUT', $forged, headers: ['Content-Type' => 'application/json'], body: '0123456789');
        $signature = $client->call('PUT', $forged, body: '0123456789');
        $unknown = $client->call('PUT', $url);

        expect($json->status())->toBe(415)
            ->and($signature->status())->toBe(403)
            ->and($unknown->status())->toBe(404);
    });

    it('refuses a part URL that was changed', function (string $case, int $status): void {
        $this->base = temporaryUrlProject(disks: uploadDisks() + ['archive' => [
            'driver' => 'local',
            'path' => 'storage/archive',
            'signed_urls' => true,
            'uploads_path' => 'storage/uploads',
        ]])['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $clock = new FakeClock('now');
        $container->instance(ClockInterface::class, $clock);
        $manager = $container->get(FilesystemManagerInterface::class);
        $manager->disk('private')->write('docs/big.bin', 'old bytes');
        $uploads = $manager->capability(DirectUploadInterface::class, 'private');
        $session = $uploads->beginUpload('docs/big.bin', 20, 10);
        $given = [
            'url' => $uploads->partUrl($session, 1, Duration::fromMinutes(5)),
            'other' => $uploads->beginUpload('docs/other.bin', 20, 10)->id,
            'download' => $manager->capability(TemporaryUrlInterface::class, 'private')
                ->temporaryUrl('docs/big.bin', Duration::fromMinutes(5)),
            'session' => $session,
        ];

        $request = changedPartRequest($case, $given, $container->get(UrlSignerInterface::class), $clock);
        $response = $client->call(
            $request['method'],
            $request['url'],
            headers: $request['headers'],
            body: $request['body'],
        );
        $files = array_diff(scandir($this->base . '/storage/uploads/private/' . $session->id) ?: [], ['.', '..']);

        expect($response->status())->toBe($status)
            ->and(array_values($files))->toBe(['lock', 'manifest.json'])
            ->and($manager->disk('private')->read('docs/big.bin'))->toBe('old bytes');
    })->with([
        'other part' => ['other part', 403],
        'other upload' => ['other upload', 403],
        'other disk' => ['other disk', 403],
        'later expiry' => ['later expiry', 403],
        'no expires' => ['no expires', 403],
        'an added part array' => ['an added part array', 403],
        'a second part' => ['a second part', 403],
        'a download signature on the part route' => ['a download signature on the part route', 403],
        'a part signature on the file route' => ['a part signature on the file route', 403],
        'values in the body' => ['values in the body', 404],
        'after the expiry' => ['after the expiry', 403],
    ]);
});
