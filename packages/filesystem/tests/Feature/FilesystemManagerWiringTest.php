<?php

declare(strict_types=1);

namespace Marko\Filesystem\Tests\Feature\Wiring;

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeFilesystem;

readonly class ReportWriter
{
    public function __construct(
        public FilesystemManagerInterface $filesystemManager,
    ) {}

    public function write(
        string $path,
    ): void {
        $this->filesystemManager->disk('reports')->write($path, 'report');
    }
}

readonly class ReportReader
{
    public function __construct(
        public FilesystemManagerInterface $filesystemManager,
    ) {}
}

describe('the filesystem manager wiring', function (): void {
    beforeEach(function (): void {
        $this->base = createIntegrationProject(['core', 'config', 'filesystem', 'filesystem-local']);

        makeIntegrationDirectory("$this->base/config");

        file_put_contents(
            "$this->base/config/filesystem.php",
            "<?php\n\nreturn ['default' => 'main', 'disks' => " . var_export([
                'main' => ['driver' => 'local', 'path' => 'storage/main'],
                'reports' => ['driver' => 'local', 'path' => 'storage/reports'],
            ], true) . "];\n",
        );

        $this->app = Application::boot($this->base);
        $this->fake = new FakeFilesystem(clock: new FakeClock(), public: false);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        removeIntegrationProject($this->base);
    });

    it('gives every service the same filesystem manager', function (): void {
        $container = $this->app->container;

        expect($container->get(ReportWriter::class)->filesystemManager)
            ->toBe($container->get(ReportReader::class)->filesystemManager)
            ->toBe($container->get(FilesystemManagerInterface::class));
    });

    it('uses a disk replaced with useDisk in another service that injects the manager', function (): void {
        $container = $this->app->container;

        $container->get(FilesystemManagerInterface::class)->useDisk('reports', $this->fake);
        $container->get(ReportWriter::class)->write('a.txt');

        expect($this->fake->exists('a.txt'))->toBeTrue()
            ->and(file_exists("$this->base/storage/reports/a.txt"))->toBeFalse();
    });

    it('uses a replaced default disk through FilesystemInterface', function (): void {
        $container = $this->app->container;

        $container->get(FilesystemManagerInterface::class)->useDisk(null, $this->fake);
        $container->get(FilesystemInterface::class)->write('a.txt', 'main');

        expect($this->fake->exists('a.txt'))->toBeTrue()
            ->and(file_exists("$this->base/storage/main/a.txt"))->toBeFalse();
    });
});
