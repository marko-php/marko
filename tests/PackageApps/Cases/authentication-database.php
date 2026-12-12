<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\AuthenticationDatabase\ResetMailbox;
use PackageApps\AuthenticationDatabase\UserStore;

return new PackageCase(
    with: ['database-sqlite', 'session-file', 'cache-array', 'hashing'],
    env: [
        'BCRYPT_COST' => '4',
    ],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule(
            'PackageApps\\AuthenticationDatabase\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
                use Marko\Authentication\Contracts\UserPersisterInterface;
                use Marko\Authentication\Contracts\UserProviderInterface;
                use Marko\Core\Container\ContainerInterface;
                use PackageApps\AuthenticationDatabase\ResetMailbox;
                use PackageApps\AuthenticationDatabase\UserStore;

                return [
                    'bindings' => [
                        UserProviderInterface::class => fn (ContainerInterface $container): UserStore => $container->get(
                            UserStore::class,
                        ),
                        UserPersisterInterface::class => fn (ContainerInterface $container): UserStore => $container->get(
                            UserStore::class,
                        ),
                        ResetLinkNotifierInterface::class => fn (ContainerInterface $container): ResetMailbox => $container->get(
                            ResetMailbox::class,
                        ),
                    ],
                    'singletons' => [
                        UserStore::class,
                        ResetMailbox::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/ResettableUser.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationDatabase;

            use DateTimeImmutable;
            use Marko\Authentication\CanResetPasswordInterface;

            class ResettableUser implements CanResetPasswordInterface
            {
                public function __construct(
                    public readonly int $id,
                    public readonly string $email,
                    private string $password,
                    private ?string $rememberToken = null,
                    private ?DateTimeImmutable $rememberTokenExpiresAt = null,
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
                    return $this->password;
                }

                public function setAuthPassword(
                    string $hash,
                ): void {
                    $this->password = $hash;
                }

                public function getEmailForPasswordReset(): string
                {
                    return $this->email;
                }

                public function getRememberToken(): ?string
                {
                    return $this->rememberToken;
                }

                public function setRememberToken(
                    ?string $token,
                ): void {
                    $this->rememberToken = $token;
                }

                public function getRememberTokenExpiresAt(): ?DateTimeImmutable
                {
                    return $this->rememberTokenExpiresAt;
                }

                public function setRememberTokenExpiresAt(
                    ?DateTimeImmutable $expiresAt,
                ): void {
                    $this->rememberTokenExpiresAt = $expiresAt;
                }

                public function getRememberTokenName(): string
                {
                    return 'remember_token';
                }
            }
            PHP,
        'app/package-app/src/UserStore.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationDatabase;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;
            use Marko\Authentication\Contracts\PasswordHasherInterface;
            use Marko\Authentication\Contracts\UserPersisterInterface;
            use Marko\Authentication\Contracts\UserProviderInterface;
            use SensitiveParameter;

            /**
             * The app's user table, kept in memory: every lookup builds a fresh user from the stored row, and only
             * persist() writes a changed password back.
             */
            class UserStore implements UserProviderInterface, UserPersisterInterface
            {
                /** @var array<int, array{email: string, password: string}> */
                private array $rows;

                public function __construct(
                    private readonly PasswordHasherInterface $passwordHasher,
                ) {
                    $this->rows = [
                        1 => ['email' => 'ada@example.com', 'password' => $passwordHasher->hash('old-password')],
                        2 => ['email' => 'grace@example.com', 'password' => $passwordHasher->hash('old-password')],
                    ];
                }

                public function passwordHashOf(
                    int $id,
                ): string {
                    return $this->rows[$id]['password'];
                }

                public function persist(
                    AuthenticatableInterface $user,
                ): void {
                    $this->rows[(int) $user->getAuthIdentifier()]['password'] = $user->getAuthPassword();
                }

                public function retrieveById(
                    int|string $identifier,
                ): ?AuthenticatableInterface {
                    $row = $this->rows[(int) $identifier] ?? null;

                    return $row === null ? null : new ResettableUser((int) $identifier, $row['email'], $row['password']);
                }

                public function retrieveByCredentials(
                    #[SensitiveParameter] array $credentials,
                ): ?AuthenticatableInterface {
                    $id = array_find_key(
                        $this->rows,
                        fn (array $row): bool => $row['email'] === ($credentials['email'] ?? null),
                    );

                    return $id === null ? null : $this->retrieveById($id);
                }

                public function validateCredentials(
                    AuthenticatableInterface $user,
                    #[SensitiveParameter] array $credentials,
                ): bool {
                    return $this->passwordHasher->verify((string) ($credentials['password'] ?? ''), $user->getAuthPassword());
                }

                public function rehashPasswordIfNeeded(
                    AuthenticatableInterface $user,
                    #[SensitiveParameter] array $credentials,
                ): void {
                    // Every hash this store holds comes from the configured hasher.
                }

                public function retrieveByRememberToken(
                    int|string $identifier,
                    string $token,
                ): null {
                    return null;
                }

                public function updateRememberToken(
                    AuthenticatableInterface $user,
                    ?string $token,
                    ?DateTimeImmutable $expiresAt,
                ): void {}
            }
            PHP,
        'app/package-app/src/PasswordController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationDatabase;

            use Marko\Authentication\Contracts\PasswordResetBrokerInterface;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class PasswordController
            {
                public function __construct(
                    private PasswordResetBrokerInterface $passwordResetBroker,
                ) {}

                #[Post('/forgot-password')]
                public function forgot(
                    Request $request,
                ): Response {
                    $status = $this->passwordResetBroker->sendResetLink(['email' => $request->post('email')]);

                    return new Response($status->value);
                }

                #[Get('/reset-password/check')]
                public function check(
                    Request $request,
                ): Response {
                    $valid = $this->passwordResetBroker->tokenIsValid(
                        ['email' => $request->query('email')],
                        (string) $request->query('token'),
                    );

                    return new Response($valid ? 'valid' : 'invalid');
                }

                #[Post('/reset-password')]
                public function reset(
                    Request $request,
                ): Response {
                    $status = $this->passwordResetBroker->reset(
                        ['email' => $request->post('email')],
                        (string) $request->post('token'),
                        (string) $request->post('password'),
                    );

                    return new Response($status->value);
                }
            }
            PHP,
        'app/package-app/src/DeviceController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationDatabase;

            use Marko\Authentication\AuthManager;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class DeviceController
            {
                public function __construct(
                    private AuthManager $authManager,
                ) {}

                #[Post('/sign-in')]
                public function signIn(
                    Request $request,
                ): Response {
                    $signedIn = $this->authManager->guard()->attempt(
                        ['email' => $request->post('email'), 'password' => $request->post('password')],
                        remember: true,
                    );

                    return new Response($signedIn ? 'signed in' : 'refused');
                }

                #[Get('/me')]
                public function me(): Response
                {
                    return new Response($this->authManager->guard()->user()?->getEmailForPasswordReset() ?? 'guest');
                }
            }
            PHP,
        'app/package-app/src/ResetMailbox.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationDatabase;

            use Marko\Authentication\CanResetPasswordInterface;
            use Marko\Authentication\Contracts\ResetLinkNotifierInterface;

            /**
             * Where the plain token lands: a real app mails it, this one keeps it for the case to read.
             */
            class ResetMailbox implements ResetLinkNotifierInterface
            {
                /** @var array<string, string> email => plain token */
                public array $tokens = [];

                public function send(
                    CanResetPasswordInterface $user,
                    string $token,
                ): void {
                    $this->tokens[$user->getEmailForPasswordReset()] = $token;
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $client = TestClient::forApplication($app);
        $connection = $app->container->get(ConnectionInterface::class);
        $mailbox = $app->container->get(ResetMailbox::class);
        $users = $app->container->get(UserStore::class);
        $hasher = $app->container->get(PasswordHasherInterface::class);
        $ada = ['email' => 'ada@example.com'];

        $sent = $client->post('/forgot-password', $ada);
        $token = $mailbox->tokens['ada@example.com'] ?? '';
        $stored = $connection->query('SELECT provider, user_id, token_hash FROM password_reset_tokens');

        $wrongTokenValid = $client->get('/reset-password/check', [...$ada, 'token' => 'not-the-token']);
        $tokenValid = $client->get('/reset-password/check', [...$ada, 'token' => $token]);
        $wrongToken = $client->post(
            '/reset-password',
            [...$ada, 'token' => 'not-the-token', 'password' => 'new-password'],
        );

        // Two devices of one user, each remembered by its own token. Only the remember cookie is sent, so the
        // session cannot answer for the device.
        $adaLogin = [...$ada, 'password' => 'old-password'];
        $phone = TestClient::forApplication($app);
        $laptop = TestClient::forApplication($app);
        $phone->post('/sign-in', $adaLogin);
        $laptop->post('/sign-in', $adaLogin);
        $onlyRemembered = function (TestClient $device): TestClient {
            $remember = $device->cookies()['remember_session'] ?? '';

            return $device->withoutCookies()->withCookie('remember_session', $remember);
        };
        $phoneBefore = $onlyRemembered($phone)->get('/me');
        $laptopBefore = $onlyRemembered($laptop)->get('/me');
        $devices = $connection->query('SELECT guard, user_id, selector FROM remember_tokens ORDER BY selector');

        // An expired row goes, the live ones stay
        $connection->execute(
            'INSERT INTO remember_tokens (guard, user_id, selector, validator_hash, expires_at) VALUES (?, ?, ?, ?, ?)',
            ['session', '99', 'expired-selector', hash('sha256', 'forgotten'), '2000-01-01 00:00:00'],
        );
        $clearedDevices = runIntegrationCommand($app, 'auth:clear-tokens', ['--no-interaction']);
        $liveDevices = $connection->query('SELECT selector FROM remember_tokens ORDER BY selector');

        $redeemed = $client->post('/reset-password', [...$ada, 'token' => $token, 'password' => 'new-password']);
        $adaDevicesAfter = $connection->query("SELECT selector FROM remember_tokens WHERE user_id = '1'");
        $phoneAfter = $onlyRemembered($phone)->get('/me');
        $laptopAfter = $onlyRemembered($laptop)->get('/me');
        $redeemedAgain = $client->post(
            '/reset-password',
            [...$ada, 'token' => $token, 'password' => 'another-password'],
        );
        $afterRedeem = $connection->query('SELECT user_id FROM password_reset_tokens');

        // A second user keeps a fresh token, next to a row that expired long ago.
        $client->post('/forgot-password', ['email' => 'grace@example.com']);
        $connection->execute(
            'INSERT INTO password_reset_tokens (provider, user_id, token_hash, created_at) VALUES (?, ?, ?, ?)',
            ['users', '99', hash('sha256', 'forgotten'), '2000-01-01 00:00:00'],
        );
        $cleared = runIntegrationCommand($app, 'auth:clear-reset-tokens', ['--no-interaction']);
        $remaining = $connection->query('SELECT user_id FROM password_reset_tokens');

        expect($sent->body())->toBe('sent')
            ->and($token)->not->toBe('')
            ->and($stored)->toBe([
                ['provider' => 'users', 'user_id' => '1', 'token_hash' => hash('sha256', $token)],
            ])
            ->and($wrongTokenValid->body())->toBe('invalid')
            ->and($tokenValid->body())->toBe('valid')
            ->and($wrongToken->body())->toBe('invalid_token')
            ->and($phoneBefore->body())->toBe('ada@example.com')
            ->and($laptopBefore->body())->toBe('ada@example.com')
            ->and(array_column($devices, 'guard'))->toBe(['session', 'session'])
            ->and(array_column($devices, 'user_id'))->toBe(['1', '1'])
            ->and(array_unique(array_column($devices, 'selector')))->toHaveCount(2)
            ->and($clearedDevices['exitCode'])->toBe(0)
            ->and($clearedDevices['output'])->toContain('Cleared 1 expired token(s).')
            ->and($liveDevices)->toBe(array_map(fn (array $row): array => ['selector' => $row['selector']], $devices))
            ->and($redeemed->body())->toBe('password_reset')
            ->and($adaDevicesAfter)->toBeEmpty()
            ->and($phoneAfter->body())->toBe('guest')
            ->and($laptopAfter->body())->toBe('guest')
            ->and($hasher->verify('new-password', $users->passwordHashOf(1)))->toBeTrue()
            ->and($redeemedAgain->body())->toBe('invalid_token')
            ->and($hasher->verify('another-password', $users->passwordHashOf(1)))->toBeFalse()
            ->and($afterRedeem)->toBeEmpty()
            ->and($cleared['exitCode'])->toBe(0)
            ->and($cleared['output'])->toContain('Cleared 1 expired password reset token(s).')
            ->and($remaining)->toBe([['user_id' => '2']]);
    },
);
