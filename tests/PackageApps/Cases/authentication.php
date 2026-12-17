<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file', 'cache-array', 'hashing'],
    env: [
        'BCRYPT_COST' => '4',
    ],
    files: [
        ...packageAppModule(
            'PackageApps\\Authentication\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\UserProviderInterface;
                use PackageApps\Authentication\InMemoryUserProvider;

                return [
                    'bindings' => [
                        UserProviderInterface::class => InMemoryUserProvider::class,
                    ],
                    'singletons' => [
                        UserProviderInterface::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/User.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authentication;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;

            class User implements AuthenticatableInterface
            {
                public function __construct(
                    public readonly int $id,
                    public readonly string $email,
                    private readonly string $password,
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
        'app/package-app/src/InMemoryUserProvider.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authentication;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;
            use Marko\Authentication\Contracts\PasswordHasherInterface;
            use Marko\Authentication\Contracts\UserProviderInterface;
            use SensitiveParameter;

            readonly class InMemoryUserProvider implements UserProviderInterface
            {
                /** @var array<int, User> */
                private array $users;

                public function __construct(
                    private PasswordHasherInterface $passwordHasher,
                ) {
                    $this->users = [
                        1 => new User(1, 'ada@example.com', $passwordHasher->hash('correct-horse')),
                    ];
                }

                public function retrieveById(
                    int|string $identifier,
                ): ?AuthenticatableInterface {
                    return $this->users[$identifier] ?? null;
                }

                public function retrieveByCredentials(
                    #[SensitiveParameter] array $credentials,
                ): ?AuthenticatableInterface {
                    return array_find(
                        $this->users,
                        fn (User $user): bool => $user->email === ($credentials['email'] ?? null),
                    );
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
                    // The hash this provider stores is made by the configured hasher, so it is never out of date.
                }

                public function retrieveByRememberToken(
                    int|string $identifier,
                    string $token,
                ): ?AuthenticatableInterface {
                    $user = $this->retrieveById($identifier);

                    return $user?->getRememberToken() === $token ? $user : null;
                }

                public function updateRememberToken(
                    AuthenticatableInterface $user,
                    ?string $token,
                    ?DateTimeImmutable $expiresAt,
                ): void {
                    $user->setRememberToken($token);
                    $user->setRememberTokenExpiresAt($expiresAt);
                }
            }
            PHP,
        'app/package-app/src/AccountController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authentication;

            use Marko\Authentication\Attributes\CurrentUser;
            use Marko\Authentication\AuthManager;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class AccountController
            {
                public function __construct(
                    private AuthManager $authManager,
                ) {}

                #[Post('/login')]
                public function login(
                    Request $request,
                ): Response {
                    $credentials = [
                        'email' => $request->post('email'),
                        'password' => $request->post('password'),
                    ];

                    if ($this->authManager->attempt($credentials)) {
                        return new Response('logged in');
                    }

                    return new Response('invalid credentials', 401);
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

        $guest = $client->get('/me');
        $refused = $client->post('/login', ['email' => 'ada@example.com', 'password' => 'wrong-password']);
        $stillGuest = $client->get('/me');
        $accepted = $client->post('/login', ['email' => 'ada@example.com', 'password' => 'correct-horse']);
        // The next request carries only the session cookie the login response set.
        $signedIn = $client->get('/me');
        $loggedOut = $client->post('/logout');
        $afterLogout = $client->get('/me');

        expect($guest->status())->toBe(401)
            ->and($refused->status())->toBe(401)
            ->and($refused->body())->toBe('invalid credentials')
            ->and($stillGuest->status())->toBe(401)
            ->and($accepted->status())->toBe(200)
            ->and($accepted->body())->toBe('logged in')
            ->and($client->cookies())->toHaveKey('marko_session')
            ->and($signedIn->status())->toBe(200)
            ->and($signedIn->body())->toBe('user 1: ada@example.com')
            ->and($loggedOut->body())->toBe('logged out')
            ->and($afterLogout->status())->toBe(401);
    },
);
