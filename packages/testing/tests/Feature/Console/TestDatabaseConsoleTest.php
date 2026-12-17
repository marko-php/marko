<?php

declare(strict_types=1);

use Marko\Core\Command\ErrorOutput;
use Marko\Testing\Console\TestConsole;
use Marko\Testing\Database\TestDatabase;

use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\withAppEnv;
use function Marko\Testing\Tests\workerDatabaseProject;

/**
 * One project for the whole file: TestDatabase shares its application between the tests
 * of a process, which is what the "gone in the next test" check spans.
 */
function consoleTestDatabase(): TestDatabase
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
            'app/probe/src/ProbeCommand.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace App\Probe;

                use Marko\Core\Attributes\Command;
                use Marko\Core\Command\CommandInterface;
                use Marko\Core\Command\ErrorOutput;
                use Marko\Core\Command\Input;
                use Marko\Core\Command\Output;

                #[Command(name: 'probe:run', description: 'Writes to both outputs')]
                readonly class ProbeCommand implements CommandInterface
                {
                    public function __construct(
                        private ErrorOutput $errorOutput,
                    ) {}

                    public function execute(
                        Input $input,
                        Output $output,
                    ): int {
                        $output->writeLine('probe ran');
                        $this->errorOutput->writeLine('probe warned');

                        return 0;
                    }
                }
                PHP,
        ],
    );

    return withAppEnv('testing', fn () => TestDatabase::boot($base));
}

/**
 * Remembers the error output the first test saw in the container, for the test after it.
 */
function swappedErrorOutput(
    ?ErrorOutput $remember = null,
): ?ErrorOutput {
    static $remembered = null;

    $remembered ??= $remember;

    return $remembered;
}

afterAll(function (): void {
    removeTemporaryDirectories();
});

describe('TestDatabase console', function (): void {
    it('runs a command on the shared database application', function (): void {
        $database = consoleTestDatabase();

        $result = $database->console()->run('probe:run');

        $result->assertSuccessful()->assertOutputContains('probe ran');
        swappedErrorOutput($database->application()->container->get(ErrorOutput::class));
        expect($result->stderr)->toBe("probe warned\n")
            ->and($database->console())->toBeInstanceOf(TestConsole::class);
    });

    it('drops the swapped error output after the test', function (): void {
        $database = consoleTestDatabase();

        expect($database->application()->container->get(ErrorOutput::class))
            ->not->toBe(swappedErrorOutput());
    });
});
