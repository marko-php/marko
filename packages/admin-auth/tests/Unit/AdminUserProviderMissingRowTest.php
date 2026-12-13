<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Tests\Unit;

use Marko\AdminAuth\AdminUserProvider;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Repository\AdminUserRepository;
use Marko\AdminAuth\Repository\RoleRepository;
use Marko\AdminAuth\Tests\Fixtures\SqlitePermissionConnection;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\PasswordVerifierInterface;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\EntityRowMissingException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeSession;
use SensitiveParameter;

class MissingRowRepositoryFailure extends AdminUserRepository
{
    public function save(
        Entity $entity,
    ): void {
        throw new RepositoryException(message: 'Simulated repository failure');
    }
}

function missingRowConnection(): SqlitePermissionConnection
{
    $connection = new SqlitePermissionConnection();
    $connection->execute(
        'CREATE TABLE admin_users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, '
        . 'password TEXT NOT NULL, name TEXT NOT NULL, remember_token TEXT NULL, '
        . 'remember_token_expires_at TEXT NULL, is_active TEXT NOT NULL DEFAULT \'1\', '
        . 'created_at TEXT NULL, updated_at TEXT NULL)',
    );
    $connection->execute(
        'INSERT INTO admin_users (id, email, password, name, remember_token) VALUES (1, ?, ?, ?, ?)',
        ['admin@example.com', 'hashed', 'Admin', 'stored-token'],
    );

    return $connection;
}

function missingRowProvider(
    SqlitePermissionConnection $connection,
    string $repositoryClass = AdminUserRepository::class,
): AdminUserProvider {
    $metadataFactory = new EntityMetadataFactory();
    $hydrator = new EntityHydrator();

    $hasher = new readonly class () implements PasswordHasherInterface
    {
        public function hash(
            string $password,
        ): string {
            return $password;
        }

        public function verify(
            string $password,
            string $hash,
        ): bool {
            return true;
        }

        public function needsRehash(
            string $hash,
        ): bool {
            return false;
        }

        public function verifyDummy(
            string $password,
        ): void {}
    };

    $verifier = new readonly class () implements PasswordVerifierInterface
    {
        public function verify(
            ?AuthenticatableInterface $user,
            #[SensitiveParameter] string $password,
        ): bool {
            return true;
        }
    };

    return new AdminUserProvider(
        new $repositoryClass($connection, $metadataFactory, $hydrator),
        new RoleRepository($connection, $metadataFactory, $hydrator),
        $hasher,
        $verifier,
    );
}

function missingRowAdmin(
    AdminUserProvider $provider,
): AdminUser {
    $admin = $provider->retrieveById(1);
    assert($admin instanceof AdminUser);

    return $admin;
}

describe('AdminUserProvider when the admin row is gone', function (): void {
    it('logs out an admin whose account was deleted earlier in the request', function (): void {
        $connection = missingRowConnection();
        $provider = missingRowProvider($connection);
        $session = new FakeSession();
        $session->start();
        $guard = new SessionGuard(
            session: $session,
            provider: $provider,
            name: 'admin',
            cookieJar: new FakeCookieJar(),
            tokenManager: new RememberTokenManager(new FakeClock()),
        );
        $guard->login(missingRowAdmin($provider));
        $connection->execute('DELETE FROM admin_users WHERE id = 1');

        $guard->logout();

        expect($guard->check())->toBeFalse()
            ->and($session->get('auth_admin_user_id'))->toBeNull();
    });

    it('ignores a missing admin row when the remember token is cleared', function (): void {
        $connection = missingRowConnection();
        $provider = missingRowProvider($connection);
        $admin = missingRowAdmin($provider);
        $connection->execute('DELETE FROM admin_users WHERE id = 1');

        $provider->updateRememberToken($admin, null, null);

        expect($admin->getRememberToken())->toBeNull();
    });

    it('throws when a remember token is stored for an admin whose row is missing', function (): void {
        $connection = missingRowConnection();
        $provider = missingRowProvider($connection);
        $admin = missingRowAdmin($provider);
        $connection->execute('DELETE FROM admin_users WHERE id = 1');

        expect(fn () => $provider->updateRememberToken($admin, 'new-token', null))
            ->toThrow(EntityRowMissingException::class);
    });

    it('does not ignore other repository errors when the remember token is cleared', function (): void {
        $provider = missingRowProvider(missingRowConnection(), MissingRowRepositoryFailure::class);
        $admin = missingRowAdmin($provider);

        expect(fn () => $provider->updateRememberToken($admin, null, null))
            ->toThrow(RepositoryException::class, 'Simulated repository failure');
    });
});
