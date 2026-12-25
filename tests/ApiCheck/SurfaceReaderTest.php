<?php

declare(strict_types=1);

use Marko\Tools\ApiCheck\ClassSurface;
use Marko\Tools\ApiCheck\ConstantSurface;
use Marko\Tools\ApiCheck\MethodSurface;
use Marko\Tools\ApiCheck\ParameterSurface;
use Marko\Tools\ApiCheck\PropertySurface;
use Marko\Tools\ApiCheck\SourceParseException;
use Marko\Tools\ApiCheck\SurfaceReader;
use Marko\Tools\ApiCheck\Visibility;

require_once __DIR__ . '/../../tools/api-check/autoload.php';

it('reads a class with its name, parent, interfaces and traits as fully qualified names', function (): void {
    $classes = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme\Blog;

        use Acme\Support\Loggable;
        use Countable as Countable_;

        if (true) {
            class Post extends Model implements Countable_, \Stringable
            {
                use Loggable;

                public function make(): object
                {
                    return new class () {};
                }
            }
        }
        PHP);

    expect($classes)->toHaveCount(1)
        ->and($classes[0])->toBeInstanceOf(ClassSurface::class)
        ->and($classes[0]->name)->toBe('Acme\Blog\Post')
        ->and($classes[0]->parent)->toBe('Acme\Blog\Model')
        ->and($classes[0]->interfaces)->toBe(['Countable', 'Stringable'])
        ->and($classes[0]->traits)->toBe(['Acme\Support\Loggable']);
});

it('reads the public and protected methods of a class and leaves out the private ones', function (): void {
    $methods = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        abstract class Post
        {
            public function title(
                array $lines,
            ): string {
                return $lines |> array_map(trim(?), ?) |> implode(?);
            }

            final protected static function make(): static {}

            abstract function slug();

            private function secret(): void {}
        }
        PHP)[0]->methods;

    expect(array_keys($methods))->toBe(['title', 'make', 'slug'])
        ->and($methods['title']->name)->toBe('title')
        ->and($methods['title']->visibility)->toBe(Visibility::Public)
        ->and($methods['title']->static)->toBeFalse()
        ->and($methods['title']->final)->toBeFalse()
        ->and($methods['title']->abstract)->toBeFalse()
        ->and($methods['title']->returnType)->toBe('string')
        ->and($methods['make']->visibility)->toBe(Visibility::Protected)
        ->and($methods['make']->static)->toBeTrue()
        ->and($methods['make']->final)->toBeTrue()
        ->and($methods['make']->returnType)->toBe('static')
        ->and($methods['slug']->visibility)->toBe(Visibility::Public)
        ->and($methods['slug']->abstract)->toBeTrue()
        ->and($methods['slug']->returnType)->toBeNull();
});

it('reads a method\'s parameters with name, type, default, variadic and by-reference', function (): void {
    $parameters = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        class Post
        {
            public function tag(Tag $tag, array &$seen, $weight = null, string ...$names): void {}
        }
        PHP)[0]->methods['tag']->parameters;

    expect(array_map(fn (ParameterSurface $parameter): array => [
        $parameter->name,
        $parameter->type,
        $parameter->hasDefault,
        $parameter->variadic,
        $parameter->byReference,
    ], $parameters))->toBe([
        ['tag', 'Acme\Tag', false, false, false],
        ['seen', 'array', false, false, true],
        ['weight', null, true, false, false],
        ['names', 'string', false, true, false],
    ]);
});

it('reads nullable and union types in one normal form', function (): void {
    $method = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        class Post
        {
            public function tag(
                ?Tag $a,
                Tag|null $b,
                NULL|Tag $c,
                string|int $d,
                int|null|string $e,
                Zed&Alpha $f,
                (Zed&Alpha)|null $g,
                Int $h,
                self|parent $i,
            ): null|int {}
        }
        PHP)[0]->methods['tag'];

    expect(array_map(fn (ParameterSurface $parameter): ?string => $parameter->type, $method->parameters))->toBe([
        '?Acme\Tag',
        '?Acme\Tag',
        '?Acme\Tag',
        'int|string',
        'int|null|string',
        'Acme\Alpha&Acme\Zed',
        '(Acme\Alpha&Acme\Zed)|null',
        'int',
        'parent|self',
    ])
        ->and($method->returnType)->toBe('?int');
});

it('reads public and protected properties, including promoted and readonly ones', function (): void {
    $classes = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        abstract class Post
        {
            public ?string $title = null, $slug = null;
            protected static int $count = 0;
            public private(set) array $tags = [];
            final public string $summary { get => ''; }
            abstract protected string $body { get; }
            private string $secret = '';

            public function __construct(
                public readonly int $id = 0,
                protected(set) string $state = '',
                private string $token = '',
                string $plain = '',
            ) {}
        }

        readonly class Money
        {
            public int $amount;

            public function __construct(protected string $currency = 'EUR') {}
        }
        PHP);

    $describe = fn (PropertySurface $property): array => [
        $property->name,
        $property->visibility->value,
        $property->setVisibility->value,
        $property->type,
        implode(' ', array_keys(array_filter([
            'static' => $property->static,
            'final' => $property->final,
            'abstract' => $property->abstract,
            'readonly' => $property->readonly,
        ]))),
    ];

    expect(array_keys($classes[0]->properties))
        ->toBe(['title', 'slug', 'count', 'tags', 'summary', 'body', 'id', 'state'])
        ->and(array_values(array_map($describe, $classes[0]->properties)))->toBe([
            ['title', 'public', 'public', '?string', ''],
            ['slug', 'public', 'public', '?string', ''],
            ['count', 'protected', 'protected', 'int', 'static'],
            ['tags', 'public', 'private', 'array', ''],
            ['summary', 'public', 'public', 'string', 'final'],
            ['body', 'protected', 'protected', 'string', 'abstract'],
            ['id', 'public', 'protected', 'int', 'readonly'],
            ['state', 'public', 'protected', 'string', ''],
        ])
        ->and(array_values(array_map($describe, $classes[1]->properties)))->toBe([
            ['amount', 'public', 'protected', 'int', 'readonly'],
            ['currency', 'protected', 'protected', 'string', 'readonly'],
        ])
        ->and(array_column($classes[0]->methods['__construct']->parameters, 'name'))
        ->toBe(['id', 'state', 'token', 'plain']);
});

it('reads constants and enum cases', function (): void {
    $classes = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        class Post
        {
            public const string TABLE = 'posts';
            final protected const LIMIT = 10, OFFSET = 0;
            private const SECRET = 'x';
        }

        enum Status
        {
            case Draft;
            case Published;

            public const self DEFAULT = self::Draft;
        }
        PHP);

    $describe = fn (ConstantSurface $constant): array => [
        $constant->name,
        $constant->visibility->value,
        $constant->type,
        $constant->final,
        $constant->enumCase,
    ];

    expect(array_keys($classes[0]->constants))->toBe(['TABLE', 'LIMIT', 'OFFSET'])
        ->and(array_values(array_map($describe, $classes[0]->constants)))->toBe([
            ['TABLE', 'public', 'string', false, false],
            ['LIMIT', 'protected', null, true, false],
            ['OFFSET', 'protected', null, true, false],
        ])
        ->and(array_values(array_map($describe, $classes[1]->constants)))->toBe([
            ['Draft', 'public', null, false, true],
            ['Published', 'public', null, false, true],
            ['DEFAULT', 'public', 'self', false, false],
        ]);
});

it('reads interfaces, traits and enums as their own kinds', function (): void {
    $classes = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        interface SocketInterface extends Stream, \Countable
        {
            public bool $connected { get; }
            const int TIMEOUT = 30;
            function open();
        }

        trait Loggable
        {
            public function log(): void {}
        }

        enum Status: string implements HasLabel
        {
            case Draft = 'draft';
        }

        enum Color {}

        final class Money {}

        abstract class Model {}

        readonly class Price {}
        PHP);

    expect(array_map(fn (ClassSurface $class): array => [
        $class->name,
        $class->kind->value,
        $class->backingType,
        implode(' ', array_keys(array_filter([
            'final' => $class->final,
            'abstract' => $class->abstract,
            'readonly' => $class->readonly,
        ]))),
    ], $classes))->toBe([
        ['Acme\SocketInterface', 'interface', null, ''],
        ['Acme\Loggable', 'trait', null, ''],
        ['Acme\Status', 'enum', 'string', ''],
        ['Acme\Color', 'enum', null, ''],
        ['Acme\Money', 'class', null, 'final'],
        ['Acme\Model', 'class', null, 'abstract'],
        ['Acme\Price', 'class', null, 'readonly'],
    ])
        ->and($classes[0]->interfaces)->toBe(['Acme\Stream', 'Countable'])
        ->and($classes[0]->parent)->toBeNull()
        ->and($classes[0]->methods['open']->abstract)->toBeTrue()
        ->and($classes[0]->methods['open']->visibility)->toBe(Visibility::Public)
        ->and($classes[0]->properties['connected']->abstract)->toBeTrue()
        ->and($classes[0]->constants['TIMEOUT']->visibility)->toBe(Visibility::Public)
        ->and($classes[1]->methods['log']->abstract)->toBeFalse()
        ->and($classes[2]->interfaces)->toBe(['Acme\HasLabel']);
});

it('marks a class or member whose docblock has @internal', function (): void {
    $classes = new SurfaceReader()->read(<<<'PHP'
        <?php

        namespace Acme;

        /**
         * Wires the thing.
         *
         * @internal
         */
        #[\AllowDynamicProperties]
        class Wiring
        {
            /** @internal */
            public function hidden(): void {}

            /**
             * Not the same as an @internal method.
             */
            public function shown(): void {}

            /** @internal Set by the container. */
            public string $hiddenProperty;

            /** Holds no @internal state. */
            public string $shownProperty;

            /** @internal */
            public const int HIDDEN = 1;

            public const int SHOWN = 2;

            public function __construct(
                /** @internal */ public int $hiddenPromoted = 0,
                public int $shownPromoted = 0,
            ) {}
        }

        /**
         * The @internal tag is only mentioned here, as is user@internal.
         *
         * @internally-used
         */
        enum Status
        {
            /** @internal */
            case Hidden;

            case Shown;
        }
        PHP);

    $marks = fn (array $members): array => array_map(
        fn (MethodSurface|PropertySurface|ConstantSurface $member): bool => $member->internal,
        $members,
    );

    expect($classes[0]->internal)->toBeTrue()
        ->and($classes[1]->internal)->toBeFalse()
        ->and($marks($classes[0]->methods))->toBe(['hidden' => true, 'shown' => false, '__construct' => false])
        ->and($marks($classes[0]->properties))->toBe([
            'hiddenProperty' => true,
            'shownProperty' => false,
            'hiddenPromoted' => true,
            'shownPromoted' => false,
        ])
        ->and($marks($classes[0]->constants))->toBe(['HIDDEN' => true, 'SHOWN' => false])
        ->and($marks($classes[1]->constants))->toBe(['Hidden' => true, 'Shown' => false]);
});

it('throws for source that does not parse', function (): void {
    expect(fn () => new SurfaceReader()->read('<?php class Broken {'))
        ->toThrow(SourceParseException::class, 'Syntax error, unexpected EOF on line 1');
});
