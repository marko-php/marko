<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Translation\Greeter;
use PackageApps\Translation\LocaleSwitcher;

return new PackageCase(
    with: ['translation-file'],
    env: [
        'APP_LOCALE' => 'en',
        'APP_FALLBACK_LOCALE' => 'en',
    ],
    files: [
        ...packageAppModule('PackageApps\\Translation\\'),
        'app/package-app/src/LocaleSwitcher.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Translation;

            use Marko\Translation\Contracts\TranslatorInterface;

            readonly class LocaleSwitcher
            {
                public function __construct(
                    private TranslatorInterface $translator,
                ) {}

                public function switchTo(
                    string $locale,
                ): void {
                    $this->translator->setLocale($locale);
                }
            }
            PHP,
        'app/package-app/src/Greeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Translation;

            use Marko\Translation\Contracts\TranslatorInterface;

            readonly class Greeter
            {
                public function __construct(
                    private TranslatorInterface $translator,
                ) {}

                public function greet(): string
                {
                    return $this->translator->get('messages.greeting');
                }
            }
            PHP,
        'lang/en/messages.php' => <<<'PHP'
            <?php

            return ['greeting' => 'Hello'];
            PHP,
        'lang/fr/messages.php' => <<<'PHP'
            <?php

            return ['greeting' => 'Bonjour'];
            PHP,
    ],
    use: function (Application $app): void {
        $greeter = $app->container->get(Greeter::class);
        $before = $greeter->greet();

        $app->container->get(LocaleSwitcher::class)->switchTo('fr');

        expect($before)->toBe('Hello')
            ->and($greeter->greet())->toBe('Bonjour')
            ->and($app->container->get(Greeter::class)->greet())->toBe('Bonjour');
    },
);
