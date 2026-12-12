<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['cache-array'],
    files: [
        ...packageAppModule('PackageApps\\Sse\\'),
        'app/package-app/src/TickController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Sse;

            use Marko\Routing\Attributes\Get;
            use Marko\Sse\SseConnectionLimiter;
            use Marko\Sse\SseEvent;
            use Marko\Sse\SseStream;
            use Marko\Sse\StreamingResponse;
            use Time\Duration;

            readonly class TickController
            {
                public function __construct(
                    private SseConnectionLimiter $sseConnectionLimiter,
                ) {}

                #[Get('/ticks')]
                public function ticks(): StreamingResponse
                {
                    $sent = false;

                    $stream = new SseStream(
                        dataProvider: function () use (&$sent): array {
                            if ($sent) {
                                return [];
                            }

                            $sent = true;

                            return [new SseEvent(data: ['count' => 1], event: 'tick', id: 1)];
                        },
                        timeout: Duration::fromSeconds(0),
                    );

                    return new StreamingResponse(
                        stream: $stream,
                        connectionLimiter: $this->sseConnectionLimiter,
                    );
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $response = TestClient::forApplication($app)->get('/ticks');

        expect($response->header('Content-Type'))->toBe('text/event-stream')
            ->and($response->header('Cache-Control'))->toBe('no-cache')
            ->and($response->streamedContent())->toBe("event: tick\nid: 1\ndata: {\"count\":1}\n\n");
    },
);
