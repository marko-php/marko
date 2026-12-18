<?php

declare(strict_types=1);

use Marko\Api\Exceptions\ApiResourceException;
use Marko\Api\Resource\JsonResource;
use Marko\Api\Value\ConditionalValue;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Support\HiddenProperties;
use Marko\Core\Support\JsonEncoder;
use Marko\Pagination\CursorPaginator;
use Marko\Pagination\OffsetPaginator;
use Marko\Routing\Http\Response;

readonly class TestEntity
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
    ) {}
}

class TestSecretJsonResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'id' => $this->resource->id,
            'email' => $this->when(false, $this->resource->email),
            'internal' => $this->missing(),
        ];
    }
}

class TestJsonResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
        ];
    }
}

class TestDatedJsonResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'id' => $this->resource->id,
            'createdAt' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('America/New_York')),
        ];
    }
}

readonly class ArticleJsonFormSubject
{
    public function __construct(
        public string $title,
        public string $slug,
    ) {}
}

class ArticleJsonFormResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'title' => $this->resource->title,
            'slug' => $this->resource->slug,
            'draft' => $this->when(false, true),
            'internal' => $this->missing(),
        ];
    }
}

class ArticleListJsonFormResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'heading' => 'Latest',
            'articles' => $this->resource,
        ];
    }
}

class ArticleTitleJsonFormResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'title' => $this->resource?->title,
        ];
    }
}

class ArticleTypedJsonFormResource extends ArticleJsonFormResource implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['type' => 'article', ...parent::jsonSerialize()];
    }
}

class ArticleLinkedJsonFormResource extends ArticleJsonFormResource
{
    public function resolve(): array
    {
        return [...parent::resolve(), 'url' => '/articles/' . $this->resource->slug];
    }
}

readonly class HiddenResourceAccount implements JsonSerializable
{
    public function __construct(
        public string $name,
        #[Hidden] public string $password,
    ) {}

    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}

class HiddenResourceAccountResource extends JsonResource
{
    public function toArray(): array
    {
        return [
            'name' => $this->resource->name,
            'password' => $this->resource->password,
        ];
    }
}

it('wraps an entity and exposes it via the resource property', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');
    $resource = new TestJsonResource($entity);

    expect($resource->resource)->toBe($entity);
});

it('serializes entity fields to array via toArray method', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');
    $resource = new TestJsonResource($entity);

    expect($resource->toArray())->toBe(['id' => 1, 'name' => 'Alice']);
});

it('includes conditional fields when condition is true', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'id' => $this->resource->id,
                'email' => $this->when(true, $this->resource->email),
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"id":1,"email":"alice@example.com"}}');
});

it('excludes conditional fields when condition is false', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'id' => $this->resource->id,
                'email' => $this->when(false, $this->resource->email),
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"id":1}}');
});

it('omits fields with MissingValue from output array', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'id' => $this->resource->id,
                'secret' => $this->missing(),
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"id":1}}');
});

it('returns JSON Response via toResponse with correct content type', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');
    $resource = new TestJsonResource($entity);

    $response = $resource->toResponse();

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->headers())->toBe(['Content-Type' => 'application/json'])
        ->and($response->body())->toBe('{"data":{"id":1,"name":"Alice"}}');
});

it('resolves a resource to its filtered array via resolve', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    expect(new TestSecretJsonResource($entity)->resolve())->toBe(['id' => 1]);
});

it('omits when(false) fields from a nested resource', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'id' => $this->resource->id,
                'owner' => new TestSecretJsonResource($this->resource),
            ];
        }
    };

    $body = $resource->toResponse()->body();

    expect($body)->toBe('{"data":{"id":1,"owner":{"id":1}}}')
        ->and($body)->not->toContain('alice@example.com')
        ->and($body)->not->toContain('condition');
});

it('omits when(false) fields from a nested resource wrapped in when(true)', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'owner' => $this->when(true, new TestSecretJsonResource($this->resource)),
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"owner":{"id":1}}}');
});

it('filters ConditionalValue and MissingValue inside nested plain arrays', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'profile' => [
                    'name' => $this->resource->name,
                    'email' => $this->when(false, $this->resource->email),
                    'contact' => [
                        'phone' => $this->missing(),
                        'city' => 'Paris',
                    ],
                ],
            ];
        }
    };

    expect($resource->resolve())->toBe([
        'profile' => [
            'name' => 'Alice',
            'contact' => ['city' => 'Paris'],
        ],
    ])->and($resource->toResponse()->body())->not->toContain('alice@example.com');
});

it('re-indexes nested lists after removing hidden entries so they stay JSON arrays', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'tags' => [
                    $this->when(false, 'hidden'),
                    'visible',
                    $this->missing(),
                    'also-visible',
                ],
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"tags":["visible","also-visible"]}}');
});

it('filters resources nested inside plain arrays', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'members' => [
                    new TestSecretJsonResource($this->resource),
                ],
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe('{"data":{"members":[{"id":1}]}}');
});

it('writes the dates of a resource as RFC 3339 strings, also in nested resources', function (): void {
    $entity = new TestEntity(id: 1, name: 'Alice', email: 'alice@example.com');

    $resource = new class ($entity) extends JsonResource
    {
        public function toArray(): array
        {
            return [
                'publishedAt' => new DateTimeImmutable('2026-12-18 14:30:00', new DateTimeZone('UTC')),
                'owner' => new TestDatedJsonResource($this->resource),
            ];
        }
    };

    expect($resource->toResponse()->body())->toBe(
        '{"data":{"publishedAt":"2026-12-18T14:30:00+00:00","owner":{"id":1,"createdAt":"2026-12-18T09:30:00-05:00"}}}',
    );
});

it('encodes a resource as its resolved form', function (): void {
    $resource = new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello'));
    $expected = '{"title":"Hello","slug":"hello"}';

    expect(json_encode($resource))->toBe($expected)
        ->and(JsonEncoder::encode($resource))->toBe($expected)
        ->and(json_encode(JsonEncoder::normalize($resource)))->toBe($expected)
        ->and($resource->toResponse()->body())->toBe('{"data":' . $expected . '}');
});

it('writes resources inside response data in their own form', function (): void {
    $first = new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello'));
    $second = new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'World', slug: 'world'));

    $body = Response::json([
        'article' => $first,
        'articles' => [$first, $second],
        'page' => ['featured' => ['article' => $second]],
    ])->body();

    expect($body)->toBe(
        '{"article":{"title":"Hello","slug":"hello"},'
        . '"articles":[{"title":"Hello","slug":"hello"},{"title":"World","slug":"world"}],'
        . '"page":{"featured":{"article":{"title":"World","slug":"world"}}}}',
    );
});

it('writes the resources of a paginator in their own form', function (): void {
    $items = [
        new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello')),
        new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'World', slug: 'world')),
    ];
    $listed = '[{"title":"Hello","slug":"hello"},{"title":"World","slug":"world"}]';
    $offset = new OffsetPaginator($items, total: 2, perPage: 10, currentPage: 1);
    $cursor = new CursorPaginator($items, perPage: 10);

    expect(Response::json($offset)->body())->toContain('"items":' . $listed)
        ->and(Response::json($offset->toArray())->body())->toContain('"items":' . $listed)
        ->and(Response::json($cursor)->body())->toContain('"items":' . $listed)
        ->and(Response::json($cursor->toArray())->body())->toContain('"items":' . $listed);
});

it('writes a paginator of resources inside another resource in their own form', function (): void {
    $items = [
        new ArticleJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello')),
    ];
    $listed = '"articles":{"items":[{"title":"Hello","slug":"hello"}],';
    $offset = new ArticleListJsonFormResource(new OffsetPaginator($items, total: 1, perPage: 10, currentPage: 1));
    $cursor = new ArticleListJsonFormResource(new CursorPaginator($items, perPage: 10));

    expect(json_encode($offset))->toContain($listed)
        ->and($offset->toResponse()->body())->toContain($listed)
        ->and(json_encode($cursor))->toContain($listed)
        ->and($cursor->toResponse()->body())->toContain($listed);
});

it('encodes a resource that wraps null like its response', function (): void {
    $resource = new ArticleTitleJsonFormResource(null);

    expect(json_encode($resource))->toBe('{"title":null}')
        ->and($resource->toResponse()->body())->toBe('{"data":{"title":null}}');
});

it('lets a resource with its own jsonSerialize build on the resolved form', function (): void {
    $resource = new ArticleTypedJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello'));

    expect(Response::json(['article' => $resource])->body())
        ->toBe('{"article":{"type":"article","title":"Hello","slug":"hello"}}');
});

it('encodes a resource with its own resolve form', function (): void {
    $resource = new ArticleLinkedJsonFormResource(new ArticleJsonFormSubject(title: 'Hello', slug: 'hello'));

    expect(json_encode($resource))->toBe('{"title":"Hello","slug":"hello","url":"\/articles\/hello"}');
});

it('still throws ApiResourceException when a ConditionalValue reaches the encoder', function (): void {
    expect(fn () => Response::json(['email' => new ConditionalValue(false, 'alice@example.com')]))
        ->toThrow(ApiResourceException::class);
});

it('includes a hidden property that a resource reads itself', function (): void {
    $account = new HiddenResourceAccount(name: 'Alice', password: 'secret');
    $resource = new HiddenResourceAccountResource($account);
    $expected = '{"name":"Alice","password":"secret"}';

    expect(json_encode($account, JSON_THROW_ON_ERROR))->toBe('{"name":"Alice"}')
        ->and(json_encode($resource, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and(JsonEncoder::encode($resource))->toBe($expected)
        ->and($resource->toResponse()->body())->toBe('{"data":{"name":"Alice","password":"secret"}}');
});
