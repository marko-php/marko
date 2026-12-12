<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\ModuleException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Core\Calculator;
use PackageApps\Core\EventLog;
use PackageApps\Core\Greeter;
use PackageApps\Core\LoudGreeter;
use PackageApps\Core\OrderPlaced;

return new PackageCase(
    files: [
        ...packageAppModule(
            'PackageApps\\Core\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use PackageApps\Core\EventLog;

                return [
                    'singletons' => [EventLog::class],
                ];
                PHP,
        ),
        'app/package-app/src/Greeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            class Greeter
            {
                public function greet(
                    string $name,
                ): string {
                    return "Hello, $name!";
                }
            }
            PHP,
        'app/package-app/src/LoudGreeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            use Marko\Core\Attributes\Preference;

            #[Preference(replaces: Greeter::class)]
            class LoudGreeter extends Greeter
            {
                public function greet(
                    string $name,
                ): string {
                    return strtoupper(parent::greet($name));
                }
            }
            PHP,
        'app/package-app/src/Calculator.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            class Calculator
            {
                public function charge(
                    int $amount,
                ): int {
                    return $amount;
                }
            }
            PHP,
        'app/package-app/src/CalculatorDoublingPlugin.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            use Marko\Core\Attributes\Before;
            use Marko\Core\Attributes\Plugin;

            #[Plugin(target: Calculator::class)]
            class CalculatorDoublingPlugin
            {
                /** @noinspection PhpUnused */
                #[Before]
                public function charge(
                    int $amount,
                ): array {
                    return [$amount * 2];
                }
            }
            PHP,
        'app/package-app/src/CalculatorRoundingPlugin.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            use Marko\Core\Attributes\After;
            use Marko\Core\Attributes\Plugin;

            #[Plugin(target: Calculator::class)]
            class CalculatorRoundingPlugin
            {
                /** @noinspection PhpUnused */
                #[After]
                public function charge(
                    int $result,
                ): int {
                    return $result + 1;
                }
            }
            PHP,
        'app/package-app/src/OrderPlaced.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            use Marko\Core\Event\Event;

            class OrderPlaced extends Event
            {
                public function __construct(
                    public readonly int $orderId,
                ) {}
            }
            PHP,
        'app/package-app/src/EventLog.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            class EventLog
            {
                /** @var list<string> */
                public array $entries = [];
            }
            PHP,
        'app/package-app/src/LogOrderObserver.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Core;

            use Marko\Core\Attributes\Observer;

            #[Observer(event: OrderPlaced::class)]
            readonly class LogOrderObserver
            {
                public function __construct(
                    private EventLog $eventLog,
                ) {}

                /** @noinspection PhpUnused */
                public function handle(
                    OrderPlaced $event,
                ): void {
                    $this->eventLog->entries[] = "order $event->orderId placed";
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $greeter = $app->container->get(Greeter::class);
        $calculator = $app->container->get(Calculator::class);
        $app->container->get(EventDispatcherInterface::class)->dispatch(new OrderPlaced(orderId: 42));

        expect($greeter)->toBeInstanceOf(LoudGreeter::class)
            ->and($greeter->greet('Marko'))->toBe('HELLO, MARKO!')
            ->and($calculator->charge(10))->toBe(21)
            ->and($app->container->get(EventLog::class)->entries)->toBe(['order 42 placed']);

        // module.php is always read live, also when booting from the discovery cache
        $moduleFile = 'app/typo/module.php';
        mkdir('app/typo');
        file_put_contents(
            'app/typo/composer.json',
            json_encode(['name' => 'app/typo', 'extra' => ['marko' => ['module' => true]]]),
        );
        file_put_contents($moduleFile, "<?php\n\nreturn ['binding' => []];\n");

        $boot = fn (): Application => withIntegrationAppEnv(
            'local',
            fn (): Application => Application::boot(getcwd()),
        );

        expect($boot)->toThrow(ModuleException::class, "Unknown key 'binding'");
    },
);
