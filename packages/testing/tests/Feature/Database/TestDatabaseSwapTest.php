<?php

declare(strict_types=1);

use Marko\Testing\Database\TestDatabase;

use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\withAppEnv;
use function Marko\Testing\Tests\workerDatabaseProject;

readonly class SwapProbe
{
    public function __construct(
        public string $name = 'real',
    ) {}
}

/**
 * One project for the whole file: TestDatabase shares its application between the tests
 * of a process, which is what the swap tests span.
 */
function swapTestDatabase(): TestDatabase
{
    static $base = null;

    $base ??= workerDatabaseProject(
        fn (string $base): array => [
            'driver' => 'sqlite',
            'database' => "$base/storage/app.sqlite",
        ],
        files: [
            'app/probe/composer.json' => json_encode([
                'name' => 'app/probe',
                'autoload' => ['psr-4' => ['App\\Probe\\' => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
            'app/probe/module.php' => "<?php\n\nreturn [];\n",
            'app/probe/src/ProbeController.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Probe;

                use Marko\Routing\Attributes\Get;
                use Marko\Routing\Http\Response;
                use SwapProbe;

                readonly class ProbeController
                {
                    public function __construct(
                        private SwapProbe $probe,
                    ) {}

                    #[Get('/probe')]
                    public function show(): Response
                    {
                        return new Response('probe: ' . $this->probe->name);
                    }
                }
                PHP,
        ],
    );

    return withAppEnv('testing', fn () => TestDatabase::boot($base));
}

afterAll(function (): void {
    removeTemporaryDirectories();
});

describe('TestDatabase swap', function (): void {
    it('swaps a service on the shared application for the current test only', function (): void {
        $database = swapTestDatabase();

        $database->swap(SwapProbe::class, new SwapProbe('swapped'));

        expect($database->application()->container->get(SwapProbe::class)->name)->toBe('swapped');
    });

    it('gives a controller the swapped service during the test', function (): void {
        $database = swapTestDatabase();
        $database->swap(SwapProbe::class, new SwapProbe('swapped'));

        $database->client()->get('/probe')->assertOk()->assertSee('probe: swapped');
    });

    it('has the real service again in the next test', function (): void {
        expect(swapTestDatabase()->application()->container->get(SwapProbe::class)->name)->toBe('real');
    });
});
