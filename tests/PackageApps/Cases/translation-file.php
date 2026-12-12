<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\Translation\Contracts\TranslatorInterface;

return new PackageCase(
    env: [
        'APP_LOCALE' => 'en',
        'APP_FALLBACK_LOCALE' => 'en',
    ],
    files: [
        ...packageAppModule('PackageApps\\TranslationFile\\'),
        'app/package-app/lang/en/messages.php' => <<<'PHP'
            <?php

            return [
                'greeting' => 'Hello from the module',
                'farewell' => 'Goodbye from the module',
            ];
            PHP,
        'lang/en/messages.php' => <<<'PHP'
            <?php

            return [
                'farewell' => 'Goodbye from the project',
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $translator = $app->container->get(TranslatorInterface::class);

        expect($translator->get('messages.greeting'))->toBe('Hello from the module')
            ->and($translator->get('package-app::messages.greeting'))->toBe('Hello from the module')
            ->and($translator->get('messages.farewell'))->toBe('Goodbye from the project');
    },
);
