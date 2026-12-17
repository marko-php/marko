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
            'PackageApps\\Authorization\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\UserProviderInterface;
                use Marko\Authorization\AuthorizableInterface;
                use Marko\Authorization\Contracts\GateInterface;
                use PackageApps\Authorization\Document;
                use PackageApps\Authorization\DocumentPolicy;
                use PackageApps\Authorization\InMemoryUserProvider;
                use PackageApps\Authorization\User;

                return [
                    'bindings' => [
                        UserProviderInterface::class => InMemoryUserProvider::class,
                    ],
                    'singletons' => [
                        UserProviderInterface::class,
                    ],
                    'boot' => function (GateInterface $gate): void {
                        $gate->define(
                            'view-reports',
                            fn (?AuthorizableInterface $user): bool => $user instanceof User
                                && $user->isAdmin,
                        );
                        $gate->policy(Document::class, DocumentPolicy::class);
                    },
                ];
                PHP,
        ),
        'app/package-app/src/User.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authorization;

            use DateTimeImmutable;
            use Marko\Authorization\AuthorizableInterface;

            class User implements AuthorizableInterface
            {
                private ?string $rememberToken = null;

                private ?DateTimeImmutable $rememberTokenExpiresAt = null;

                public function __construct(
                    public readonly int $id,
                    public readonly string $email,
                    private readonly string $password,
                    public readonly bool $isAdmin = false,
                ) {}

                public function can(
                    string $ability,
                    mixed ...$arguments,
                ): bool {
                    return false;
                }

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

            namespace PackageApps\Authorization;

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
                        1 => new User(1, 'ada@example.com', $passwordHasher->hash('correct-horse'), isAdmin: true),
                        2 => new User(2, 'grace@example.com', $passwordHasher->hash('correct-horse')),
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
        'app/package-app/src/Document.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authorization;

            readonly class Document
            {
                public function __construct(
                    public int $id,
                    public int $ownerId,
                ) {}
            }
            PHP,
        'app/package-app/src/DocumentPolicy.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authorization;

            use Marko\Authorization\AuthorizableInterface;

            class DocumentPolicy
            {
                public function create(
                    ?AuthorizableInterface $user,
                    string $documentClass,
                ): bool {
                    return $user !== null;
                }

                public function update(
                    ?AuthorizableInterface $user,
                    Document $document,
                ): bool {
                    return $user !== null
                        && $user->getAuthIdentifier() === $document->ownerId;
                }
            }
            PHP,
        'app/package-app/src/SiteController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Authorization;

            use Marko\Authentication\Attributes\CurrentUser;
            use Marko\Authentication\AuthManager;
            use Marko\Authorization\Attributes\Can;
            use Marko\Authorization\Contracts\GateInterface;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Attributes\Put;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class SiteController
            {
                private const array OWNERS = [1 => 1, 2 => 2];

                public function __construct(
                    private AuthManager $authManager,
                    private GateInterface $gate,
                ) {}

                #[Post('/sign-in')]
                public function signIn(
                    Request $request,
                ): Response {
                    $credentials = [
                        'email' => $request->post('email'),
                        'password' => $request->post('password'),
                    ];

                    return $this->authManager->attempt($credentials)
                        ? new Response('signed in')
                        : new Response('invalid credentials', 401);
                }

                #[Post('/sign-out')]
                public function signOut(): Response
                {
                    $this->authManager->logout();

                    return new Response('signed out');
                }

                #[Get('/reports')]
                #[Can('view-reports')]
                public function reports(
                    #[CurrentUser] User $user,
                ): Response {
                    return new Response("reports for $user->email");
                }

                #[Post('/documents')]
                #[Can(ability: 'create', entityClass: Document::class)]
                public function store(): Response
                {
                    return new Response('document created', 201);
                }

                #[Put('/documents/{id}')]
                public function update(
                    int $id,
                ): Response {
                    $this->gate->authorize('update', new Document($id, self::OWNERS[$id]));

                    return new Response("document $id updated");
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);
        $signIn = static fn (string $email): array => ['email' => $email, 'password' => 'correct-horse'];
        $json = ['Accept' => 'application/json'];

        // Ada owns document 1 and is the only one the 'view-reports' ability lets in.
        $guestReports = $client->get('/reports', headers: $json);
        $client->post('/sign-in', $signIn('ada@example.com'));
        $adaReports = $client->get('/reports', headers: $json);
        $adaOwnDocument = $client->put('/documents/1');
        $adaOthersDocument = $client->put('/documents/2');
        $client->post('/sign-out');

        $client->post('/sign-in', $signIn('grace@example.com'));
        $graceReports = $client->get('/reports', headers: $json);
        $graceOthersDocument = $client->put('/documents/1', headers: $json);
        $graceOwnDocument = $client->put('/documents/2');
        $graceCreates = $client->post('/documents');

        expect($guestReports->status())->toBe(401)
            ->and($adaReports->status())->toBe(200)
            ->and($adaReports->body())->toBe('reports for ada@example.com')
            ->and($adaOwnDocument->body())->toBe('document 1 updated')
            ->and($adaOthersDocument->status())->toBe(403)
            ->and($graceReports->status())->toBe(403)
            ->and($graceReports->json('message'))->toBe('Forbidden.')
            ->and($graceOthersDocument->status())->toBe(403)
            ->and($graceOwnDocument->body())->toBe('document 2 updated')
            ->and($graceCreates->status())->toBe(201);
    },
);
