<?php

declare(strict_types=1);

use Marko\AdminAuth\Entity\AdminUser;

class PreferredAdminUser extends AdminUser
{
    public string $password;
}

it('leaves the password hash and the remember token of an admin user out of json', function (): void {
    $user = new AdminUser();
    $user->id = 1;
    $user->email = 'admin@example.com';
    $user->password = '$2y$12$hash';
    $user->name = 'Admin';
    $user->rememberToken = 'remember-secret';

    $preferred = new PreferredAdminUser();
    $preferred->id = 1;
    $preferred->email = 'admin@example.com';
    $preferred->password = '$2y$12$hash';
    $preferred->name = 'Admin';
    $preferred->rememberToken = 'remember-secret';

    $expected = ['id', 'email', 'name', 'rememberTokenExpiresAt', 'isActive', 'createdAt', 'updatedAt'];

    expect(array_keys(json_decode(json_encode($user), true)))->toBe($expected)
        ->and(array_keys(json_decode(json_encode($preferred), true)))->toBe($expected);
});
