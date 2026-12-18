<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Module\DriverInspector;
use Marko\Core\Module\ModuleRepository;
use Marko\PageCache\Command\StatusCommand;
use Marko\PageCache\Config\PageCacheConfig;
use Marko\PageCache\Contracts\PageCacheInterface;
use Marko\Testing\Fake\FakeConfigRepository;

it('prints the storage path in StatusCommand output and exits 0', function (): void {
    $stream = fopen('php://memory', 'r+');
    $config = new PageCacheConfig(new FakeConfigRepository([
        'page-cache.path' => '/tmp/page-cache',
    ]));
    $pageCache = $this->createStub(PageCacheInterface::class);
    $command = new StatusCommand($config, $pageCache, new DriverInspector(new ModuleRepository([])));
    $input = new Input(['bin/marko', 'page-cache:status']);
    $output = new Output($stream);

    $result = $command->execute($input, $output);

    rewind($stream);
    $written = stream_get_contents($stream);
    fclose($stream);

    expect($result)->toBe(0)
        ->and($written)->toContain('Path: /tmp/page-cache');
});
