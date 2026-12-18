<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Entity;

use Marko\AuthenticationToken\Contracts\NewAccessToken;
use Marko\AuthenticationToken\Entity\PersonalAccessToken;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use ReflectionClass;

it('defines PersonalAccessToken entity with table and column attributes', function (): void {
    $reflection = new ReflectionClass(PersonalAccessToken::class);

    // Extends Entity base class
    expect($reflection->getParentClass()->getName())->toBe(Entity::class);

    // Has Table attribute with correct table name
    $tableAttributes = $reflection->getAttributes(Table::class);
    $tableAttribute = $tableAttributes[0]->newInstance();
    expect($tableAttributes)->toHaveCount(1)
        ->and($tableAttribute->name)->toBe('personal_access_tokens');

    // Has id column with primaryKey and autoIncrement
    $idProperty = $reflection->getProperty('id');
    $idColumns = $idProperty->getAttributes(Column::class);
    $idColumn = $idColumns[0]->newInstance();
    expect($idColumns)->toHaveCount(1)
        ->and($idColumn->primaryKey)->toBeTrue()
        ->and($idColumn->autoIncrement)->toBeTrue();

    // Has tokenable_type column
    $tokenableTypeProperty = $reflection->getProperty('tokenableType');
    $tokenableTypeColumns = $tokenableTypeProperty->getAttributes(Column::class);
    $tokenableTypeColumn = $tokenableTypeColumns[0]->newInstance();
    expect($tokenableTypeColumns)->toHaveCount(1)
        ->and($tokenableTypeColumn->name)->toBeNull();

    // Has tokenable_id column
    $tokenableIdProperty = $reflection->getProperty('tokenableId');
    $tokenableIdColumns = $tokenableIdProperty->getAttributes(Column::class);
    $tokenableIdColumn = $tokenableIdColumns[0]->newInstance();
    expect($tokenableIdColumns)->toHaveCount(1)
        ->and($tokenableIdColumn->name)->toBeNull();

    // Has name column
    $nameProperty = $reflection->getProperty('name');
    $nameColumns = $nameProperty->getAttributes(Column::class);
    expect($nameColumns)->toHaveCount(1);

    // Has token_hash column with length 64
    $tokenHashProperty = $reflection->getProperty('tokenHash');
    $tokenHashColumns = $tokenHashProperty->getAttributes(Column::class);
    $tokenHashColumn = $tokenHashColumns[0]->newInstance();
    expect($tokenHashColumns)->toHaveCount(1)
        ->and($tokenHashColumn->name)->toBeNull()
        ->and($tokenHashColumn->length)->toBe(64);

    // Has abilities column (text, nullable)
    $abilitiesProperty = $reflection->getProperty('abilities');
    $abilitiesColumns = $abilitiesProperty->getAttributes(Column::class);
    $abilitiesColumn = $abilitiesColumns[0]->newInstance();
    expect($abilitiesColumns)->toHaveCount(1)
        ->and($abilitiesColumn->type)->toBe('text');

    // Has last_used_at column (nullable)
    $lastUsedAtProperty = $reflection->getProperty('lastUsedAt');
    $lastUsedAtColumns = $lastUsedAtProperty->getAttributes(Column::class);
    $lastUsedAtColumn = $lastUsedAtColumns[0]->newInstance();
    expect($lastUsedAtColumns)->toHaveCount(1)
        ->and($lastUsedAtColumn->name)->toBeNull();

    // Has expires_at column (nullable)
    $expiresAtProperty = $reflection->getProperty('expiresAt');
    $expiresAtColumns = $expiresAtProperty->getAttributes(Column::class);
    $expiresAtColumn = $expiresAtColumns[0]->newInstance();
    expect($expiresAtColumns)->toHaveCount(1)
        ->and($expiresAtColumn->name)->toBeNull();

    // Has created_at column (nullable)
    $createdAtProperty = $reflection->getProperty('createdAt');
    $createdAtColumns = $createdAtProperty->getAttributes(Column::class);
    $createdAtColumn = $createdAtColumns[0]->newInstance();
    expect($createdAtColumns)->toHaveCount(1)
        ->and($createdAtColumn->name)->toBeNull();
});

it('leaves the hash of a personal access token out of json', function (): void {
    $token = new PersonalAccessToken();
    $token->id = 1;
    $token->tokenHash = str_repeat('a', 64);

    $newToken = new NewAccessToken($token, '1|plain-text-token');

    expect(array_keys(json_decode(json_encode($token), true)))
        ->toBe(['id', 'tokenableType', 'tokenableId', 'name', 'abilities', 'lastUsedAt', 'expiresAt', 'createdAt'])
        ->and(json_decode(json_encode($newToken), true))
        ->toHaveKeys(['accessToken', 'plainTextToken'])
        ->and(json_decode(json_encode($newToken), true)['plainTextToken'])->toBe('1|plain-text-token')
        ->and(json_decode(json_encode($newToken), true)['accessToken'])->not->toHaveKey('tokenHash');
});
