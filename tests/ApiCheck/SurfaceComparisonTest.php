<?php

declare(strict_types=1);

use Marko\Tools\ApiCheck\BreakingChange;
use Marko\Tools\ApiCheck\SurfaceComparison;
use Marko\Tools\ApiCheck\SurfaceReader;

require_once __DIR__ . '/../../tools/api-check/autoload.php';

/**
 * Compares two sources written without a namespace line, both read in the given namespace.
 *
 * @return list<string> one "symbol message" line per breaking change
 */
function breakingChangesBetween(
    string $before,
    string $after,
    string $namespace = 'Acme',
): array {
    $reader = new SurfaceReader();
    $changes = new SurfaceComparison()->compare(
        $reader->read("<?php\n\nnamespace $namespace;\n\n$before"),
        $reader->read("<?php\n\nnamespace $namespace;\n\n$after"),
    );

    return array_map(fn (BreakingChange $change): string => "$change->symbol $change->message", $changes);
}

it('reports a private constructor added to a class that had none', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Registry {}
            PHP,
        <<<'PHP'
            class Registry
            {
                private function __construct(string $key) {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Registry::__construct() visibility changed from public to private',
    ]);
});

it('reports a public constructor that became private', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Model
            {
                public function __construct() {}
            }
            class Post extends Model
            {
                public function __construct(string $title) {}
            }
            class Registry
            {
                public function __construct(string $key) {}
            }
            PHP,
        <<<'PHP'
            class Model
            {
                public function __construct() {}
            }
            class Post extends Model
            {
                private function __construct() {}
            }
            class Registry
            {
                private function __construct() {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::__construct() visibility changed from public to private',
        'Acme\Registry::__construct() visibility changed from public to private',
    ]);
});

it('does not report a change to a constructor that was and stays private', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Changed
            {
                private function __construct(string $key) {}
            }
            class Deleted
            {
                private function __construct() {}
            }
            class Opened
            {
                private function __construct() {}
            }
            PHP,
        <<<'PHP'
            class Changed
            {
                private function __construct(int $ttl, bool $strict) {}
            }
            class Deleted {}
            class Opened
            {
                public function __construct(string $key) {}
            }
            PHP,
    );

    expect($changes)->toBeEmpty();
});

it('reports a property that became abstract', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            abstract class Post
            {
                public string $slug;
            }
            PHP,
        <<<'PHP'
            abstract class Post
            {
                abstract public string $slug { get; }
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$slug became abstract',
    ]);
});

it('reports an enum case that became a constant', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            enum Status
            {
                case Draft;
                case Live;

                public const Archived = self::Live;
            }
            PHP,
        <<<'PHP'
            enum Status
            {
                case Live;
                case Archived;

                public const Draft = self::Live;
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Status::Archived is now an enum case',
        'Acme\Status::Draft is no longer an enum case',
    ]);
});

it('reports a supertype lost through an internal parent class', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            interface Publishable {}
            interface Dated {}
            /** @internal */
            interface Marker {}
            trait Sluggable {}
            /** @internal */
            class Root implements Marker {}
            /** @internal */
            class Base extends Root implements Publishable, Dated
            {
                use Sluggable;
            }
            class Post extends Base {}
            class News extends Post {}
            class Page extends Base implements Dated {}
            PHP,
        <<<'PHP'
            interface Publishable {}
            interface Dated {}
            /** @internal */
            interface Marker {}
            trait Sluggable {}
            /** @internal */
            class Root implements Marker {}
            /** @internal */
            class Base {}
            class Post extends Base {}
            class News extends Post {}
            class Page extends Base implements Dated {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Page is no longer a subtype of Acme\Publishable',
        'Acme\Post is no longer a subtype of Acme\Dated',
        'Acme\Post is no longer a subtype of Acme\Publishable',
    ]);
});

it('ends on circular inheritance', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Chicken extends Egg
            {
                public function lay(): void {}
            }
            class Egg extends Chicken
            {
                public function hatch(): void {}
            }
            interface Head extends Tail {}
            interface Tail extends Head {}
            PHP,
        <<<'PHP'
            class Chicken extends Egg {}
            class Egg extends Chicken
            {
                public function hatch(): void {}
            }
            interface Head extends Tail {}
            interface Tail extends Head {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Chicken::lay() was removed',
    ]);
});

it('reports a removed class and nothing for an unchanged one', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post
            {
                public function title(): string {}
            }
            class Tag {}
            interface Publishable {}
            PHP,
        <<<'PHP'
            class Post
            {
                public function title(): string {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Publishable was removed',
        'Acme\Tag was removed',
    ]);
});

it('reports a removed public or protected member, but not a private one', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post
            {
                public const string TYPE = 'post';
                public string $title;
                protected int $views;
                private int $secret;

                public function publish(): void {}
                protected function slug(): string {}
                private function cache(): void {}
            }
            enum Status
            {
                case Draft;
                case Live;
            }
            PHP,
        <<<'PHP'
            class Post {}
            enum Status
            {
                case Draft;
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$title was removed',
        'Acme\Post::$views was removed',
        'Acme\Post::TYPE was removed',
        'Acme\Post::publish() was removed',
        'Acme\Post::slug() was removed',
        'Acme\Status::Live was removed',
    ]);
});

it('does not report a member that moved to a parent class or a trait', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Model
            {
                public function delete(): void {}
            }
            class Content extends Model {}
            trait Sluggable {}
            class Post extends Content
            {
                use Sluggable;

                public const string TYPE = 'post';
                public string $title;

                public function save(): void {}
                public function slug(): string {}
            }
            class Page extends Content {}
            PHP,
        <<<'PHP'
            class Model
            {
                public const string TYPE = 'post';

                public function save(): void {}
            }
            class Content extends Model
            {
                public string $title;
            }
            trait Sluggable
            {
                public function slug(): string {}
            }
            class Post extends Content
            {
                use Sluggable;
            }
            class Page extends Content {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Model::delete() was removed',
    ]);
});

it('reports a class that changed kind or became final, abstract or readonly', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Cache
            {
                public function get(): string {}
            }
            enum Level: string {}
            class Money {}
            class Order {}
            readonly class Price {}
            class Tag {}
            final class Unsealed {}
            abstract class Concrete {}
            PHP,
        <<<'PHP'
            interface Cache {}
            enum Level: int {}
            readonly class Money {}
            final class Order {}
            class Price {}
            abstract class Tag {}
            class Unsealed {}
            class Concrete {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache changed from class to interface',
        'Acme\Level changed from enum: string to enum: int',
        'Acme\Money became readonly',
        'Acme\Order became final',
        'Acme\Price is no longer readonly',
        'Acme\Tag became abstract',
    ]);
});

it('reports a class that is no longer a subtype of its parent or interface', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            interface Named {}
            interface Titled extends Named {}
            interface Dated {}
            class Model
            {
                public function delete(): void {}
            }
            class Post extends Model implements \Countable {}
            class Page extends Model {}
            class Article implements Titled {}
            class Event extends Model implements Dated {}
            class Failure extends \Exception {}
            PHP,
        <<<'PHP'
            interface Named {}
            interface Titled {}
            interface Dated {}
            class Model implements Dated
            {
                public function delete(): void {}
            }
            class Post {}
            class Content extends Model {}
            class Page extends Content {}
            class Article implements Titled {}
            class Event extends Model {}
            class Failure extends \RuntimeException {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Failure is no longer a subtype of Exception',
        'Acme\Post is no longer a subtype of Acme\Model',
        'Acme\Post is no longer a subtype of Countable',
        'Acme\Post::delete() was removed',
        'Acme\Titled is no longer a subtype of Acme\Named',
    ]);
});

it('reports narrowed visibility and visibility widened from protected to public', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Model
            {
                protected function boot(): void {}
            }
            class Post extends Model
            {
                public const string TYPE = 'post';
                protected string $title;

                public function publish(): void {}
                protected function slug(): string {}
            }
            PHP,
        <<<'PHP'
            class Model
            {
                protected function boot(): void {}
            }
            class Post extends Model
            {
                protected const string TYPE = 'post';
                public string $title;

                protected function publish(): void {}
                public function slug(): string {}
                public function boot(): void {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$title visibility changed from protected to public',
        'Acme\Post::TYPE visibility changed from public to protected',
        'Acme\Post::boot() visibility changed from protected to public',
        'Acme\Post::publish() visibility changed from public to protected',
        'Acme\Post::slug() visibility changed from protected to public',
    ]);
});

it('reports a member that became static, final or abstract', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            abstract class Post
            {
                public const string TYPE = 'post';
                public static int $count = 0;
                public int $views = 0;
                public string $title;

                public function make(): void {}
                public static function find(): void {}
                public function publish(): void {}
                public function render(): void {}
                final public function save(): void {}
            }
            PHP,
        <<<'PHP'
            abstract class Post
            {
                final public const string TYPE = 'post';
                public int $count = 0;
                public static int $views = 0;
                final public string $title;

                public static function make(): void {}
                public function find(): void {}
                final public function publish(): void {}
                abstract public function render(): void;
                public function save(): void {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$count is no longer static',
        'Acme\Post::$title became final',
        'Acme\Post::$views became static',
        'Acme\Post::TYPE became final',
        'Acme\Post::find() is no longer static',
        'Acme\Post::make() became static',
        'Acme\Post::publish() became final',
        'Acme\Post::render() became abstract',
    ]);
});

it(
    'reports a member added to an interface and an abstract method added to a class, but not a normal method',
    function (): void {
        $changes = breakingChangesBetween(
            <<<'PHP'
            interface Named
            {
                public function name(): string;
            }
            interface Publishable extends Named {}
            abstract class Model {}
            trait Sluggable {}
            class Post {}
            PHP,
            <<<'PHP'
            interface Named
            {
                public function name(): string;
            }
            interface Publishable extends Named
            {
                public const string TYPE = 'post';
                public string $title { get; }

                public function name(): string;
                public function publish(): void;
            }
            abstract class Model
            {
                public const string TYPE = 'model';
                public string $title;
                abstract public string $slug { get; }

                abstract protected function boot(): void;
                public function save(): void {}
            }
            trait Sluggable
            {
                abstract public function source(): string;
            }
            interface Fresh
            {
                public function refresh(): void;
            }
            class Post implements Fresh
            {
                public function refresh(): void {}
            }
            PHP,
        );

        expect($changes)->toBe([
            'Acme\Model::$slug was added as abstract',
            'Acme\Model::boot() was added as abstract',
            'Acme\Publishable::$title was added to the interface',
            'Acme\Publishable::publish() was added to the interface',
            'Acme\Sluggable::source() was added as abstract',
        ]);
    },
);

it('does not report a method added to the query builder interface', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            interface QueryBuilderInterface
            {
                public function get(): array;
                public function count(): int;
            }
            PHP,
        <<<'PHP'
            interface QueryBuilderInterface
            {
                public function get(): array;
                public function first(): ?array;
            }
            PHP,
        'Marko\Database\Query',
    );

    expect($changes)->toBe([
        'Marko\Database\Query\QueryBuilderInterface::count() was removed',
    ]);
});

it('reports an interface that extends another one with new members', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            interface Sized
            {
                public function size(): int;
            }
            interface Named
            {
                public function name(): string;
            }
            interface Publishable {}
            interface Article extends Publishable {}
            interface Printable {}
            interface Poster extends Printable {}
            interface Titled
            {
                public function name(): string;
            }
            interface Tagged {}
            interface Label extends Tagged {}
            abstract class Model
            {
                public function name(): string {}
            }
            class Report {}
            PHP,
        <<<'PHP'
            interface Sized
            {
                public function size(): int;
            }
            interface Named
            {
                public function name(): string;
            }
            interface Timestamped
            {
                public function touch(): void;
            }
            interface Publishable extends Timestamped {}
            interface Article extends Publishable {}
            interface Printable extends \Stringable {}
            interface Poster extends Printable {}
            interface Titled extends Named
            {
                public function name(): string;
            }
            interface Tagged
            {
                public function tag(): string;
            }
            interface Label extends Tagged {}
            abstract class Model implements Sized, Named, \Countable
            {
                public function name(): string {}
            }
            class Report extends \ArrayObject implements Sized {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Model::size() was added as abstract',
        'Acme\Printable now extends Stringable, whose members cannot be checked',
        'Acme\Publishable::touch() was added to the interface',
        'Acme\Tagged::tag() was added to the interface',
    ]);
});

it('reports an added parameter, even an optional one', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Cache
            {
                public function get(string $key): void {}
                public function set(string $key): void {}
            }
            PHP,
        <<<'PHP'
            class Cache
            {
                public function get(string $key, ?int $ttl = null): void {}
                public function set(string $key, int $ttl): void {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache::get() parameter $ttl was added',
        'Acme\Cache::set() parameter $ttl was added',
    ]);
});

it('reports a parameter added to a constructor, unless it is optional and at the end', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Appended
            {
                public function __construct(string $key) {}
            }
            class Spread
            {
                public function __construct(string $key) {}
            }
            class Required
            {
                public function __construct(string $key) {}
            }
            class Inserted
            {
                public function __construct(string $key, int $limit) {}
            }
            class Optional
            {
                public function __construct(string $key, int $limit = 1) {}
            }
            class Base
            {
                public function __construct(string $key) {}
            }
            class Child extends Base {}
            class Sibling extends Base {}
            PHP,
        <<<'PHP'
            class Appended
            {
                public function __construct(string $key, ?int $ttl = null, bool $strict = false) {}
            }
            class Spread
            {
                public function __construct(string $key, string ...$tags) {}
            }
            class Required
            {
                public function __construct(string $key, int $ttl) {}
            }
            class Inserted
            {
                public function __construct(string $key, string $store, int $limit) {}
            }
            class Optional
            {
                public function __construct(string $key, ?string $store = null, int $limit = 1) {}
            }
            class Base
            {
                public function __construct(string $key) {}
            }
            class Child extends Base
            {
                public function __construct(string $key, int $ttl) {}
            }
            class Sibling extends Base
            {
                public function __construct(string $key, int $ttl = 60) {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Child::__construct() parameter $ttl was added',
        'Acme\Inserted::__construct() parameter $store was added',
        'Acme\Optional::__construct() parameter $store was added',
        'Acme\Required::__construct() parameter $ttl was added',
    ]);
});

it('reports a constructor with a required parameter added to a class that had none', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post {}
            class Model {}
            class Child extends Model {}
            class Page {}
            class Failure extends \Exception {}
            interface Contract {}
            abstract class Driver {}
            class Hidden {}
            PHP,
        <<<'PHP'
            class Post
            {
                public function __construct(string $key, int $ttl = 60) {}
            }
            class Model
            {
                public function __construct(string $key) {}
            }
            class Child extends Model {}
            class Content
            {
                public function __construct(string $slug) {}
            }
            class Page extends Content {}
            class Failure extends \Exception
            {
                public function __construct(string $reason) {}
            }
            interface Contract
            {
                public function __construct(string $key);
            }
            abstract class Driver
            {
                abstract public function __construct(string $key);
            }
            class Hidden
            {
                /** @internal */
                public function __construct(string $key) {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Contract::__construct() was added to the interface',
        'Acme\Driver::__construct() was added as abstract',
        'Acme\Failure::__construct() parameter $reason was added',
        'Acme\Model::__construct() parameter $key was added',
        'Acme\Page::__construct() parameter $slug was added',
        'Acme\Post::__construct() parameter $key was added',
    ]);
});

it('does not report a constructor with only optional parameters added to a class that had none', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post {}
            class Tag {}
            class Page {}
            PHP,
        <<<'PHP'
            class Post
            {
                public function __construct(string $key = '', ?int $ttl = null) {}
            }
            class Tag
            {
                public function __construct(string ...$names) {}
            }
            class Page
            {
                public function __construct() {}
            }
            PHP,
    );

    expect($changes)->toBeEmpty();
});

it('reports an optional parameter added to an abstract constructor', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            abstract class Model
            {
                abstract public function __construct(string $key);
            }
            abstract class Driver
            {
                abstract public function __construct(string $path);
            }
            PHP,
        <<<'PHP'
            abstract class Model
            {
                abstract public function __construct(string $key, int $ttl = 60);
            }
            abstract class Driver
            {
                abstract public function __construct(string $path = '');
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Driver::__construct() parameter $path gained a default',
        'Acme\Model::__construct() parameter $ttl was added',
    ]);
});

it('reports an optional parameter added to a constructor declared in an interface', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            interface Contract
            {
                public function __construct(string $key);
            }
            PHP,
        <<<'PHP'
            interface Contract
            {
                public function __construct(string $key, int $ttl = 60);
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Contract::__construct() parameter $ttl was added',
    ]);
});

it('reports a removed parameter and a renamed parameter', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Cache
            {
                public function clear(string $prefix, bool $force): void {}
                public function forget(string $store, string $key): void {}
                public function get(string $key): void {}
                public function put(string $key, int $ttl): void {}
            }
            class Store
            {
                public function __construct(string $path = '') {}
            }
            PHP,
        <<<'PHP'
            class Cache
            {
                public function clear(string $prefix): void {}
                public function forget(string $key): void {}
                public function get(string $name): void {}
                public function put(int $ttl, string $key): void {}
            }
            class Store
            {
                public function __construct(string $directory = '') {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache::clear() parameter $force was removed',
        'Acme\Cache::forget() parameter $store was removed',
        'Acme\Cache::get() parameter $key was renamed to $name',
        'Acme\Cache::put() parameters were reordered',
        'Acme\Store::__construct() parameter $path was renamed to $directory',
    ]);
});

it('reports a changed parameter type and a changed return type', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Env
            {
                public static function int(string $key, int $default, ?int $min, ?int $max): int {}
            }
            class Cache
            {
                public function get($key): string {}
                public function set(string $key, int $ttl) {}
                public function forget(int|string $key): void {}
            }
            PHP,
        <<<'PHP'
            class Env
            {
                public static function int(string $key, int $default, ?Range $range): int {}
            }
            class Cache
            {
                public function get(string $key): ?string {}
                public function set(string $key, ?int $ttl): void {}
                public function forget(string|int $key): void {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache::get() parameter $key changed type from none to string',
        'Acme\Cache::get() return type changed from string to ?string',
        'Acme\Cache::set() parameter $ttl changed type from int to ?int',
        'Acme\Cache::set() return type changed from none to void',
        'Acme\Env::int() parameter $max was removed',
        'Acme\Env::int() parameter $min changed type from ?int to ?Acme\Range',
        'Acme\Env::int() parameter $min was renamed to $range',
    ]);
});

it('reports a parameter whose default, by-reference or variadic flag changed', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Cache
            {
                public function add(string $key, int $ttl): void {}
                public function get(string $key, int $ttl = 60): void {}
                public function fill(array &$values, array $keys): void {}
                public function tag(string ...$tags): void {}
                public function untag(string $tags): void {}
            }
            PHP,
        <<<'PHP'
            class Cache
            {
                public function add(string $key, int $ttl = 60): void {}
                public function get(string $key, int $ttl): void {}
                public function fill(array $values, array &$keys): void {}
                public function tag(string $tags): void {}
                public function untag(string ...$tags): void {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache::add() parameter $ttl gained a default',
        'Acme\Cache::fill() parameter $keys is now by reference',
        'Acme\Cache::fill() parameter $values is no longer by reference',
        'Acme\Cache::get() parameter $ttl lost its default',
        'Acme\Cache::tag() parameter $tags is no longer variadic',
        'Acme\Cache::untag() parameter $tags became variadic',
    ]);
});

it('does not report a constructor parameter that gained a default', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Cache
            {
                public function __construct(string $path, int $ttl) {}
            }
            class Store
            {
                public function __construct(string $path = '') {}
            }
            PHP,
        <<<'PHP'
            class Cache
            {
                public function __construct(string $path, int $ttl = 60) {}
            }
            class Store
            {
                public function __construct(string $path) {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Store::__construct() parameter $path lost its default',
    ]);
});

it('reports a changed property type and a changed constant type', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post
            {
                public const string TYPE = 'post';
                public const LIMIT = 10;
                public string $title;
                protected $slug;

                public function __construct(public int $views = 0) {}
            }
            PHP,
        <<<'PHP'
            class Post
            {
                public const int TYPE = 1;
                public const int LIMIT = 10;
                public ?string $title;
                protected string $slug;

                public function __construct(public int $views = 0) {}
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$slug type changed from none to string',
        'Acme\Post::$title type changed from string to ?string',
        'Acme\Post::LIMIT type changed from none to int',
        'Acme\Post::TYPE type changed from string to int',
    ]);
});

it('reports a property that became readonly or can no longer be set publicly', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Post
            {
                public readonly string $id;
                public string $author;
                public string $slug;
                public string $title;
                public int $views;
                protected int $likes;
                public protected(set) int $shares;
                public string $body;
            }
            PHP,
        <<<'PHP'
            class Post
            {
                public string $id;
                public readonly string $author;
                public private(set) string $slug;
                public protected(set) string $title;
                protected int $views;
                protected private(set) int $likes;
                public int $shares;
                public string $body;
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Post::$author became readonly',
        'Acme\Post::$id is no longer readonly',
        'Acme\Post::$likes set visibility narrowed from protected to private',
        'Acme\Post::$slug set visibility narrowed from public to private',
        'Acme\Post::$title set visibility narrowed from public to protected',
        'Acme\Post::$views visibility changed from public to protected',
    ]);
});

it('reports a class that became readonly once, not again for each property', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            class Money
            {
                public int $amount;

                public function __construct(protected string $currency) {}
            }
            readonly class Price
            {
                public int $amount;
            }
            PHP,
        <<<'PHP'
            readonly class Money
            {
                public string $amount;

                public function __construct(protected string $currency) {}
            }
            class Price
            {
                public int $amount;
            }
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Money became readonly',
        'Acme\Money::$amount type changed from int to string',
        'Acme\Price is no longer readonly',
    ]);
});

it('does not check a symbol that was @internal, and reports one that became @internal', function (): void {
    $changes = breakingChangesBetween(
        <<<'PHP'
            /** @internal */
            class Removed {}
            /** @internal */
            class Changed
            {
                public function run(): void {}
            }
            class Post
            {
                /** @internal */
                public function debug(): void {}

                /** @internal */
                public function trace(): void {}

                public function publish(): void {}
            }
            class Page extends Post {}
            class Cache
            {
                public function get(): void {}
            }
            /** @internal */
            class Base
            {
                public function boot(): void {}
                public function reset(): void {}
            }
            class Model extends Base {}
            /** @internal */
            interface Contract {}
            interface Driver extends Contract {}
            class Shared
            {
                public function share(): void {}
            }
            class Feed extends Shared {}
            PHP,
        <<<'PHP'
            /** @internal */
            final class Changed {}
            class Post
            {
                protected function trace(): void {}

                /** @internal */
                protected function publish(): void {}
            }
            class Page extends Post {}
            /** @internal */
            final class Cache {}
            /** @internal */
            class Base
            {
                public static function reset(): void {}
            }
            class Model extends Base {}
            /** @internal */
            interface Contract
            {
                public function connect(): void;
            }
            interface Driver extends Contract {}
            /** @internal */
            class Shared {}
            class Feed extends Shared {}
            PHP,
    );

    expect($changes)->toBe([
        'Acme\Cache is now @internal',
        'Acme\Driver::connect() was added to the interface',
        'Acme\Feed::share() was removed',
        'Acme\Model::boot() was removed',
        'Acme\Model::reset() became static',
        'Acme\Post::publish() is now @internal',
        'Acme\Shared is now @internal',
    ]);
});
