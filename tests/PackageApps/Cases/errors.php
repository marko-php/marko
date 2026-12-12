<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Exceptions\MarkoException;
use Marko\ErrorsSimple\SimpleErrorHandler;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['errors-simple'],
    files: [
        ...packageAppModule('PackageApps\\Errors\\'),
        'app/package-app/src/Reporter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Errors;

            use Marko\Errors\Contracts\ErrorHandlerInterface;
            use Marko\Errors\ErrorReport;
            use Marko\Errors\Severity;
            use Psr\Clock\ClockInterface;
            use Throwable;

            readonly class Reporter
            {
                public function __construct(
                    private ErrorHandlerInterface $errorHandler,
                    private ClockInterface $clock,
                ) {}

                public function driver(): string
                {
                    return $this->errorHandler::class;
                }

                public function report(
                    Throwable $exception,
                ): string {
                    $report = ErrorReport::fromThrowable($exception, Severity::Error, $this->clock->now());
                    $this->errorHandler->handle($report);

                    return $report->id;
                }
            }
            PHP,
        'scripts/report.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;
            use Marko\Core\Exceptions\MarkoException;
            use PackageApps\Errors\Reporter;

            require dirname(__DIR__) . '/vendor/autoload.php';

            $app = Application::boot(dirname(__DIR__));
            $reporter = $app->container->get(Reporter::class);
            $id = $reporter->report(new MarkoException(
                message: 'Gateway down',
                context: 'Charging order 7',
                suggestion: 'Check GATEWAY_KEY',
            ));

            echo 'driver=' . $reporter->driver() . "\n";
            echo "report-id=$id\n";
            PHP,
    ],
    use: function (Application $app): void {
        $result = withIntegrationAppEnv('local', fn (): array => runPackageAppScript('scripts/report.php'));

        expect($result['stdout'])->toContain('driver=' . SimpleErrorHandler::class)
            ->toContain(MarkoException::class)
            ->toContain('Gateway down')
            ->toContain('Context: Charging order 7')
            ->toContain('Suggestion: Check GATEWAY_KEY')
            ->toContain('report-id=');
    },
);
