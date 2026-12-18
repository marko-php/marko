<?php

declare(strict_types=1);

use Marko\Authentication\Database\Entity\RememberToken;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\Table;

function rememberTokenTable(): Table
{
    return new SchemaBuilder()->build(new EntityMetadataFactory()->parse(RememberToken::class));
}

it('defines the remember_tokens table db:migrate creates', function (): void {
    $table = rememberTokenTable();
    $columns = [];

    foreach ($table->columns as $column) {
        /** @var Column $column */
        $columns[$column->name] = [$column->type, $column->length, $column->nullable, $column->unique];
    }

    expect($table->name)->toBe('remember_tokens')
        ->and(array_keys($columns))->toBe([
            'id',
            'guard',
            'user_id',
            'selector',
            'validator_hash',
            'expires_at',
            'user_agent',
            'created_at',
        ])
        ->and($columns['guard'])->toBe(['varchar', 100, false, false])
        ->and($columns['user_id'])->toBe(['varchar', 100, false, false])
        ->and($columns['selector'])->toBe(['varchar', 64, false, true])
        ->and($columns['validator_hash'])->toBe(['varchar', 64, false, false])
        ->and($columns['expires_at'][0])->toBe('datetime')
        ->and($columns['expires_at'][2])->toBeFalse()
        ->and($columns['user_agent'][2])->toBeTrue()
        ->and($columns['created_at'][2])->toBeTrue();
});

it('derives the remember token index names', function (): void {
    $indexes = array_map(
        fn (Index $index): array => [$index->name, $index->columns, $index->type->name],
        rememberTokenTable()->indexes,
    );

    expect($indexes)->toBe([['remember_tokens_expires_at_index', ['expires_at'], 'Btree']]);
});

it('leaves the validator hash of a remember token out of json', function (): void {
    $token = new RememberToken();
    $token->id = 1;
    $token->guard = 'web';
    $token->userId = '7';
    $token->selector = 'selector';
    $token->validatorHash = str_repeat('a', 64);
    $token->expiresAt = new DateTimeImmutable('2030-01-01 00:00:00');

    expect(array_keys(json_decode(json_encode($token), true)))
        ->toBe(['id', 'guard', 'userId', 'selector', 'expiresAt', 'userAgent', 'createdAt']);
});
