<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Feature;

use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Local\SignedUrl\LocalSignedUrls;

use function Marko\Filesystem\Local\Tests\Support\isolateDiscoveryEnvironment;
use function Marko\Filesystem\Local\Tests\Support\restoreDiscoveryEnvironment;
use function Marko\Filesystem\Local\Tests\Support\runWithoutRouting;
use function Marko\Filesystem\Local\Tests\Support\temporaryUrlCleanup;
use function Marko\Filesystem\Local\Tests\Support\temporaryUrlProject;

use Marko\Routing\Http\FileResponse;

use Marko\Routing\Signing\UrlSignerInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Http\TestClient;
use Psr\Clock\ClockInterface;
use Time\Duration;

require_once __DIR__ . '/../Support/ProjectHelpers.php';

/**
 * The URL of a case of "a URL that was changed": the valid URL, edited the way the case names.
 */
function temporaryUrlChanged(
    string $case,
    string $url,
    UrlSignerInterface $urlSigner,
    FakeClock $clock,
): string {
    $query = [];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $withQuery = static fn (array $changed): string => 'https://localhost/_storage/file?' . http_build_query($changed);

    return match ($case) {
        'other path' => $withQuery(['path' => 'docs/other.txt'] + $query),
        'other disk' => $withQuery(['disk' => 'archive'] + $query),
        'later expiry' => $withQuery(['expires' => (string) ((int) $query['expires'] + 3600)] + $query),
        'no expires' => $urlSigner->signedRoute(
            LocalSignedUrls::FILE_ROUTE,
            ['disk' => 'private', 'path' => 'docs/report.txt'],
        ),
        'no signature' => $withQuery(array_diff_key($query, ['signature' => ''])),
        'an added parameter' => $url . '&download=1',
        'a second path' => $url . '&path=docs%2Fother.txt',
        'a disk array' => $withQuery(['disk' => ['private']] + $query),
        // Correctly signed by the app itself, so only the type of the value can stop it.
        'a signed path array' => $urlSigner->signedRoute(
            LocalSignedUrls::FILE_ROUTE,
            ['disk' => 'private', 'path' => ['docs', 'report.txt']],
            $clock->now()->modify('+5 minutes'),
        ),
        'after the expiry' => (static function () use ($clock, $url): string {
            $clock->travel('+6 minutes');

            return $url;
        })(),
    };
}

describe('local temporary URLs', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = isolateDiscoveryEnvironment();
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            temporaryUrlCleanup($this->base);
        }

        restoreDiscoveryEnvironment($this->savedEnv);
    });

    it('serves a file through its temporary URL', function (): void {
        $this->base = temporaryUrlProject()['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $manager->disk('private')->write('docs/report.txt', '0123456789');

        $url = $manager->capability(TemporaryUrlInterface::class, 'private')
            ->temporaryUrl('docs/report.txt', Duration::fromMinutes(5));
        $whole = $client->get($url);
        $range = $client->get($url, headers: ['Range' => 'bytes=2-5']);

        expect($url)->toStartWith('https://localhost/_storage/file?')
            ->and($whole->status())->toBe(200)
            ->and($whole->streamedContent())->toBe('0123456789')
            ->and($range->status())->toBe(206)
            ->and($range->header('Content-Range'))->toBe('bytes 2-5/10')
            ->and($range->streamedContent())->toBe('2345');
    });

    it('keeps shared caches from storing a signed download', function (): void {
        $this->base = temporaryUrlProject()['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $manager->disk('private')->write('docs/report.txt', '0123456789');
        $url = $manager->capability(TemporaryUrlInterface::class, 'private')
            ->temporaryUrl('docs/report.txt', Duration::fromMinutes(5));

        $whole = $client->get($url);
        $range = $client->get($url, headers: ['Range' => 'bytes=2-5']);
        $notModified = $client->get($url, headers: ['If-None-Match' => $whole->header('ETag')]);

        expect($whole->status())->toBe(200)
            ->and($whole->header('Cache-Control'))->toBe('private')
            ->and($range->status())->toBe(206)
            ->and($range->header('Cache-Control'))->toBe('private')
            ->and($notModified->status())->toBe(304)
            ->and($notModified->header('Cache-Control'))->toBe('private');
    });

    it('answers 404 for a disk that does not allow signed URLs', function (string $disk, string $key): void {
        $this->base = temporaryUrlProject(
            disks: [
                'switched_off' => ['driver' => 'local', 'path' => 'storage/off', 'signed_urls' => false],
                'unflagged' => ['driver' => 'local', 'path' => 'storage/unflagged'],
                'foreign' => ['driver' => 'foreign', 'signed_urls' => true],
            ],
            routing: ['signing' => ['key' => $key]],
        )['base'];
        $client = TestClient::boot($this->base);
        // The signature is wrong on purpose: the disk is refused before the signature is looked at.
        $url = 'https://localhost/_storage/file?' . http_build_query([
            'disk' => $disk,
            'path' => 'a.txt',
            'expires' => time() + 300,
            'signature' => str_repeat('a', 64),
        ]);

        $response = $client->get($url);

        expect($response->status())->toBe(404)
            ->and($response->response())->not->toBeInstanceOf(FileResponse::class);
    })->with([
        'unknown disk' => 'missing',
        'switched off' => 'switched_off',
        'not switched on' => 'unflagged',
        'other driver' => 'foreign',
    ])->with([
        'with a signing key' => str_repeat('k', 32),
        'without a signing key' => '',
    ]);

    it('throws when a signed parameter is on the ignore list', function (string $parameter): void {
        $this->base = temporaryUrlProject(
            routing: ['signing' => ['ignored_parameters' => ['utm_source', $parameter]]],
        )['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $temporaryUrls = $manager->capability(TemporaryUrlInterface::class, 'private');
        // The signature is wrong on purpose: the ignore list is refused before the signature is looked at.
        $url = 'https://localhost/_storage/file?' . http_build_query([
            'disk' => 'private',
            'path' => 'a.txt',
            'expires' => time() + 300,
            'signature' => str_repeat('a', 64),
        ]);

        expect(fn () => $temporaryUrls->temporaryUrl('a.txt', Duration::fromMinutes(5)))
            ->toThrow(FilesystemException::class, "'$parameter'")
            ->and(fn () => $client->get($url))
            ->toThrow(FilesystemException::class, "'$parameter'");
    })->with(['disk', 'path', 'upload', 'part', 'expires']);

    it('boots and stores files without marko/routing', function (): void {
        $project = temporaryUrlProject(disks: ['private' => [
            'driver' => 'local',
            'path' => 'storage/private',
            'signed_urls' => true,
        ]]);
        $this->base = $project['base'];
        ['output' => $output, 'errors' => $errors] = runWithoutRouting($this->base, <<<'PHP'
            $manager->disk('private')->write('note.txt', 'hello');

            try {
                $manager->capability(Marko\Filesystem\Contracts\TemporaryUrlInterface::class, 'private');
                $capability = 'built';
            } catch (Marko\Filesystem\Exceptions\FilesystemException $e) {
                $capability = $e->getSuggestion();
            }

            echo json_encode([
                'routing' => class_exists('Marko\\Routing\\Http\\Request'),
                'stored' => file_get_contents($base . '/storage/private/note.txt'),
                'capability' => $capability,
            ], JSON_THROW_ON_ERROR);
            PHP);
        $result = json_decode($output, true);

        expect($result)->toBeArray($output . $errors)
            ->and($result['routing'])->toBeFalse()
            ->and($result['stored'])->toBe('hello')
            ->and($result['capability'])->toContain('composer require marko/routing');
    });

    it('builds a Preference of LocalTemporaryUrls', function (): void {
        $project = temporaryUrlProject(classes: [
            'AuditedTemporaryUrls' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Filesystem\Local\SignedUrl\LocalTemporaryUrls;
                use Time\Duration;

                #[Preference(replaces: LocalTemporaryUrls::class)]
                readonly class AuditedTemporaryUrls extends LocalTemporaryUrls
                {
                    public function temporaryUrl(
                        string $path,
                        Duration $expiration,
                    ): string {
                        return parent::temporaryUrl($path, $expiration) . '&audited=1';
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $manager = TestClient::boot($this->base)->application()->container->get(FilesystemManagerInterface::class);

        $temporaryUrls = $manager->capability(TemporaryUrlInterface::class, 'private');

        expect($temporaryUrls::class)->toBe($project['namespace'] . '\AuditedTemporaryUrls')
            ->and($temporaryUrls->temporaryUrl('a.txt', Duration::fromMinutes(5)))->toEndWith('&audited=1');
    });

    it('refuses an expiration outside one second to seven days', function (): void {
        $this->base = temporaryUrlProject()['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $temporaryUrls = $manager->capability(TemporaryUrlInterface::class, 'private');

        expect(fn () => $temporaryUrls->temporaryUrl('a.txt', Duration::fromSeconds(0)))
            ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration')
            ->and(fn () => $temporaryUrls->temporaryUrl('a.txt', Duration::fromMilliseconds(999)))
            ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration')
            ->and(fn () => $temporaryUrls->temporaryUrl('a.txt', Duration::fromSeconds(604801)))
            ->toThrow(FilesystemException::class, 'Invalid temporary URL expiration')
            ->and($temporaryUrls->temporaryUrl('a.txt', Duration::fromSeconds(1)))->toContain('expires=')
            ->and($temporaryUrls->temporaryUrl('a.txt', Duration::fromSeconds(604800)))->toContain('expires=');
    });

    it('refuses a path outside the disk', function (): void {
        $this->base = temporaryUrlProject()['base'];
        $client = TestClient::boot($this->base);
        $manager = $client->application()->container->get(FilesystemManagerInterface::class);
        $temporaryUrls = $manager->capability(TemporaryUrlInterface::class, 'private');

        expect(fn () => $temporaryUrls->temporaryUrl('../secret.txt', Duration::fromMinutes(5)))
            ->toThrow(PathException::class)
            ->and(fn () => $temporaryUrls->temporaryUrl("docs/a\0.txt", Duration::fromMinutes(5)))
            ->toThrow(PathException::class)
            ->and(fn () => $temporaryUrls->temporaryUrl('docs\\..\\secret.txt', Duration::fromMinutes(5)))
            ->toThrow(PathException::class)
            ->and(fn () => $temporaryUrls->temporaryUrl('/', Duration::fromMinutes(5)))
            ->toThrow(PathException::class);

        mkdir($this->base . '/outside', 0755, true);
        file_put_contents($this->base . '/outside/secret.txt', 'secret bytes');
        $manager->disk('private')->write('docs/report.txt', 'report bytes');
        symlink($this->base . '/outside/secret.txt', $this->base . '/storage/private/link.txt');

        $leaving = $client->get($temporaryUrls->temporaryUrl('link.txt', Duration::fromMinutes(5)));
        $missing = $client->get($temporaryUrls->temporaryUrl('docs/missing.txt', Duration::fromMinutes(5)));
        $directory = $client->get($temporaryUrls->temporaryUrl('docs', Duration::fromMinutes(5)));

        expect($leaving->status())->toBe(404)
            ->and($leaving->response())->not->toBeInstanceOf(FileResponse::class)
            ->and($missing->status())->toBe(404)
            ->and($directory->status())->toBe(404);
    });

    it('refuses a temporary URL that was changed', function (string $case, int $status): void {
        $this->base = temporaryUrlProject(disks: ['archive' => [
            'driver' => 'local',
            'path' => 'storage/archive',
            'signed_urls' => true,
        ]])['base'];
        $client = TestClient::boot($this->base);
        $container = $client->application()->container;
        $clock = new FakeClock('now');
        $container->instance(ClockInterface::class, $clock);
        $manager = $container->get(FilesystemManagerInterface::class);
        $manager->disk('private')->write('docs/report.txt', 'private bytes');
        $manager->disk('private')->write('docs/other.txt', 'other bytes');
        $manager->disk('archive')->write('docs/report.txt', 'archive bytes');
        $url = $manager->capability(TemporaryUrlInterface::class, 'private')
            ->temporaryUrl('docs/report.txt', Duration::fromMinutes(5));

        $response = $client->get(temporaryUrlChanged($case, $url, $container->get(UrlSignerInterface::class), $clock));

        expect($response->status())->toBe($status)
            ->and($response->response())->not->toBeInstanceOf(FileResponse::class);
    })->with([
        'other path' => ['other path', 403],
        'other disk' => ['other disk', 403],
        'later expiry' => ['later expiry', 403],
        'no expires' => ['no expires', 403],
        'no signature' => ['no signature', 403],
        'an added parameter' => ['an added parameter', 403],
        'a second path' => ['a second path', 403],
        'a disk array' => ['a disk array', 404],
        'a signed path array' => ['a signed path array', 404],
        'after the expiry' => ['after the expiry', 403],
    ]);
});
