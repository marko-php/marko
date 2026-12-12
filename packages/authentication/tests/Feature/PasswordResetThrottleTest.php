<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\PasswordResetThrottle;

use Marko\Authentication\Contracts\PasswordResetBrokerInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\PasswordReset\ResetLinkStatus;
use Marko\Core\Application;

/**
 * Build a project with the array cache and a user provider that counts its lookups.
 */
function passwordResetThrottleProject(): string
{
    $base = createIntegrationProject([
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'cache',
        'cache-array',
        'ratelimiter',
        'validation',
        'authentication',
    ]);
    $namespace = 'ResetThrottle' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/app/shop/src");

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/authentication' => '*'],
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            use Marko\\Authentication\\Contracts\\ResetLinkNotifierInterface;
            use Marko\\Authentication\\Contracts\\UserPersisterInterface;
            use Marko\\Authentication\\Contracts\\UserProviderInterface;
            use Marko\\Authentication\\Tests\\Fixtures\\RecordingResetLinkNotifier;
            use Marko\\Testing\\Fake\\FakeUserPersister;
            use $namespace\\LookupCountingUserProvider;

            return [
                'bindings' => [
                    UserProviderInterface::class => LookupCountingUserProvider::class,
                    UserPersisterInterface::class => FakeUserPersister::class,
                    ResetLinkNotifierInterface::class => RecordingResetLinkNotifier::class,
                ],
                'singletons' => [
                    UserProviderInterface::class,
                ],
            ];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/LookupCountingUserProvider.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Authentication\\AuthenticatableInterface;
            use Marko\\Testing\\Fake\\FakeUserProvider;

            class LookupCountingUserProvider extends FakeUserProvider
            {
                public int \$lookups = 0;

                public function retrieveByCredentials(
                    array \$credentials,
                ): ?AuthenticatableInterface {
                    \$this->lookups++;

                    return null;
                }
            }
            PHP,
    );

    return $base;
}

describe('the password reset throttle', function (): void {
    beforeEach(function (): void {
        $this->base = passwordResetThrottleProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        removeIntegrationProject($this->base);
    });

    it(
        'calls the provider once for repeated requests for one email, with the real module wiring and a cache driver',
        function (): void {
            $broker = $this->app->container->get(PasswordResetBrokerInterface::class);
            $statuses = [];

            for ($request = 0; $request < 4; $request++) {
                $statuses[] = $broker->sendResetLink(['email' => 'ada@example.com']);
            }

            expect($statuses)->toBe([
                ResetLinkStatus::Sent,
                ResetLinkStatus::Throttled,
                ResetLinkStatus::Throttled,
                ResetLinkStatus::Throttled,
            ])->and($this->app->container->get(UserProviderInterface::class)->lookups)->toBe(1);
        },
    );
});
