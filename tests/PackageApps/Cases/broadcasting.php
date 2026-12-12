<?php

declare(strict_types=1);

use Marko\Broadcasting\BroadcasterInterface;
use Marko\Broadcasting\ChannelRegistry;
use Marko\Broadcasting\Exceptions\BroadcastException;
use Marko\Broadcasting\Exceptions\ChannelAuthorizationException;
use Marko\Broadcasting\PrivateChannel;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Broadcasting\Customer;

// A driver is needed to resolve BroadcasterInterface. Pusher is the one used here, pointed at a closed port.
// No test of the integration-services group publishes to a real hub: the drivers' own tests fake the HTTP client.
return new PackageCase(
    with: ['broadcasting-pusher', 'http-guzzle', 'session-file', 'cache-array'],
    env: [
        'PUSHER_APP_ID' => 'app-id',
        'PUSHER_APP_KEY' => 'app-key',
        'PUSHER_APP_SECRET' => 'app-secret',
        'PUSHER_HOST' => '127.0.0.1',
        'PUSHER_PORT' => '1',
        'PUSHER_SCHEME' => 'http',
    ],
    files: [
        ...packageAppModule('PackageApps\\Broadcasting\\'),
        'app/package-app/src/Customer.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Broadcasting;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;

            readonly class Customer implements AuthenticatableInterface
            {
                public function __construct(
                    private int $id,
                ) {}

                public function getAuthIdentifier(): int
                {
                    return $this->id;
                }

                public function getAuthIdentifierName(): string
                {
                    return 'id';
                }

                public function getAuthPassword(): string
                {
                    return '';
                }

                public function getRememberToken(): null
                {
                    return null;
                }

                public function setRememberToken(
                    ?string $token,
                ): void {}

                public function getRememberTokenExpiresAt(): null
                {
                    return null;
                }

                public function setRememberTokenExpiresAt(
                    ?DateTimeImmutable $expiresAt,
                ): void {}

                public function getRememberTokenName(): string
                {
                    return 'remember_token';
                }
            }
            PHP,
        'app/package-app/src/CustomerChannelAuthorizer.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Broadcasting;

            use Marko\Authentication\AuthenticatableInterface;
            use Marko\Broadcasting\Attributes\BroadcastChannel;
            use Marko\Broadcasting\ChannelAuthorizerInterface;

            #[BroadcastChannel('customers.{customerId}')]
            class CustomerChannelAuthorizer implements ChannelAuthorizerInterface
            {
                public function authorize(
                    ?AuthenticatableInterface $user,
                    array $params,
                ): bool {
                    return $user !== null
                        && (string) $user->getAuthIdentifier() === $params['customerId'];
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $registry = $app->container->get(ChannelRegistry::class);

        expect($registry->patterns())->toBe(['customers.{customerId}'])
            ->and($registry->authorize('customers.42', new Customer(42)))->toBeTrue()
            ->and($registry->authorize('customers.42', new Customer(7)))->toBeFalse()
            ->and($registry->authorize('customers.42', null))->toBeFalse()
            ->and(fn () => $registry->authorize('invoices.42', new Customer(42)))
            ->toThrow(ChannelAuthorizationException::class);

        $broadcaster = $app->container->get(BroadcasterInterface::class);

        expect(fn () => $broadcaster->broadcast(new PrivateChannel('customers.42'), 'order.updated', ['seat' => 'A1']))
            ->toThrow(BroadcastException::class, 'customers.42');
    },
);
