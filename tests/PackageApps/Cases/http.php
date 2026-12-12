<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Http\Exceptions\ConnectionException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Http\StatusChecker;

return new PackageCase(
    with: ['http-guzzle'],
    files: [
        ...packageAppModule('PackageApps\\Http\\'),
        'app/package-app/src/StatusChecker.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Http;

            use Marko\Http\Contracts\HttpClientInterface;
            use Marko\Http\HttpResponse;
            use Marko\Http\RequestOptions;

            readonly class StatusChecker
            {
                public function __construct(
                    private HttpClientInterface $httpClient,
                ) {}

                public function check(
                    string $url,
                ): HttpResponse {
                    return $this->httpClient->get($url, [RequestOptions::CONNECT_TIMEOUT => 2]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $checker = $app->container->get(StatusChecker::class);

        $failure = (static function () use ($checker): ConnectionException {
            try {
                $checker->check('http://127.0.0.1:1/health');
            } catch (ConnectionException $e) {
                return $e;
            }

            throw new RuntimeException('A closed port did not raise ConnectionException.');
        })();

        expect($failure->getMessage())->toContain('127.0.0.1:1');
    },
);
