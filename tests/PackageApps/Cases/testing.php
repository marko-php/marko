<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Testing\StatusChecked;
use Psr\Clock\ClockInterface;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Testing\\'),
        'app/package-app/src/StatusChecked.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Testing;

            use Marko\Core\Event\Event;

            class StatusChecked extends Event {}
            PHP,
        'app/package-app/src/StatusController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Testing;

            use Marko\Core\Event\EventDispatcherInterface;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Psr\Clock\ClockInterface;

            readonly class StatusController
            {
                public function __construct(
                    private ClockInterface $clock,
                    private EventDispatcherInterface $eventDispatcher,
                ) {}

                #[Get('/status')]
                public function show(): Response
                {
                    $this->eventDispatcher->dispatch(new StatusChecked());

                    return Response::json(['time' => $this->clock->now()->format('c')]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $clock = new FakeClock('2026-01-01 12:00:00 UTC');
        $events = new FakeEventDispatcher();
        $app->container->instance(ClockInterface::class, $clock);
        $app->container->instance(EventDispatcherInterface::class, $events);
        $client = TestClient::forApplication($app);

        $client->get('/status')
            ->assertOk()
            ->assertJsonPath('time', '2026-01-01T12:00:00+00:00');

        $clock->travel('+1 hour');

        $client->get('/status')
            ->assertOk()
            ->assertJsonPath('time', '2026-01-01T13:00:00+00:00');

        $client->get('/missing')->assertNotFound();

        $events->assertDispatchedCount(StatusChecked::class, 2);
        $clock->assertNowIs('2026-01-01 13:00:00 UTC');
    },
);
