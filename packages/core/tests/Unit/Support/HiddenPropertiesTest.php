<?php

declare(strict_types=1);

use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;
use Marko\Core\Tests\Unit\Support\Fixtures\HiddenLowerCaseWithoutImport;
use Marko\Core\Tests\Unit\Support\Fixtures\HiddenWithoutImport;
use Marko\Core\Tests\Unit\Support\Fixtures\Other\OtherHidden;
use Marko\Core\Tests\Unit\Support\Fixtures\Other\OtherProbe;

class HiddenAccount
{
    public string $name = 'Ada';

    #[Hidden]
    public string $password = 'secret';

    public string $email = 'ada@example.com';
}

class HiddenVault
{
    public string $name = 'Ada';

    #[Hidden]
    public string $password = 'secret';

    protected string $guarded = 'guarded';

    public string $email = 'ada@example.com';

    private string $locked = 'locked';

    /**
     * @return array<int, string>
     */
    public function peek(): array
    {
        return [$this->guarded, $this->locked];
    }
}

class HiddenPlain
{
    public string $name = 'Ada';
}

class HiddenParent
{
    public string $name = 'Ada';

    #[Hidden]
    public string $token = 'abc';
}

class HiddenInheritedChild extends HiddenParent {}

class HiddenRedeclaredChild extends HiddenParent
{
    public string $token = 'redeclared';
}

class HiddenPromoted
{
    public string $name = 'Ada';

    public function __construct(
        #[Hidden] public readonly string $token,
    ) {}
}

class HiddenStaticProperty
{
    #[Hidden]
    public static int $counter = 0;
}

class HiddenPrivateProperty
{
    #[Hidden]
    private string $secret = 'x';

    public function secret(): string
    {
        return $this->secret;
    }
}

class HiddenProtectedProperty
{
    #[Hidden]
    protected string $guarded = 'x';
}

class HiddenPrivateChild extends HiddenPrivateProperty {}

describe('HiddenProperties', function (): void {
    it('lists the hidden properties of a class', function (): void {
        expect(HiddenProperties::of(HiddenAccount::class))->toBe(['password' => true]);
    });

    it('returns an object without its hidden properties', function (): void {
        $account = new HiddenVault();

        $result = HiddenProperties::omit($account);

        expect($result)->toBeInstanceOf(stdClass::class)
            ->and(array_keys(get_object_vars($result)))->toBe(['name', 'email'])
            ->and($result->name)->toBe('Ada')
            ->and($account->password)->toBe('secret')
            ->and($account->peek())->toBe(['guarded', 'locked']);
    });

    it('returns the object itself when nothing is hidden', function (): void {
        $plain = new HiddenPlain();

        expect(HiddenProperties::omit($plain))->toBe($plain);
    });

    it('keeps a property hidden in a subclass', function (object $object): void {
        expect(HiddenProperties::of($object::class))->toBe(['token' => true])
            ->and(array_keys(get_object_vars(HiddenProperties::omit($object))))->toBe(['name']);
    })->with([
        'inherited' => fn (): object => new HiddenInheritedChild(),
        'redeclared without the attribute' => fn (): object => new HiddenRedeclaredChild(),
        'promoted constructor property' => fn (): object => new HiddenPromoted('x'),
    ]);

    it(
        'throws for a hidden property that JSON never contains',
        function (string $class, string $declaring, string $property): void {
            try {
                HiddenProperties::of($class);
            } catch (HiddenPropertyException $exception) {
                expect($exception)->toBeInstanceOf(JsonException::class)
                    ->and($exception->getMessage())->toContain($declaring)
                    ->toContain($property)
                    ->and($exception->getContext())->not->toBeEmpty()
                    ->and($exception->getSuggestion())->not->toBeEmpty();

                return;
            }

            $this->fail("No exception for $class");
        },
    )->with([
        'static' => [HiddenStaticProperty::class, HiddenStaticProperty::class, 'counter'],
        'private' => [HiddenPrivateProperty::class, HiddenPrivateProperty::class, 'secret'],
        'protected' => [HiddenProtectedProperty::class, HiddenProtectedProperty::class, 'guarded'],
        'private in a parent' => [HiddenPrivateChild::class, HiddenPrivateProperty::class, 'secret'],
    ]);

    it('throws an exception that is a JsonException with a context and a suggestion', function (): void {
        try {
            HiddenProperties::of(HiddenPrivateProperty::class);
        } catch (HiddenPropertyException $exception) {
            expect($exception)->toBeInstanceOf(JsonException::class)
                ->toBeInstanceOf(DetailedExceptionInterface::class)
                ->and($exception->getCode())->toBe(JSON_ERROR_UNSUPPORTED_TYPE)
                ->and($exception->getContext())->toContain(HiddenPrivateProperty::class)
                ->and($exception->getSuggestion())->toContain('$secret');

            return;
        }

        $this->fail('No exception for a private hidden property');
    });

    it('throws when the import of the attribute is missing', function (string $class): void {
        require_once __DIR__ . '/Fixtures/HiddenWithoutImport.php';

        try {
            HiddenProperties::of($class);
        } catch (HiddenPropertyException $exception) {
            expect($exception->getMessage())->toContain($class)
                ->toContain('token')
                ->and($exception->getSuggestion())->toContain('use Marko\Core\Attributes\Hidden;');

            return;
        }

        $this->fail("No exception for $class");
    })->with([
        'forgotten import' => [HiddenWithoutImport::class],
        'any case' => [HiddenLowerCaseWithoutImport::class],
    ]);

    it('reads the attributes of a class only once', function (): void {
        $cache = new ReflectionProperty(HiddenProperties::class, 'hiddenByClass');
        $before = $cache->getValue();

        try {
            HiddenProperties::of(HiddenAccount::class);
            $cache->setValue(null, [HiddenAccount::class => ['cached' => true]]);

            expect(HiddenProperties::of(HiddenAccount::class))->toBe(['cached' => true])
                ->and(array_keys(get_object_vars(HiddenProperties::omit(new HiddenAccount()))))->toBe(
                    ['name', 'password', 'email'],
                );
        } finally {
            $cache->setValue(null, $before);
        }
    });

    it('does not cache a class that throws', function (): void {
        $first = fn (): array => HiddenProperties::of(HiddenProtectedProperty::class);

        expect($first)->toThrow(HiddenPropertyException::class)
            ->and($first)->toThrow(HiddenPropertyException::class);
    });

    it('never autoloads an attribute that is not named Hidden', function (): void {
        require_once __DIR__ . '/Fixtures/OtherLibraryAttributes.php';

        $lookups = [];
        $loader = function (string $name) use (&$lookups): void {
            $lookups[] = $name;
        };
        spl_autoload_register($loader);

        try {
            HiddenProperties::of(OtherProbe::class);
        } finally {
            spl_autoload_unregister($loader);
        }

        expect($lookups)->toBeEmpty();
    });

    it('ignores other attributes named Hidden and other missing attributes', function (): void {
        require_once __DIR__ . '/Fixtures/OtherLibraryAttributes.php';

        expect(HiddenProperties::of(OtherHidden::class))->toBeEmpty();
    });
});
