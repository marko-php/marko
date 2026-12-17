<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use OTPHP\TOTP;
use Psr\Clock\ClockInterface;

return new PackageCase(
    with: ['session-file', 'cache-array', 'hashing'],
    env: [
        'BCRYPT_COST' => '4',
        'TWO_FACTOR_ISSUER' => 'Package App',
    ],
    files: [
        'config/authentication.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\AuthenticationTwoFactor\TwoFactorLoginChallenge;

            return [
                'default' => [
                    'guard' => 'session',
                    'provider' => 'users',
                ],
                'guards' => [
                    'session' => [
                        'driver' => 'session',
                        'provider' => 'users',
                        'challenges' => [TwoFactorLoginChallenge::class],
                    ],
                ],
                'providers' => [
                    'users' => [],
                ],
            ];
            PHP,
        ...packageAppModule(
            'PackageApps\\AuthenticationTwoFactor\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\UserPersisterInterface;
                use Marko\Authentication\Contracts\UserProviderInterface;
                use Marko\Core\Container\ContainerInterface;
                use PackageApps\AuthenticationTwoFactor\UserStore;

                return [
                    'bindings' => [
                        UserProviderInterface::class => fn (ContainerInterface $container): UserStore => $container->get(
                            UserStore::class,
                        ),
                        UserPersisterInterface::class => fn (ContainerInterface $container): UserStore => $container->get(
                            UserStore::class,
                        ),
                    ],
                    'singletons' => [
                        UserStore::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/User.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationTwoFactor;

            use DateTimeImmutable;
            use Marko\AuthenticationTwoFactor\Contracts\TwoFactorAuthenticatableInterface;
            use SensitiveParameter;

            class User implements TwoFactorAuthenticatableInterface
            {
                private ?string $twoFactorSecret = null;

                /** @var list<string> */
                private array $twoFactorRecoveryCodes = [];

                private ?DateTimeImmutable $twoFactorConfirmedAt = null;

                private ?int $twoFactorLastUsedStep = null;

                private ?string $rememberToken = null;

                private ?DateTimeImmutable $rememberTokenExpiresAt = null;

                public function __construct(
                    public readonly int $id,
                    public readonly string $email,
                    private readonly string $password,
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

                public function getTwoFactorSecret(): ?string
                {
                    return $this->twoFactorSecret;
                }

                public function setTwoFactorSecret(
                    #[SensitiveParameter] ?string $secret,
                ): void {
                    $this->twoFactorSecret = $secret;
                }

                public function getTwoFactorRecoveryCodes(): array
                {
                    return $this->twoFactorRecoveryCodes;
                }

                public function setTwoFactorRecoveryCodes(
                    array $hashes,
                ): void {
                    $this->twoFactorRecoveryCodes = $hashes;
                }

                public function getTwoFactorConfirmedAt(): ?DateTimeImmutable
                {
                    return $this->twoFactorConfirmedAt;
                }

                public function setTwoFactorConfirmedAt(
                    ?DateTimeImmutable $at,
                ): void {
                    $this->twoFactorConfirmedAt = $at;
                }

                public function getTwoFactorLastUsedStep(): ?int
                {
                    return $this->twoFactorLastUsedStep;
                }

                public function setTwoFactorLastUsedStep(
                    ?int $step,
                ): void {
                    $this->twoFactorLastUsedStep = $step;
                }
            }
            PHP,
        'app/package-app/src/UserStore.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationTwoFactor;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;
            use Marko\Authentication\Contracts\PasswordHasherInterface;
            use Marko\Authentication\Contracts\UserPersisterInterface;
            use Marko\Authentication\Contracts\UserProviderInterface;
            use SensitiveParameter;

            /**
             * The app's user table, kept in memory: a lookup hands out a copy of the stored user, so only
             * persist() makes a change (the two-factor secret, a spent recovery code) stick.
             */
            class UserStore implements UserProviderInterface, UserPersisterInterface
            {
                /** @var array<int, User> */
                private array $users;

                public function __construct(
                    private readonly PasswordHasherInterface $passwordHasher,
                ) {
                    $this->users = [
                        1 => new User(1, 'ada@example.com', $passwordHasher->hash('correct-horse')),
                    ];
                }

                public function persist(
                    AuthenticatableInterface $user,
                ): void {
                    $this->users[(int) $user->getAuthIdentifier()] = clone $user;
                }

                public function retrieveById(
                    int|string $identifier,
                ): ?AuthenticatableInterface {
                    $user = $this->users[(int) $identifier] ?? null;

                    return $user === null ? null : clone $user;
                }

                public function retrieveByCredentials(
                    #[SensitiveParameter] array $credentials,
                ): ?AuthenticatableInterface {
                    $user = array_find(
                        $this->users,
                        fn (User $user): bool => $user->email === ($credentials['email'] ?? null),
                    );

                    return $user === null ? null : clone $user;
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
        'app/package-app/src/AccountController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationTwoFactor;

            use Marko\Authentication\Attributes\CurrentUser;
            use Marko\Authentication\AuthManager;
            use Marko\AuthenticationTwoFactor\Contracts\TwoFactorManagerInterface;
            use Marko\AuthenticationTwoFactor\TwoFactorChallenge;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class AccountController
            {
                public function __construct(
                    private AuthManager $authManager,
                    private TwoFactorManagerInterface $twoFactorManager,
                    private TwoFactorChallenge $twoFactorChallenge,
                ) {}

                #[Post('/sign-in')]
                public function signIn(
                    Request $request,
                ): Response {
                    $credentials = [
                        'email' => $request->post('email'),
                        'password' => $request->post('password'),
                    ];

                    if ($this->authManager->attempt($credentials)) {
                        return new Response('signed in');
                    }

                    if ($this->twoFactorChallenge->isPending()) {
                        return new Response('challenge pending');
                    }

                    return new Response('invalid credentials', 401);
                }

                #[Post('/sign-in/two-factor')]
                public function challenge(
                    Request $request,
                ): Response {
                    if (!$this->twoFactorChallenge->isPending()) {
                        return new Response('no challenge pending', 400);
                    }

                    if ($this->twoFactorChallenge->verify((string) $request->post('code'))) {
                        return new Response('signed in');
                    }

                    return new Response('refused', 422);
                }

                #[Post('/two-factor/enable')]
                public function enable(
                    #[CurrentUser] ?User $user,
                ): Response {
                    if ($user === null) {
                        return new Response('guest', 401);
                    }

                    $setup = $this->twoFactorManager->enable($user, label: $user->email);

                    return Response::json([
                        'secret' => $setup->secret,
                        'otpauth_uri' => $setup->provisioningUri,
                        'recovery_codes' => $setup->recoveryCodes,
                    ]);
                }

                #[Post('/two-factor/confirm')]
                public function confirm(
                    Request $request,
                    #[CurrentUser] ?User $user,
                ): Response {
                    if ($user === null) {
                        return new Response('guest', 401);
                    }

                    if ($this->twoFactorManager->confirm($user, (string) $request->post('code'))) {
                        return new Response('confirmed');
                    }

                    return new Response('invalid code', 422);
                }

                #[Get('/me')]
                public function me(
                    #[CurrentUser] ?User $user,
                ): Response {
                    if ($user === null) {
                        return new Response('guest', 401);
                    }

                    return new Response("user $user->id: $user->email");
                }

                #[Post('/logout')]
                public function logout(): Response
                {
                    $this->authManager->logout();

                    return new Response('logged out');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);
        $credentials = ['email' => 'ada@example.com', 'password' => 'correct-horse'];

        $firstSignIn = $client->post('/sign-in', $credentials);
        $setup = $client->post('/two-factor/enable');
        $secret = (string) $setup->json('secret');
        $recoveryCodes = (array) $setup->json('recovery_codes');
        $wrongConfirmation = $client->post('/two-factor/confirm', ['code' => '000000']);
        $code = TOTP::createFromSecret($secret, $app->container->get(ClockInterface::class))->now();
        $confirmation = $client->post('/two-factor/confirm', ['code' => $code]);
        $client->post('/logout');

        // With two-factor confirmed, the right password alone no longer signs in.
        $held = $client->post('/sign-in', $credentials);
        $stillGuest = $client->get('/me');
        $replayedCode = $client->post('/sign-in/two-factor', ['code' => $code]);
        $wrongCode = $client->post('/sign-in/two-factor', ['code' => '000000']);
        $recovered = $client->post('/sign-in/two-factor', ['code' => $recoveryCodes[0]]);
        $signedIn = $client->get('/me');
        $client->post('/logout');

        $client->post('/sign-in', $credentials);
        $reusedRecoveryCode = $client->post('/sign-in/two-factor', ['code' => $recoveryCodes[0]]);
        $nextRecoveryCode = $client->post('/sign-in/two-factor', ['code' => $recoveryCodes[1]]);

        expect($firstSignIn->body())->toBe('signed in')
            ->and($setup->json('otpauth_uri'))->toStartWith('otpauth://totp/')
            ->and($setup->json('otpauth_uri'))->toContain('issuer=Package%20App')
            ->and($secret)->not->toBe('')
            ->and($recoveryCodes)->toHaveCount(8)
            ->and($wrongConfirmation->body())->toBe('invalid code')
            ->and($confirmation->body())->toBe('confirmed')
            ->and($held->body())->toBe('challenge pending')
            ->and($stillGuest->status())->toBe(401)
            ->and($replayedCode->body())->toBe('refused')
            ->and($wrongCode->body())->toBe('refused')
            ->and($recovered->body())->toBe('signed in')
            ->and($signedIn->body())->toBe('user 1: ada@example.com')
            ->and($reusedRecoveryCode->body())->toBe('refused')
            ->and($nextRecoveryCode->body())->toBe('signed in');
    },
);
