<?php

declare(strict_types=1);

use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Repository\ReadState;
use Marko\Pagination\Contracts\PaginatorInterface;

test('it defines paginate and latest and no unlimited list on the repository interface', function (): void {
    $reflection = new ReflectionClass(NotificationRepositoryInterface::class);

    expect($reflection->isInterface())->toBeTrue()
        ->and($reflection->hasMethod('forNotifiable'))->toBeFalse()
        ->and($reflection->hasMethod('unread'))->toBeFalse();

    $paginate = $reflection->getMethod('paginate');
    $params = $paginate->getParameters();
    expect($paginate->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(5)
        ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
        ->and($params[1]->getType()?->getName())->toBe('int')
        ->and($params[1]->getDefaultValue())->toBe(1)
        ->and($params[2]->getType()?->allowsNull())->toBeTrue()
        ->and($params[2]->getDefaultValue())->toBeNull()
        ->and($params[3]->getType()?->getName())->toBe(ReadState::class)
        ->and($params[3]->getDefaultValue())->toBe(ReadState::All)
        ->and($params[4]->getType()?->allowsNull())->toBeTrue()
        ->and($params[4]->getDefaultValue())->toBeNull()
        ->and($paginate->getReturnType()?->getName())->toBe(PaginatorInterface::class);

    $latest = $reflection->getMethod('latest');
    $params = $latest->getParameters();
    expect($latest->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(4)
        ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
        ->and($params[1]->getType()?->getName())->toBe('int')
        ->and($params[1]->isDefaultValueAvailable())->toBeFalse()
        ->and($params[2]->getType()?->getName())->toBe(ReadState::class)
        ->and($params[2]->getDefaultValue())->toBe(ReadState::All)
        ->and($params[3]->getType()?->allowsNull())->toBeTrue()
        ->and($params[3]->getDefaultValue())->toBeNull()
        ->and($latest->getReturnType()?->getName())->toBe('array');
});

test('it defines NotificationRepositoryInterface with markAsRead and markAllAsRead methods', function (): void {
    $reflection = new ReflectionClass(NotificationRepositoryInterface::class);

    // markAsRead
    $markAsRead = $reflection->getMethod('markAsRead');
    $params = $markAsRead->getParameters();
    expect($markAsRead->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(1)
        ->and($params[0]->getType()?->getName())->toBe('string')
        ->and($markAsRead->getReturnType()?->getName())->toBe('void');

    // markAllAsRead
    $markAllAsRead = $reflection->getMethod('markAllAsRead');
    $params = $markAllAsRead->getParameters();
    expect($markAllAsRead->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(1)
        ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
        ->and($markAllAsRead->getReturnType()?->getName())->toBe('void');
});

test('it defines NotificationRepositoryInterface with delete, deleteAll, and unreadCount methods', function (): void {
    $reflection = new ReflectionClass(NotificationRepositoryInterface::class);

    // delete
    $delete = $reflection->getMethod('delete');
    $params = $delete->getParameters();
    expect($delete->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(1)
        ->and($params[0]->getType()?->getName())->toBe('string')
        ->and($delete->getReturnType()?->getName())->toBe('void');

    // deleteAll
    $deleteAll = $reflection->getMethod('deleteAll');
    $params = $deleteAll->getParameters();
    expect($deleteAll->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(1)
        ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
        ->and($deleteAll->getReturnType()?->getName())->toBe('void');

    // unreadCount
    $unreadCount = $reflection->getMethod('unreadCount');
    $params = $unreadCount->getParameters();
    expect($unreadCount->isPublic())->toBeTrue()
        ->and($params)->toHaveCount(2)
        ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
        ->and($params[1]->getType()?->allowsNull())->toBeTrue()
        ->and($params[1]->getDefaultValue())->toBeNull()
        ->and($unreadCount->getReturnType()?->getName())->toBe('int');
});

test('it defines owner-scoped markAsReadFor and deleteFor methods', function (): void {
    $reflection = new ReflectionClass(NotificationRepositoryInterface::class);

    foreach (['markAsReadFor', 'deleteFor'] as $name) {
        $method = $reflection->getMethod($name);
        $params = $method->getParameters();

        expect($method->isPublic())->toBeTrue()
            ->and($params)->toHaveCount(2)
            ->and($params[0]->getType()?->getName())->toBe(NotifiableInterface::class)
            ->and($params[1]->getType()?->getName())->toBe('string')
            ->and($method->getReturnType()?->getName())->toBe('bool');
    }
})->issue(422);
