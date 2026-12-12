<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Module\ModuleManifest;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    env: ['BCRYPT_COST' => '4'],
    files: [
        ...packageAppModule('PackageApps\\Framework\\'),
        'app/package-app/src/WelcomeController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Framework;

            use Marko\Hashing\HashManager;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\Validation\Contracts\ValidatorInterface;

            readonly class WelcomeController
            {
                public function __construct(
                    private HashManager $hashManager,
                    private ValidatorInterface $validator,
                ) {}

                #[Get('/welcome')]
                public function show(): Response
                {
                    return Response::json([
                        'message' => 'Welcome to Marko',
                        'hash' => $this->hashManager->hash('secret'),
                        'valid' => $this->validator->passes(['email' => 'nope'], ['email' => 'required|email']),
                    ]);
                }
            }
            PHP,
        'app/package-app/src/WelcomeCommand.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Framework;

            use Marko\Core\Attributes\Command;
            use Marko\Core\Command\CommandInterface;
            use Marko\Core\Command\Input;
            use Marko\Core\Command\Output;

            #[Command(name: 'welcome:print', description: 'Print a welcome')]
            class WelcomeCommand implements CommandInterface
            {
                public function execute(
                    Input $input,
                    Output $output,
                ): int {
                    $output->writeLine('Welcome, ' . $input->getArgument(0));

                    return 0;
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $response = $app->router->handle(integrationRequest('GET', '/welcome'));
        $body = json_decode($response->body(), true);
        $command = runIntegrationCommand($app, 'welcome:print', ['Marko']);
        $modules = array_map(fn (ModuleManifest $module): string => $module->name, $app->modules);

        expect($response->statusCode())->toBe(200)
            ->and($body['message'])->toBe('Welcome to Marko')
            ->and(password_verify('secret', $body['hash']))->toBeTrue()
            ->and($body['valid'])->toBeFalse()
            ->and($command)->toBe(['exitCode' => 0, 'output' => "Welcome, Marko\n"])
            ->and($modules)->toContain(
                'marko/core',
                'marko/routing',
                'marko/cli',
                'marko/errors',
                'marko/errors-simple',
                'marko/config',
                'marko/hashing',
                'marko/validation',
            );
    },
);
