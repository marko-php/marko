<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\AuthenticationToken\Service\TokenManager;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        'config/authentication.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'default' => [
                    'guard' => 'api',
                    'provider' => 'users',
                ],
                'guards' => [
                    'api' => [
                        'driver' => 'token',
                        'provider' => 'users',
                    ],
                ],
                'providers' => [
                    'users' => [],
                ],
            ];
            PHP,
        ...packageAppModule(
            'PackageApps\\AuthenticationToken\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Authentication\Contracts\UserProviderInterface;
                use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
                use PackageApps\AuthenticationToken\ConnectionTokenRepository;
                use PackageApps\AuthenticationToken\InMemoryUserProvider;

                return [
                    'bindings' => [
                        UserProviderInterface::class => InMemoryUserProvider::class,
                        TokenRepositoryInterface::class => ConnectionTokenRepository::class,
                    ],
                ];
                PHP,
        ),
        'app/package-app/src/User.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationToken;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;

            readonly class User implements AuthenticatableInterface
            {
                public function __construct(
                    public int $id,
                    public string $email,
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
        'app/package-app/src/InMemoryUserProvider.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationToken;

            use DateTimeImmutable;
            use Marko\Authentication\AuthenticatableInterface;
            use Marko\Authentication\Contracts\UserProviderInterface;
            use SensitiveParameter;

            class InMemoryUserProvider implements UserProviderInterface
            {
                public function retrieveById(
                    int|string $identifier,
                ): ?AuthenticatableInterface {
                    return (int) $identifier === 1 ? new User(1, 'ada@example.com') : null;
                }

                public function retrieveByCredentials(
                    #[SensitiveParameter] array $credentials,
                ): null {
                    return null;
                }

                public function validateCredentials(
                    AuthenticatableInterface $user,
                    #[SensitiveParameter] array $credentials,
                ): bool {
                    return false;
                }

                public function rehashPasswordIfNeeded(
                    AuthenticatableInterface $user,
                    #[SensitiveParameter] array $credentials,
                ): void {}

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
        'app/package-app/src/ConnectionTokenRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationToken;

            use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
            use Marko\AuthenticationToken\Entity\PersonalAccessToken;
            use Marko\Database\Connection\ConnectionInterface;

            /**
             * Reads and writes the personal_access_tokens table, which the package's PersonalAccessToken entity owns.
             */
            readonly class ConnectionTokenRepository implements TokenRepositoryInterface
            {
                public function __construct(
                    private ConnectionInterface $connection,
                ) {}

                public function find(
                    int $id,
                ): ?PersonalAccessToken {
                    return $this->hydrate($this->connection->query('SELECT * FROM personal_access_tokens WHERE id = ?', [$id]));
                }

                public function findByToken(
                    string $tokenHash,
                ): ?PersonalAccessToken {
                    return $this->hydrate(
                        $this->connection->query('SELECT * FROM personal_access_tokens WHERE token_hash = ?', [$tokenHash]),
                    );
                }

                public function create(
                    PersonalAccessToken $token,
                ): PersonalAccessToken {
                    $this->connection->execute(
                        'INSERT INTO personal_access_tokens (tokenable_type, tokenable_id, name, token_hash, abilities, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [
                            $token->tokenableType,
                            $token->tokenableId,
                            $token->name,
                            $token->tokenHash,
                            $token->abilities,
                            $token->expiresAt,
                            $token->createdAt,
                        ],
                    );
                    $token->id = $this->connection->lastInsertId();

                    return $token;
                }

                public function revoke(
                    int $id,
                ): void {
                    $this->connection->execute('DELETE FROM personal_access_tokens WHERE id = ?', [$id]);
                }

                public function revokeAllForUser(
                    string $type,
                    int|string $id,
                ): void {
                    $this->connection->execute(
                        'DELETE FROM personal_access_tokens WHERE tokenable_type = ? AND tokenable_id = ?',
                        [$type, $id],
                    );
                }

                /**
                 * @param list<array<string, mixed>> $rows
                 */
                private function hydrate(
                    array $rows,
                ): ?PersonalAccessToken {
                    if ($rows === []) {
                        return null;
                    }

                    $token = new PersonalAccessToken();
                    $token->id = (int) $rows[0]['id'];
                    $token->tokenableType = (string) $rows[0]['tokenable_type'];
                    $token->tokenableId = (int) $rows[0]['tokenable_id'];
                    $token->name = (string) $rows[0]['name'];
                    $token->tokenHash = (string) $rows[0]['token_hash'];
                    $token->abilities = $rows[0]['abilities'];
                    $token->lastUsedAt = $rows[0]['last_used_at'];
                    $token->expiresAt = $rows[0]['expires_at'];
                    $token->createdAt = $rows[0]['created_at'];

                    return $token;
                }
            }
            PHP,
        'app/package-app/src/ApiController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AuthenticationToken;

            use Marko\Authentication\Attributes\CurrentUser;
            use Marko\Authentication\AuthManager;
            use Marko\Authentication\Middleware\AuthMiddleware;
            use Marko\AuthenticationToken\Guard\TokenGuard;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Middleware;
            use Marko\Routing\Http\Response;

            readonly class ApiController
            {
                public function __construct(
                    private AuthManager $authManager,
                ) {}

                #[Get('/api/me')]
                #[Middleware(AuthMiddleware::class)]
                public function me(
                    #[CurrentUser(guard: 'api')] User $user,
                ): Response {
                    return new Response("user $user->id: $user->email");
                }

                #[Get('/api/abilities')]
                #[Middleware(AuthMiddleware::class)]
                public function abilities(): Response
                {
                    $guard = $this->authManager->guard('api');

                    if (!$guard instanceof TokenGuard) {
                        return new Response('not a token guard', 500);
                    }

                    $read = $guard->hasAbility('posts:read') ? 'yes' : 'no';
                    $write = $guard->hasAbility('posts:write') ? 'yes' : 'no';

                    return new Response("posts:read $read, posts:write $write");
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $user = $app->container->get(UserProviderInterface::class)->retrieveById(1);
        $created = $app->container->get(TokenManager::class)->createToken($user, 'integration', ['posts:read']);
        $plain = $created->plainTextToken;
        $stored = $app->container->get(ConnectionInterface::class)->query(
            'SELECT tokenable_id, name, token_hash, abilities FROM personal_access_tokens',
        );
        $bearer = static fn (string $token): array => ['Authorization' => "Bearer $token"];

        $client = TestClient::forApplication($app);
        $anonymous = $client->get('/api/me');
        $wrong = $client->get('/api/me', headers: $bearer('not-a-token'));
        $accepted = $client->get('/api/me', headers: $bearer($plain));
        $abilities = $client->get('/api/abilities', headers: $bearer($plain));
        $app->container->get(TokenManager::class)->revokeToken($created->accessToken->id);
        $revoked = $client->get('/api/me', headers: $bearer($plain));

        expect($stored)->toBe([
            [
                'tokenable_id' => 1,
                'name' => 'integration',
                'token_hash' => hash('sha256', $plain),
                'abilities' => '["posts:read"]',
            ],
        ])
            ->and($anonymous->status())->toBe(401)
            ->and($anonymous->header('WWW-Authenticate'))->toBe('Bearer')
            ->and($wrong->status())->toBe(401)
            ->and($accepted->status())->toBe(200)
            ->and($accepted->body())->toBe('user 1: ada@example.com')
            ->and($abilities->body())->toBe('posts:read yes, posts:write no')
            ->and($client->cookies())->toBeEmpty()
            ->and($revoked->status())->toBe(401);
    },
);
