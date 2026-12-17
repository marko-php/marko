<?php

declare(strict_types=1);

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\DurationUnit;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Core\Container\Container;
use Marko\Testing\Fake\FakeConfigRepository;

readonly class DefinitionPlainClass
{
    public function __construct(
        public string $name = 'plain',
    ) {}
}

#[ConfigSection]
readonly class DefinitionNamelessSection
{
    public function __construct(
        public string $name = 'nameless',
    ) {}
}

#[ConfigSection('named')]
readonly class DefinitionNamedSection
{
    public function __construct(
        public string $name = 'named',
    ) {}
}

#[ConfigSection('holder')]
readonly class DefinitionNamedHolder
{
    public function __construct(
        public DefinitionNamedSection $inner,
    ) {}
}

enum DefinitionPlainEnum
{
    case First;
}

class DefinitionService {}

#[ConfigSection('defs')]
class DefinitionUntyped
{
    public function __construct(
        $value = 1,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionUnion
{
    public function __construct(
        public string|int $value = 1,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionIntersection
{
    public function __construct(
        public Countable&Iterator $value,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionVariadic
{
    public array $value;

    public function __construct(
        string ...$value,
    ) {
        $this->value = $value;
    }
}

#[ConfigSection('defs')]
readonly class DefinitionMixed
{
    public function __construct(
        public mixed $value = 1,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionPlainEnumSection
{
    public function __construct(
        public DefinitionPlainEnum $value = DefinitionPlainEnum::First,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionServiceSection
{
    public function __construct(
        public ?DefinitionService $value = null,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionListOnString
{
    public function __construct(
        #[ListOf('string')] public string $value = 'a',
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionListOfService
{
    public function __construct(
        #[ListOf(DefinitionService::class)] public array $value = [],
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionListOfPlainEnum
{
    public function __construct(
        #[ListOf(DefinitionPlainEnum::class)] public array $value = [],
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionListOfArray
{
    public function __construct(
        #[ListOf('array')] public array $value = [],
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionUnitOnInt
{
    public function __construct(
        #[ConfigKey(unit: DurationUnit::Minutes)] public int $value = 1,
    ) {}
}

#[ConfigSection('defs')]
abstract readonly class DefinitionAbstractSection
{
    public function __construct(
        public string $value = 'a',
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionPrivateConstructor
{
    private function __construct(
        public string $value = 'a',
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionWithoutConstructor
{
    public string $value;
}

#[ConfigSection]
abstract readonly class DefinitionAbstractNested
{
    public function __construct(
        public string $value = 'a',
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionAbstractHolder
{
    public function __construct(
        public ?DefinitionAbstractNested $nested = null,
    ) {}
}

#[ConfigSection('defs')]
readonly class DefinitionThrowingConstructor
{
    public function __construct(
        public string $value = 'a',
    ) {
        throw new DomainException('refused by the class itself');
    }
}

it('refuses a class without a ConfigSection attribute', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([]));

    expect(fn () => $hydrator->hydrate(DefinitionPlainClass::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(DefinitionPlainClass::class)
                ->and($exception->getSuggestion())->toContain("#[ConfigSection('");
        },
    );
});

it('refuses to build a nameless section on its own', function (): void {
    $repository = new FakeConfigRepository([]);
    $container = new Container();
    $container->instance(ConfigRepositoryInterface::class, $repository);

    $assertRefused = function (ConfigSectionException $exception): void {
        expect($exception->getMessage())->toContain(DefinitionNamelessSection::class)
            ->and($exception->getContext())->toContain('nested');
    };

    expect(fn () => new ConfigHydrator($repository)->hydrate(DefinitionNamelessSection::class))
        ->toThrow($assertRefused)
        ->and(fn () => $container->get(DefinitionNamelessSection::class))
        ->toThrow($assertRefused);
});

it('refuses a nested section that has a name', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([]));

    expect(fn () => $hydrator->hydrate(DefinitionNamedHolder::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(DefinitionNamedHolder::class)
                ->toContain('$inner')
                ->toContain(DefinitionNamedSection::class)
                ->and($exception->getSuggestion())->toContain('drop the name');
        },
    );
});

it('refuses a parameter type it cannot read from config', function (
    string $class,
): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([]));

    expect(fn () => $hydrator->hydrate($class))->toThrow(
        function (ConfigSectionException $exception) use ($class): void {
            expect($exception->getMessage())->toContain($class)
                ->toContain('$value');
        },
    );
})->with([
    'untyped' => [DefinitionUntyped::class],
    'union' => [DefinitionUnion::class],
    'intersection' => [DefinitionIntersection::class],
    'variadic' => [DefinitionVariadic::class],
    'enum without a backing type' => [DefinitionPlainEnumSection::class],
    'service class' => [DefinitionServiceSection::class],
]);

it('passes the value of a mixed parameter on unchecked', function (): void {
    $read = fn (mixed $value): mixed => new ConfigHydrator(new FakeConfigRepository(['defs.value' => $value]))
        ->hydrate(DefinitionMixed::class)->value;

    expect($read(['a', 'b']))->toBe(['a', 'b'])
        ->and($read(7))->toBe(7)
        ->and($read(null))->toBeNull();
});

it('refuses ListOf on a parameter that is not an array or with an unsupported entry type', function (
    string $class,
): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository(['defs.value' => ['a']]));

    expect(fn () => $hydrator->hydrate($class))->toThrow(
        function (ConfigSectionException $exception) use ($class): void {
            expect($exception->getMessage())->toContain($class)
                ->toContain('$value')
                ->toContain('ListOf');
        },
    );
})->with([
    'on a string' => [DefinitionListOnString::class],
    'of a service class' => [DefinitionListOfService::class],
    'of an enum without a backing type' => [DefinitionListOfPlainEnum::class],
    'of array' => [DefinitionListOfArray::class],
]);

it('refuses a class that cannot be instantiated or has no constructor', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository(['defs.nested.value' => 'x']));

    foreach ([
        DefinitionAbstractSection::class,
        DefinitionPrivateConstructor::class,
        DefinitionWithoutConstructor::class,
        DefinitionAbstractHolder::class,
    ] as $class) {
        expect(fn () => $hydrator->hydrate($class))->toThrow(
            function (ConfigSectionException $exception) use ($class): void {
                expect($exception->getMessage())->toContain(
                    $class === DefinitionAbstractHolder::class
                        ? DefinitionAbstractNested::class
                        : $class,
                );
            },
        );
    }

    expect(fn () => $hydrator->hydrate(DefinitionThrowingConstructor::class))->toThrow(
        DomainException::class,
        'refused by the class itself',
    );
});

it('refuses a duration unit on a parameter that is not a Duration', function (): void {
    $hydrator = new ConfigHydrator(new FakeConfigRepository([]));

    expect(fn () => $hydrator->hydrate(DefinitionUnitOnInt::class))->toThrow(
        function (ConfigSectionException $exception): void {
            expect($exception->getMessage())->toContain(DefinitionUnitOnInt::class)
                ->toContain('$value')
                ->toContain('Duration');
        },
    );
});
