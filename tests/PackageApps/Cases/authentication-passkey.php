<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite', 'session-file', 'cache-array', 'hashing'],
    env: [
        'BCRYPT_COST' => '4',
        'PASSKEY_RP_ID' => 'example.com',
        'PASSKEY_RP_NAME' => 'Package App',
        'PASSKEY_ALLOWED_ORIGINS' => 'https://example.com',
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
            'PackageApps\\AuthenticationPasskey\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\UserProviderInterface;
                use PackageApps\AuthenticationPasskey\InMemoryUserProvider;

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

            namespace PackageApps\AuthenticationPasskey;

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

            namespace PackageApps\AuthenticationPasskey;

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
        'app/package-app/src/PasskeyController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationPasskey;

            use Marko\Authentication\Attributes\CurrentUser;
            use Marko\Authentication\AuthManager;
            use Marko\Authentication\Contracts\PasswordConfirmationInterface;
            use Marko\AuthenticationPasskey\Exceptions\PasskeyVerificationException;
            use Marko\AuthenticationPasskey\Service\PasskeyRegistration;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class PasskeyController
            {
                public function __construct(
                    private AuthManager $authManager,
                    private PasswordConfirmationInterface $passwordConfirmation,
                    private PasskeyRegistration $passkeyRegistration,
                ) {}

                #[Post('/sign-in')]
                public function signIn(
                    Request $request,
                ): Response {
                    $credentials = [
                        'email' => $request->post('email'),
                        'password' => $request->post('password'),
                    ];

                    if (!$this->authManager->attempt($credentials)) {
                        return new Response('invalid credentials', 401);
                    }

                    // Signing in clears the confirmation, and a passkey can only be added after a recent one.
                    $this->passwordConfirmation->confirm($this->authManager->user(), (string) $credentials['password']);

                    return new Response('signed in');
                }

                #[Post('/passkeys/options')]
                public function options(
                    #[CurrentUser] ?User $user,
                ): Response {
                    return Response::json($this->passkeyRegistration->creationOptions(
                        userName: $user?->email ?? '',
                        displayName: 'Ada',
                    ));
                }

                #[Post('/passkeys')]
                public function store(
                    Request $request,
                ): Response {
                    try {
                        $passkey = $this->passkeyRegistration->register(
                            credential: (array) $request->json('credential'),
                            name: (string) $request->json('name'),
                        );
                    } catch (PasskeyVerificationException $exception) {
                        return new Response($exception->getReason()->value, 400);
                    }

                    return Response::json(['id' => $passkey->credentialId], 201);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        // What a browser sends back: the PublicKeyCredential JSON, with the client data it signed.
        $answer = static function (string $challenge, string $origin): array {
            $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
            $clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin]);

            return [
                'credential' => [
                    'id' => $encode('credential-1'),
                    'rawId' => $encode('credential-1'),
                    'type' => 'public-key',
                    'response' => [
                        'clientDataJSON' => $encode($clientData),
                        'attestationObject' => $encode('not a CBOR attestation'),
                    ],
                ],
                'name' => 'Laptop',
            ];
        };

        $client = TestClient::forApplication($app);
        $guest = $client->postJson('/passkeys/options');
        $signedIn = $client->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'correct-horse']);

        $client->postJson('/passkeys/options');
        $other = $client->postJson('/passkeys', $answer('b3RoZXItY2hhbGxlbmdl', 'https://example.com'));

        $options = $client->postJson('/passkeys/options');
        $elsewhere = $client->postJson(
            '/passkeys',
            $answer((string) $options->json('challenge'), 'https://evil.example'),
        );

        $options = $client->postJson('/passkeys/options');
        $garbled = $client->postJson(
            '/passkeys',
            $answer((string) $options->json('challenge'), 'https://example.com'),
        );
        $replayed = $client->postJson(
            '/passkeys',
            $answer((string) $options->json('challenge'), 'https://example.com'),
        );
        $stored = $app->container->get(ConnectionInterface::class)->query(
            'SELECT credential_id FROM passkey_credentials',
        );

        expect($guest->status())->toBe(401)
            ->and($signedIn->status())->toBe(200)
            ->and($options->status())->toBe(200)
            ->and($options->json('rp'))->toBe(['id' => 'example.com', 'name' => 'Package App'])
            ->and($options->json('user.name'))->toBe('ada@example.com')
            ->and(strlen((string) $options->json('challenge')))->toBe(43)
            ->and($options->json('excludeCredentials'))->toBeEmpty()
            ->and($options->json('authenticatorSelection.userVerification'))->toBe('required')
            ->and($other->status())->toBe(400)
            ->and($other->body())->toBe('challenge_mismatch')
            ->and($elsewhere->status())->toBe(400)
            ->and($elsewhere->body())->toBe('origin_mismatch')
            ->and($garbled->status())->toBe(400)
            ->and($garbled->body())->toBe('malformed_response')
            ->and($replayed->status())->toBe(400)
            ->and($replayed->body())->toBe('challenge_mismatch')
            ->and($stored)->toBeEmpty();
    },
);
