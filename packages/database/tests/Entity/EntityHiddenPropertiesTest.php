<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Entity;

use DateTimeImmutable;
use JsonException;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Exceptions\UnencodableValueException;
use Marko\Core\Support\JsonEncoder;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityCollection;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use ReflectionClass;

class HiddenJsonUser extends Entity
{
    public int $id;

    public string $name;

    #[Hidden]
    public string $password;
}

class HiddenJsonPost extends Entity
{
    public int $id;

    public HiddenJsonUser $author;

    public EntityCollection $reviewers;
}

#[Table('hidden_json_staff', extends: HiddenJsonUser::class)]
class HiddenJsonStaff extends Entity
{
    #[Column]
    public string $badge;

    #[Column]
    #[Hidden]
    public string $pin;
}

class HiddenJsonVault extends Entity
{
    #[Column]
    public string $label = 'main';

    #[Column]
    #[Encrypted]
    public string $shown = 'sealed-a';

    #[Column]
    #[Encrypted]
    #[Hidden]
    public string $secret = 'sealed-b';
}

#[Table('hidden_json_private')]
class HiddenJsonPrivate extends Entity
{
    #[Column(primaryKey: true)]
    public int $id;

    /** @noinspection PhpUnused - Misplaced on purpose */
    #[Column]
    #[Hidden]
    private string $secret = 'x';
}

#[Table('hidden_json_static')]
class HiddenJsonStatic extends Entity
{
    #[Column(primaryKey: true)]
    public int $id;

    /** @noinspection PhpUnused - Misplaced on purpose */
    #[Hidden]
    public static string $secret = 'x';
}

class HiddenJsonPlain extends Entity
{
    public int $id;

    public string $name;

    /** @noinspection PhpUnused - Never in json */
    protected string $note = 'staff only';

    /** @noinspection PhpUnused - Never in json */
    private string $digest = 'x1y2';

    public DateTimeImmutable $createdAt;

    public EntityCollection $items;
}

class HiddenJsonSealed extends Entity
{
    /** @noinspection PhpUnused - Never in json */
    protected string $note = 'staff only';

    /** @noinspection PhpUnused - Never in json */
    private string $digest = 'x1y2';
}

class HiddenJsonOnlyHidden extends Entity
{
    #[Hidden]
    public string $password = 'x1y2';
}

class HiddenJsonLinked extends Entity
{
    public int $id;

    public ?HiddenJsonLinked $other = null;
}

class HiddenJsonCustom extends Entity
{
    public int $id = 1;

    #[Hidden]
    public string $secret = 'chosen';

    /**
     * @return array<string, int|string>
     */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'secret' => $this->secret, 'kind' => 'custom'];
    }
}

enum HiddenJsonLevel: string
{
    case Member = 'member';
    case Admin = 'admin';
}

#[Table('hidden_json_accounts')]
class HiddenJsonAccount extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;

    #[Column]
    #[Hidden]
    public string $password;

    #[Column]
    #[Hidden]
    public HiddenJsonLevel $level;
}

function hiddenJsonPlain(
    int $id = 1,
    string $name = 'Alice',
): HiddenJsonPlain {
    $plain = new HiddenJsonPlain();
    $plain->id = $id;
    $plain->name = $name;

    return $plain;
}

function hiddenJsonUser(): HiddenJsonUser
{
    $user = new HiddenJsonUser();
    $user->id = 1;
    $user->name = 'Alice';
    $user->password = 'x1y2';

    return $user;
}

function hiddenJsonEncode(
    string $encoder,
    mixed $value,
): string {
    return $encoder === 'json_encode'
        ? json_encode($value, JSON_THROW_ON_ERROR)
        : JsonEncoder::encode($value);
}

/**
 * The JSON text, or the message of the exception that stopped the encoding.
 */
function hiddenJsonOutcome(
    string $encoder,
    mixed $value,
): string {
    try {
        return hiddenJsonEncode($encoder, $value);
    } catch (JsonException $exception) {
        return $exception->getMessage();
    }
}

describe('hidden properties in JSON', function (): void {
    it('leaves a hidden property out of the json of an entity', function (
        string $encoder,
        callable $place,
        string $expected,
    ): void {
        expect(hiddenJsonEncode($encoder, $place()))->toBe($expected);
    })->with([
        'json_encode',
        'JsonEncoder',
    ])->with([
        'the entity' => [
            fn (): HiddenJsonUser => hiddenJsonUser(),
            '{"id":1,"name":"Alice"}',
        ],
        'a collection' => [
            fn (): EntityCollection => new EntityCollection([hiddenJsonUser()]),
            '[{"id":1,"name":"Alice"}]',
        ],
        'a loaded single relation' => [
            function (): HiddenJsonPost {
                $post = new HiddenJsonPost();
                $post->id = 5;
                $post->author = hiddenJsonUser();

                return $post;
            },
            '{"id":5,"author":{"id":1,"name":"Alice"}}',
        ],
        'a loaded collection relation' => [
            function (): HiddenJsonPost {
                $post = new HiddenJsonPost();
                $post->id = 5;
                $post->reviewers = new EntityCollection([hiddenJsonUser()]);

                return $post;
            },
            '{"id":5,"reviewers":[{"id":1,"name":"Alice"}]}',
        ],
        'an extender entity' => [
            function (): HiddenJsonStaff {
                $staff = new HiddenJsonStaff();
                $staff->badge = 'B-7';
                $staff->pin = '4321';

                return $staff;
            },
            '{"badge":"B-7"}',
        ],
    ]);

    it('leaves a hidden property out with an encrypted column', function (string $encoder): void {
        expect(hiddenJsonEncode($encoder, new HiddenJsonVault()))->toBe('{"label":"main","shown":"sealed-a"}');
    })->with([
        'json_encode',
        'JsonEncoder',
    ]);

    it('throws when the metadata of an entity with a misplaced hidden attribute is parsed', function (
        string $entityClass,
        string $message,
    ): void {
        try {
            new EntityMetadataFactory()->parse($entityClass);
            $thrown = null;
        } catch (HiddenPropertyException $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(HiddenPropertyException::class)
            ->and($thrown?->getMessage())->toBe($message);
    })->with([
        'private' => [
            HiddenJsonPrivate::class,
            '#[Hidden] on ' . HiddenJsonPrivate::class . '::$secret has no effect, because JSON never contains a non-public property',
        ],
        'static' => [
            HiddenJsonStatic::class,
            '#[Hidden] on ' . HiddenJsonStatic::class . '::$secret has no effect, because JSON never contains a static property',
        ],
    ]);

    it('writes an entity without hidden properties as before', function (
        callable $entity,
        string $jsonEncode,
        string $jsonEncoder,
    ): void {
        expect(hiddenJsonOutcome('json_encode', $entity()))->toBe($jsonEncode)
            ->and(hiddenJsonOutcome('JsonEncoder', $entity()))->toBe($jsonEncoder);
    })->with([
        'nothing set' => [
            fn (): HiddenJsonPlain => new HiddenJsonPlain(),
            '{}',
            '{}',
        ],
        'protected and private properties' => [
            fn (): HiddenJsonPlain => hiddenJsonPlain(),
            '{"id":1,"name":"Alice"}',
            '{"id":1,"name":"Alice"}',
        ],
        'a relation that was not loaded' => [
            fn (): HiddenJsonPlain => hiddenJsonPlain(id: 2, name: 'Bob'),
            '{"id":2,"name":"Bob"}',
            '{"id":2,"name":"Bob"}',
        ],
        'dates' => [
            function (): HiddenJsonPlain {
                $plain = hiddenJsonPlain();
                $plain->createdAt = new DateTimeImmutable('2026-12-18T09:30:00-05:00');

                return $plain;
            },
            '{"id":1,"name":"Alice","createdAt":{"date":"2026-12-18 09:30:00.000000","timezone_type":1,"timezone":"-05:00"}}',
            '{"id":1,"name":"Alice","createdAt":"2026-12-18T09:30:00-05:00"}',
        ],
        'a lazy ghost' => [
            fn (): HiddenJsonPlain => new ReflectionClass(HiddenJsonPlain::class)->newLazyGhost(
                static function (HiddenJsonPlain $plain): void {
                    $plain->id = 3;
                    $plain->name = 'Lazy';
                },
            ),
            '{"id":3,"name":"Lazy"}',
            '{"id":3,"name":"Lazy"}',
        ],
        'a lazy proxy' => [
            fn (): HiddenJsonPlain => new ReflectionClass(HiddenJsonPlain::class)->newLazyProxy(
                static fn (): HiddenJsonPlain => hiddenJsonPlain(id: 4, name: 'Proxy'),
            ),
            '{"id":4,"name":"Proxy"}',
            '{"id":4,"name":"Proxy"}',
        ],
        'two entities that refer to each other' => [
            function (): HiddenJsonLinked {
                $first = new HiddenJsonLinked();
                $first->id = 1;
                $second = new HiddenJsonLinked();
                $second->id = 2;
                $first->other = $second;
                $second->other = $first;

                return $first;
            },
            'Recursion detected',
            'Recursion detected',
        ],
    ]);

    it('throws for an entity whose properties are all private or protected', function (): void {
        $exception = null;

        try {
            JsonEncoder::encode(['reviewers' => [new HiddenJsonSealed()]]);
        } catch (UnencodableValueException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(UnencodableValueException::class)
            ->and($exception?->getMessage())->toBe(
                HiddenJsonSealed::class . ' cannot be written as JSON, at reviewers[0]',
            );
    });

    it('writes an empty object for an entity with only hidden values', function (string $encoder): void {
        expect(hiddenJsonEncode($encoder, new HiddenJsonOnlyHidden()))->toBe('{}');
    })->with([
        'json_encode',
        'JsonEncoder',
    ]);

    it('lets an entity with its own jsonSerialize keep its form', function (string $encoder): void {
        expect(hiddenJsonEncode($encoder, new HiddenJsonCustom()))->toBe('{"id":1,"secret":"chosen","kind":"custom"}');
    })->with([
        'json_encode',
        'JsonEncoder',
    ]);

    it('hydrates, casts, extracts and detects changes of a hidden property as of any other', function (): void {
        $metadata = new EntityMetadataFactory()->parse(HiddenJsonAccount::class);
        $hydrator = new EntityHydrator();

        $account = $hydrator->hydrate(
            HiddenJsonAccount::class,
            ['id' => 1, 'name' => 'Alice', 'password' => 'x1y2', 'level' => 'admin'],
            $metadata,
        );
        $hydrated = [$account->password, $account->level, $hydrator->getDirtyProperties($account, $metadata)];
        $account->password = 'z9';
        $account->level = HiddenJsonLevel::Member;

        expect($hydrated)->toBe(['x1y2', HiddenJsonLevel::Admin, []])
            ->and($hydrator->getDirtyProperties($account, $metadata))->toBe(['password', 'level'])
            ->and($hydrator->extract($account, $metadata))->toBe([
                'id' => 1,
                'name' => 'Alice',
                'password' => 'z9',
                'level' => 'member',
            ])
            ->and(json_encode($account, JSON_THROW_ON_ERROR))->toBe('{"id":1,"name":"Alice"}');
    });

    it('keeps a hidden property when an entity is serialized and unserialized', function (): void {
        $restored = unserialize(serialize(hiddenJsonUser()));

        expect($restored)->toBeInstanceOf(HiddenJsonUser::class)
            ->and($restored->password)->toBe('x1y2')
            ->and($restored->name)->toBe('Alice')
            ->and(json_encode($restored, JSON_THROW_ON_ERROR))->toBe('{"id":1,"name":"Alice"}');
    });
});
