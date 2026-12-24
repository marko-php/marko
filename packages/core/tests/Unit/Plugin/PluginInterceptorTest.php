<?php

declare(strict_types=1);

use Marko\Core\Attributes\Subject;
use Marko\Core\Container\Container;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginArgumentCountException;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;

// All fixture classes are prefixed with PIT_ to avoid conflicts with other test files.

// ---------------------------------------------------------------------------
// Interface fixtures
// ---------------------------------------------------------------------------

interface PIT_GreeterInterface
{
    public function greet(string $name): string;
}

class PIT_ConcreteGreeter implements PIT_GreeterInterface
{
    public static array $callLog = [];

    public function greet(
        string $name,
    ): string {
        self::$callLog[] = "PIT_ConcreteGreeter::greet($name)";

        return "Hello, $name!";
    }
}

class PIT_GreeterBeforePlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function greet(
        string $name,
    ): null {
        self::$callLog[] = "PIT_GreeterBeforePlugin::greet($name)";

        return null;
    }
}

class PIT_GreeterAfterPlugin
{
    public static array $callLog = [];

    public function greet(
        mixed $result,
        string $name,
    ): mixed {
        self::$callLog[] = 'PIT_GreeterAfterPlugin::greet';

        return strtoupper((string) $result);
    }
}

// ---------------------------------------------------------------------------
// Simple concrete service fixtures
// ---------------------------------------------------------------------------

class PIT_SimpleService
{
    public static array $callLog = [];

    public function doAction(): string
    {
        self::$callLog[] = 'PIT_SimpleService::doAction';

        return 'original result';
    }
}

class PIT_SimpleBeforePlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function doAction(): null
    {
        self::$callLog[] = 'PIT_SimpleBeforePlugin::doAction';

        return null;
    }
}

class PIT_SimpleSecondBeforePlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function doAction(): null
    {
        self::$callLog[] = 'PIT_SimpleSecondBeforePlugin::doAction';

        return null;
    }
}

class PIT_SimpleAfterPlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function doAction(
        mixed $result,
    ): mixed {
        self::$callLog[] = 'PIT_SimpleAfterPlugin::doAction';

        return $result;
    }
}

class PIT_SimpleSecondAfterPlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function doAction(
        mixed $result,
    ): mixed {
        self::$callLog[] = 'PIT_SimpleSecondAfterPlugin::doAction';

        return $result;
    }
}

// ---------------------------------------------------------------------------
// Argument test fixtures
// ---------------------------------------------------------------------------

class PIT_ArgsService
{
    public static array $callLog = [];

    public function process(
        string $name,
        int $count,
    ): string {
        self::$callLog[] = "PIT_ArgsService::process($name, $count)";

        return "processed: $name, $count";
    }
}

class PIT_ArgsBeforePlugin
{
    public static array $receivedArgs = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function process(
        string $name,
        int $count,
    ): null {
        self::$receivedArgs = ['name' => $name, 'count' => $count];
        PIT_ArgsService::$callLog[] = "PIT_ArgsBeforePlugin::process($name, $count)";

        return null;
    }
}

class PIT_ArgsModifyingBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function process(
        string $name,
        int $count,
    ): array {
        return ['modified-name', $count + 10];
    }
}

class PIT_ArgsAfterPlugin
{
    public static array $receivedArgs = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function process(
        mixed $result,
        string $name,
        int $count,
    ): mixed {
        self::$receivedArgs = ['result' => $result, 'name' => $name, 'count' => $count];

        return $result;
    }
}

// ---------------------------------------------------------------------------
// Short-circuit fixtures
// ---------------------------------------------------------------------------

class PIT_ShortCircuitService
{
    public static bool $called = false;

    public function fetch(
        string $key,
    ): string {
        self::$called = true;

        return "fetched: $key";
    }
}

class PIT_ShortCircuitBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function fetch(
        string $key,
    ): string {
        return 'short-circuited';
    }
}

class PIT_PassThroughBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function fetch(
        string $key,
    ): null {
        return null;
    }
}

// ---------------------------------------------------------------------------
// After plugin fixtures
// ---------------------------------------------------------------------------

class PIT_ResultModService
{
    public function getValue(): int
    {
        return 10;
    }
}

class PIT_DoublerAfterPlugin
{
    public static ?int $received = null;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function getValue(
        mixed $result,
    ): int {
        self::$received = $result;

        return $result * 2;
    }
}

class PIT_AdderAfterPlugin
{
    public static ?int $received = null;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function getValue(
        mixed $result,
    ): int {
        self::$received = $result;

        return $result + 5;
    }
}

// ---------------------------------------------------------------------------
// Argument count exception fixtures
// ---------------------------------------------------------------------------

class PIT_RequiredParamService
{
    public function create(
        string $name,
        int $age,
    ): string {
        return "$name is $age";
    }
}

class PIT_WrongCountBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function create(
        string $name,
        int $age,
    ): array {
        return ['only-one'];
    }
}

// ---------------------------------------------------------------------------
// Chain arg modification fixtures
// ---------------------------------------------------------------------------

class PIT_ChainArgService
{
    public function transform(
        string $text,
        int $mult,
    ): string {
        return "result: $text x$mult";
    }
}

class PIT_ChainArgFirstPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function transform(
        string $text,
        int $mult,
    ): array {
        return ["$text-first", $mult + 1];
    }
}

class PIT_ChainArgSecondPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function transform(
        string $text,
        int $mult,
    ): array {
        return ["$text-second", $mult + 1];
    }
}

// ---------------------------------------------------------------------------
// Complete flow fixtures
// ---------------------------------------------------------------------------

class PIT_CompleteFlowService
{
    public static array $callLog = [];

    public function process(
        string $input,
    ): string {
        self::$callLog[] = "PIT_CompleteFlowService::process($input)";

        return "processed: $input";
    }
}

class PIT_CompleteFlowBeforePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function process(
        string $input,
    ): null {
        PIT_CompleteFlowService::$callLog[] = "PIT_CompleteFlowBeforePlugin::process($input)";

        return null;
    }
}

class PIT_CompleteFlowAfterPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function process(
        mixed $result,
        string $input,
    ): string {
        PIT_CompleteFlowService::$callLog[] = "PIT_CompleteFlowAfterPlugin::process($result, $input)";

        return "$result [modified]";
    }
}

// ---------------------------------------------------------------------------
// No-plugins fixtures
// ---------------------------------------------------------------------------

class PIT_NoPluginsService
{
    public static array $callLog = [];

    public function doSomething(): string
    {
        self::$callLog[] = 'PIT_NoPluginsService::doSomething';

        return 'result';
    }

    public function anotherMethod(
        int $value,
    ): int {
        self::$callLog[] = "PIT_NoPluginsService::anotherMethod($value)";

        return $value * 2;
    }
}

// ---------------------------------------------------------------------------
// Dependency injection fixtures
// ---------------------------------------------------------------------------

class PIT_LoggerDep
{
    public static array $messages = [];

    public function log(
        string $message,
    ): void {
        self::$messages[] = $message;
    }
}

class PIT_DISaveService
{
    public static array $callLog = [];

    public function save(
        string $data,
    ): string {
        self::$callLog[] = "PIT_DISaveService::save($data)";

        return "saved: $data";
    }
}

readonly class PIT_DIPlugin
{
    public function __construct(
        private PIT_LoggerDep $logger,
    ) {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function save(
        string $data,
    ): null {
        $this->logger->log("About to save: $data");
        PIT_DISaveService::$callLog[] = 'PIT_DIPlugin::save';

        return null;
    }
}

// ---------------------------------------------------------------------------
// Method name fixtures
// ---------------------------------------------------------------------------

class PIT_MethodNameService
{
    public static array $callLog = [];

    public function save(
        string $data,
    ): string {
        self::$callLog[] = "PIT_MethodNameService::save($data)";

        return "saved: $data";
    }
}

class PIT_ExplicitMethodPlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function validateInput(
        string $data,
    ): null {
        self::$callLog[] = "PIT_ExplicitMethodPlugin::validateInput($data)";

        return null;
    }
}

// ---------------------------------------------------------------------------
// Interface-to-concrete resolution fixtures
// ---------------------------------------------------------------------------

interface PIT_HasherInterface
{
    public function hash(string $value): string;
}

class PIT_BcryptHasher implements PIT_HasherInterface
{
    public static array $callLog = [];

    public function hash(
        string $value,
    ): string {
        self::$callLog[] = "PIT_BcryptHasher::hash($value)";

        return "bcrypt:$value";
    }
}

class PIT_HasherPlugin
{
    public static array $callLog = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    public function hash(
        string $value,
    ): null {
        self::$callLog[] = "PIT_HasherPlugin::hash($value)";

        return null;
    }
}

// ---------------------------------------------------------------------------
// Readonly class fixture
// ---------------------------------------------------------------------------

readonly class PIT_ReadonlyService
{
    public function doWork(): string
    {
        return 'work done';
    }
}

class PIT_ReadonlyServicePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function doWork(): string
    {
        return 'intercepted';
    }
}

readonly class PIT_ReadonlyParent
{
    public function __construct(
        private string $parentValue,
    ) {}

    public function parentValue(): string
    {
        return $this->parentValue;
    }
}

readonly class PIT_ReadonlyChild extends PIT_ReadonlyParent
{
    public function __construct(
        string $parentValue,
        private string $ownValue,
    ) {
        parent::__construct($parentValue);
    }

    public function values(): string
    {
        return $this->parentValue() . '/' . $this->ownValue;
    }
}

class PIT_ReadonlyChildPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function values(): null
    {
        return null;
    }
}

// ---------------------------------------------------------------------------
// Helper
// ---------------------------------------------------------------------------

function makePluginInterceptor(
    Container $container,
    PluginRegistry $registry,
): PluginInterceptor {
    return new PluginInterceptor($container, $registry, new InterceptorClassGenerator());
}

// ---------------------------------------------------------------------------
// Reset static state before each test
// ---------------------------------------------------------------------------

beforeEach(function (): void {
    PIT_ConcreteGreeter::$callLog = [];
    PIT_GreeterBeforePlugin::$callLog = [];
    PIT_GreeterAfterPlugin::$callLog = [];
    PIT_SimpleService::$callLog = [];
    PIT_SimpleBeforePlugin::$callLog = [];
    PIT_SimpleSecondBeforePlugin::$callLog = [];
    PIT_SimpleAfterPlugin::$callLog = [];
    PIT_SimpleSecondAfterPlugin::$callLog = [];
    PIT_ArgsService::$callLog = [];
    PIT_ArgsBeforePlugin::$receivedArgs = [];
    PIT_ArgsAfterPlugin::$receivedArgs = [];
    PIT_ShortCircuitService::$called = false;
    PIT_DoublerAfterPlugin::$received = null;
    PIT_AdderAfterPlugin::$received = null;
    PIT_CompleteFlowService::$callLog = [];
    PIT_NoPluginsService::$callLog = [];
    PIT_LoggerDep::$messages = [];
    PIT_DISaveService::$callLog = [];
    PIT_MethodNameService::$callLog = [];
    PIT_ExplicitMethodPlugin::$callLog = [];
    PIT_BcryptHasher::$callLog = [];
    PIT_HasherPlugin::$callLog = [];
});

// ===========================================================================
// TESTS
// ===========================================================================

it('returns original instance when no plugins exist for the target', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();
    $interceptor = makePluginInterceptor($container, $registry);

    $target = new PIT_NoPluginsService();
    $result = $interceptor->createProxy(PIT_NoPluginsService::class, PIT_NoPluginsService::class, $target);

    expect($result)->toBe($target);
});

it('creates interceptor implementing interface when plugin targets an interface', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_GreeterBeforePlugin::class,
        targetClass: PIT_GreeterInterface::class,
        beforeMethods: ['greet' => ['pluginMethod' => 'greet']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $target = new PIT_ConcreteGreeter();
    $proxy = $interceptor->createProxy(PIT_GreeterInterface::class, PIT_ConcreteGreeter::class, $target);

    expect($proxy)->toBeInstanceOf(PIT_GreeterInterface::class)
        ->and($proxy)->not->toBe($target);
});

it('creates interceptor that passes instanceof check for target interface', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_GreeterBeforePlugin::class,
        targetClass: PIT_GreeterInterface::class,
        beforeMethods: ['greet' => ['pluginMethod' => 'greet']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_GreeterInterface::class,
        PIT_ConcreteGreeter::class,
        new PIT_ConcreteGreeter(),
    );

    expect($proxy)->toBeInstanceOf(PIT_GreeterInterface::class);
});

it('executes every before plugin then calls target method', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_SimpleSecondBeforePlugin::class,
        targetClass: PIT_SimpleService::class,
        beforeMethods: ['doAction' => ['pluginMethod' => 'doAction']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_SimpleBeforePlugin::class,
        targetClass: PIT_SimpleService::class,
        beforeMethods: ['doAction' => ['pluginMethod' => 'doAction']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_SimpleService::class, PIT_SimpleService::class, new PIT_SimpleService());

    $result = $proxy->doAction();

    expect(PIT_SimpleBeforePlugin::$callLog)->toBe(['PIT_SimpleBeforePlugin::doAction'])
        ->and(PIT_SimpleSecondBeforePlugin::$callLog)->toBe(['PIT_SimpleSecondBeforePlugin::doAction'])
        ->and(PIT_SimpleService::$callLog)->toBe(['PIT_SimpleService::doAction'])
        ->and($result)->toBe('original result');
});

it('passes method arguments to before plugins', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ArgsBeforePlugin::class,
        targetClass: PIT_ArgsService::class,
        beforeMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_ArgsService::class, PIT_ArgsService::class, new PIT_ArgsService());

    $result = $proxy->process('test', 42);

    expect(PIT_ArgsBeforePlugin::$receivedArgs)->toBe(['name' => 'test', 'count' => 42])
        ->and($result)->toBe('processed: test, 42');
});

it('short-circuits when before plugin returns non-null non-array value', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ShortCircuitBeforePlugin::class,
        targetClass: PIT_ShortCircuitService::class,
        beforeMethods: ['fetch' => ['pluginMethod' => 'fetch']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_ShortCircuitService::class,
        PIT_ShortCircuitService::class,
        new PIT_ShortCircuitService(),
    );

    $result = $proxy->fetch('mykey');

    expect($result)->toBe('short-circuited')
        ->and(PIT_ShortCircuitService::$called)->toBeFalse();
});

it('passes through to target method when before plugin returns null', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_PassThroughBeforePlugin::class,
        targetClass: PIT_ShortCircuitService::class,
        beforeMethods: ['fetch' => ['pluginMethod' => 'fetch']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_ShortCircuitService::class,
        PIT_ShortCircuitService::class,
        new PIT_ShortCircuitService(),
    );

    $result = $proxy->fetch('mykey');

    expect($result)->toBe('fetched: mykey')
        ->and(PIT_ShortCircuitService::$called)->toBeTrue();
});

it('modifies arguments when before plugin returns an array', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ArgsModifyingBeforePlugin::class,
        targetClass: PIT_ArgsService::class,
        beforeMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_ArgsService::class, PIT_ArgsService::class, new PIT_ArgsService());

    $result = $proxy->process('original', 5);

    expect($result)->toBe('processed: modified-name, 15');
});

it('throws PluginArgumentCountException when before plugin returns array with wrong count', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_WrongCountBeforePlugin::class,
        targetClass: PIT_RequiredParamService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_RequiredParamService::class,
        PIT_RequiredParamService::class,
        new PIT_RequiredParamService(),
    );

    expect(fn () => $proxy->create('Alice', 30))->toThrow(PluginArgumentCountException::class);
});

it('chains argument modifications through multiple before plugins', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ChainArgFirstPlugin::class,
        targetClass: PIT_ChainArgService::class,
        beforeMethods: ['transform' => ['pluginMethod' => 'transform']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ChainArgSecondPlugin::class,
        targetClass: PIT_ChainArgService::class,
        beforeMethods: ['transform' => ['pluginMethod' => 'transform']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_ChainArgService::class,
        PIT_ChainArgService::class,
        new PIT_ChainArgService(),
    );

    $result = $proxy->transform('hello', 1);

    expect($result)->toBe('result: hello-first-second x3');
});

it('executes every after plugin after the target method', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_SimpleSecondAfterPlugin::class,
        targetClass: PIT_SimpleService::class,
        afterMethods: ['doAction' => ['pluginMethod' => 'doAction']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_SimpleAfterPlugin::class,
        targetClass: PIT_SimpleService::class,
        afterMethods: ['doAction' => ['pluginMethod' => 'doAction']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_SimpleService::class, PIT_SimpleService::class, new PIT_SimpleService());

    $proxy->doAction();

    expect(PIT_SimpleService::$callLog)->toBe(['PIT_SimpleService::doAction'])
        ->and(PIT_SimpleAfterPlugin::$callLog)->toBe(['PIT_SimpleAfterPlugin::doAction'])
        ->and(PIT_SimpleSecondAfterPlugin::$callLog)->toBe(['PIT_SimpleSecondAfterPlugin::doAction']);
});

it('passes result and arguments to after plugins', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ArgsAfterPlugin::class,
        targetClass: PIT_ArgsService::class,
        afterMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_ArgsService::class, PIT_ArgsService::class, new PIT_ArgsService());

    $proxy->process('test', 42);

    expect(PIT_ArgsAfterPlugin::$receivedArgs)->toBe(
        ['result' => 'processed: test, 42', 'name' => 'test', 'count' => 42],
    );
});

it('chains modified results through multiple after plugins', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_DoublerAfterPlugin::class,
        targetClass: PIT_ResultModService::class,
        afterMethods: ['getValue' => ['pluginMethod' => 'getValue']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_AdderAfterPlugin::class,
        targetClass: PIT_ResultModService::class,
        afterMethods: ['getValue' => ['pluginMethod' => 'getValue']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_ResultModService::class,
        PIT_ResultModService::class,
        new PIT_ResultModService(),
    );

    $result = $proxy->getValue();

    expect(PIT_DoublerAfterPlugin::$received)->toBe(10)
        ->and(PIT_AdderAfterPlugin::$received)->toBe(20)
        ->and($result)->toBe(25);
});

it('passes modified arguments from before plugins to after plugins', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ArgsModifyingBeforePlugin::class,
        targetClass: PIT_ArgsService::class,
        beforeMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ArgsAfterPlugin::class,
        targetClass: PIT_ArgsService::class,
        afterMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_ArgsService::class, PIT_ArgsService::class, new PIT_ArgsService());

    $proxy->process('original', 5);

    expect(PIT_ArgsAfterPlugin::$receivedArgs)->toBe([
        'result' => 'processed: modified-name, 15',
        'name' => 'modified-name',
        'count' => 15,
    ]);
});

it('executes complete before-target-after flow', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_CompleteFlowBeforePlugin::class,
        targetClass: PIT_CompleteFlowService::class,
        beforeMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: PIT_CompleteFlowAfterPlugin::class,
        targetClass: PIT_CompleteFlowService::class,
        afterMethods: ['process' => ['pluginMethod' => 'process']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_CompleteFlowService::class,
        PIT_CompleteFlowService::class,
        new PIT_CompleteFlowService(),
    );

    $result = $proxy->process('test');

    expect($result)->toBe('processed: test [modified]')
        ->and(PIT_CompleteFlowService::$callLog)->toBe([
            'PIT_CompleteFlowBeforePlugin::process(test)',
            'PIT_CompleteFlowService::process(test)',
            'PIT_CompleteFlowAfterPlugin::process(processed: test, test)',
        ]);
});

it('handles methods with no plugins on an intercepted class without overhead', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $interceptor = makePluginInterceptor($container, $registry);
    $target = new PIT_NoPluginsService();
    $proxy = $interceptor->createProxy(PIT_NoPluginsService::class, PIT_NoPluginsService::class, $target);

    expect($proxy)->toBe($target);

    $result1 = $proxy->doSomething();
    $result2 = $proxy->anotherMethod(5);

    expect($result1)->toBe('result')
        ->and($result2)->toBe(10)
        ->and(PIT_NoPluginsService::$callLog)->toBe([
            'PIT_NoPluginsService::doSomething',
            'PIT_NoPluginsService::anotherMethod(5)',
        ]);
});

it('injects plugin dependencies via container', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_DIPlugin::class,
        targetClass: PIT_DISaveService::class,
        beforeMethods: ['save' => ['pluginMethod' => 'save']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(PIT_DISaveService::class, PIT_DISaveService::class, new PIT_DISaveService());

    $result = $proxy->save('test data');

    expect(PIT_LoggerDep::$messages)->toBe(['About to save: test data'])
        ->and(PIT_DISaveService::$callLog)->toBe([
            'PIT_DIPlugin::save',
            'PIT_DISaveService::save(test data)',
        ])
        ->and($result)->toBe('saved: test data');
});

it('calls plugin method by name returned from registry', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ExplicitMethodPlugin::class,
        targetClass: PIT_MethodNameService::class,
        beforeMethods: ['save' => ['pluginMethod' => 'validateInput']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_MethodNameService::class,
        PIT_MethodNameService::class,
        new PIT_MethodNameService(),
    );

    $result = $proxy->save('hello');

    expect(PIT_ExplicitMethodPlugin::$callLog)->toBe(['PIT_ExplicitMethodPlugin::validateInput(hello)'])
        ->and(PIT_MethodNameService::$callLog)->toBe(['PIT_MethodNameService::save(hello)'])
        ->and($result)->toBe('saved: hello');
});

it('executes plugins using explicit method param with different method names', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ExplicitMethodPlugin::class,
        targetClass: PIT_MethodNameService::class,
        beforeMethods: ['save' => ['pluginMethod' => 'validateInput']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_MethodNameService::class,
        PIT_MethodNameService::class,
        new PIT_MethodNameService(),
    );

    $result = $proxy->save('test data');

    expect(PIT_ExplicitMethodPlugin::$callLog)->toBe(['PIT_ExplicitMethodPlugin::validateInput(test data)'])
        ->and($result)->toBe('saved: test data');
});

it(
    'finds plugins when interface is resolved to concrete class (originalId differs from resolvedId)',
    function (): void {
        $container = new Container();
        $registry = new PluginRegistry();

        $registry->register(new PluginDefinition(
            pluginClass: PIT_HasherPlugin::class,
            targetClass: PIT_HasherInterface::class,
            beforeMethods: ['hash' => ['pluginMethod' => 'hash']],
        ));

        $interceptor = makePluginInterceptor($container, $registry);
        $proxy = $interceptor->createProxy(
            PIT_HasherInterface::class,
            PIT_BcryptHasher::class,
            new PIT_BcryptHasher(),
        );

        $result = $proxy->hash('secret');

        expect(PIT_HasherPlugin::$callLog)->toBe(['PIT_HasherPlugin::hash(secret)'])
            ->and(PIT_BcryptHasher::$callLog)->toBe(['PIT_BcryptHasher::hash(secret)'])
            ->and($result)->toBe('bcrypt:secret');
    },
);

it('exposes original target via getPluginTarget', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_GreeterBeforePlugin::class,
        targetClass: PIT_GreeterInterface::class,
        beforeMethods: ['greet' => ['pluginMethod' => 'greet']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $target = new PIT_ConcreteGreeter();
    $proxy = $interceptor->createProxy(PIT_GreeterInterface::class, PIT_ConcreteGreeter::class, $target);

    expect($proxy)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->and($proxy->getPluginTarget())->toBe($target);
});

it('intercepts a readonly class with a plugin of its own', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ReadonlyServicePlugin::class,
        targetClass: PIT_ReadonlyService::class,
        beforeMethods: ['doWork' => ['pluginMethod' => 'doWork']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $proxy = $interceptor->createProxy(
        PIT_ReadonlyService::class,
        PIT_ReadonlyService::class,
        new PIT_ReadonlyService(),
    );

    expect($proxy)->toBeInstanceOf(PIT_ReadonlyService::class)
        ->toBeInstanceOf(PluginInterceptedInterface::class)
        ->and($proxy->doWork())->toBe('intercepted');
});

it('keeps the values of readonly and private properties on the interceptor', function (): void {
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_ReadonlyChildPlugin::class,
        targetClass: PIT_ReadonlyChild::class,
        beforeMethods: ['values' => ['pluginMethod' => 'values']],
    ));

    $proxy = makePluginInterceptor(new Container(), $registry)->createProxy(
        PIT_ReadonlyChild::class,
        PIT_ReadonlyChild::class,
        new PIT_ReadonlyChild('parent', 'own'),
    );

    expect($proxy)->toBeInstanceOf(PIT_ReadonlyChild::class)
        ->and($proxy->values())->toBe('parent/own');
});

it('creates interceptor implementing PluginInterceptedInterface', function (): void {
    $container = new Container();
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PIT_SimpleBeforePlugin::class,
        targetClass: PIT_SimpleService::class,
        beforeMethods: ['doAction' => ['pluginMethod' => 'doAction']],
    ));

    $interceptor = makePluginInterceptor($container, $registry);
    $target = new PIT_SimpleService();
    $proxy = $interceptor->createProxy(PIT_SimpleService::class, PIT_SimpleService::class, $target);

    expect($proxy)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->and($proxy->getPluginTarget())->toBe($target);
});

// ---------------------------------------------------------------------------
// Other-interface fixtures (interface wrapper keeps the target's interfaces)
// ---------------------------------------------------------------------------

interface PIT_PluggedInterface
{
    public function ping(): string;
}

interface PIT_OtherInterface
{
    public function other(
        string $value,
    ): string;
}

interface PIT_SecondOtherInterface
{
    public function second(): string;
}

class PIT_PluggedWithOther implements PIT_PluggedInterface, PIT_OtherInterface
{
    public function ping(): string
    {
        return 'pong';
    }

    public function other(
        string $value,
    ): string {
        return 'other:' . $value;
    }
}

class PIT_PluggedWithSecondOther implements PIT_PluggedInterface, PIT_SecondOtherInterface
{
    public function ping(): string
    {
        return 'pong';
    }

    public function second(): string
    {
        return 'second';
    }
}

class PIT_PingPlugin
{
    public static ?object $subject = null;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function ping(
        #[Subject] ?object $subject = null,
    ): null {
        self::$subject = $subject;

        return null;
    }
}

function pitPluggedRegistry(
    bool $subject = false,
): PluginRegistry {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: PIT_PingPlugin::class,
        targetClass: PIT_PluggedInterface::class,
        beforeMethods: ['ping' => ['pluginMethod' => 'ping', 'subject' => $subject]],
    ));

    return $registry;
}

it('returns a proxy that is an instance of the target\'s other interfaces', function (): void {
    $proxy = makePluginInterceptor(new Container(), pitPluggedRegistry())->createProxy(
        PIT_PluggedInterface::class,
        PIT_PluggedWithOther::class,
        new PIT_PluggedWithOther(),
    );

    expect($proxy)->toBeInstanceOf(PIT_PluggedInterface::class)
        ->toBeInstanceOf(PIT_OtherInterface::class)
        ->toBeInstanceOf(PluginInterceptedInterface::class);
});

it('reaches the target through a method of another interface', function (): void {
    $target = new PIT_PluggedWithOther();
    $proxy = makePluginInterceptor(new Container(), pitPluggedRegistry())->createProxy(
        PIT_PluggedInterface::class,
        PIT_PluggedWithOther::class,
        $target,
    );

    expect($proxy->other('abc'))->toBe('other:abc')
        ->and($proxy->ping())->toBe('pong')
        ->and($proxy->getPluginTarget())->toBe($target);
});

it('gives two concrete classes behind one plugged interface their own interfaces', function (): void {
    $interceptor = makePluginInterceptor(new Container(), pitPluggedRegistry());
    $first = $interceptor->createProxy(
        PIT_PluggedInterface::class,
        PIT_PluggedWithOther::class,
        new PIT_PluggedWithOther(),
    );
    $second = $interceptor->createProxy(
        PIT_PluggedInterface::class,
        PIT_PluggedWithSecondOther::class,
        new PIT_PluggedWithSecondOther(),
    );

    expect($first)->toBeInstanceOf(PIT_OtherInterface::class)
        ->not->toBeInstanceOf(PIT_SecondOtherInterface::class)
        ->and($second)->toBeInstanceOf(PIT_SecondOtherInterface::class)
        ->not->toBeInstanceOf(PIT_OtherInterface::class)
        ->and($second->second())->toBe('second');
});

it('passes a Subject that satisfies the target\'s other interfaces', function (): void {
    PIT_PingPlugin::$subject = null;
    $proxy = makePluginInterceptor(new Container(), pitPluggedRegistry(subject: true))->createProxy(
        PIT_PluggedInterface::class,
        PIT_PluggedWithOther::class,
        new PIT_PluggedWithOther(),
    );
    $proxy->ping();

    expect(PIT_PingPlugin::$subject)->toBe($proxy)
        ->toBeInstanceOf(PIT_OtherInterface::class);
});

it(
    'resolves a closure-bound service whose binding checks another interface of the plugged service',
    function (): void {
        $container = new Container();
        $container->setPluginInterceptor(makePluginInterceptor($container, pitPluggedRegistry()));
        $container->bind(PIT_PluggedInterface::class, PIT_PluggedWithOther::class);
        $container->singleton(PIT_PluggedInterface::class);
        $container->bind(PIT_OtherInterface::class, function (Container $container): PIT_OtherInterface {
            $plugged = $container->get(PIT_PluggedInterface::class);

            if (!$plugged instanceof PIT_OtherInterface) {
                throw new RuntimeException('The plugged service is not a PIT_OtherInterface');
            }

            return $plugged;
        });

        $other = $container->get(PIT_OtherInterface::class);

        expect($other)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($other->other('x'))->toBe('other:x');
    },
);

// ---------------------------------------------------------------------------
// Stand-in fixtures (a class is requested by name while its interface has a plugin)
// ---------------------------------------------------------------------------

interface PITS_PricedInterface
{
    public function price(): int;
}

interface PITS_CountablePricedInterface extends PITS_PricedInterface, Countable {}

interface PITS_StoppableInterface
{
    public function stop(): void;
}

class PITS_Base implements PITS_PricedInterface
{
    public function price(): int
    {
        return 100;
    }
}

class PITS_Both implements PITS_CountablePricedInterface
{
    public function price(): int
    {
        return 100;
    }

    public function count(): int
    {
        return 3;
    }
}

final class PITS_FinalPriced implements PITS_PricedInterface
{
    public function price(): int
    {
        return 100;
    }
}

class PITS_FinalMethodPriced implements PITS_PricedInterface
{
    final public function price(): int
    {
        return 100;
    }
}

class PITS_ItemsPriced extends ArrayObject implements PITS_PricedInterface
{
    public function price(): int
    {
        return count($this);
    }
}

class PITS_ObjectDefaultPriced implements PITS_PricedInterface
{
    public function price(
        object $unit = new ArrayObject(),
    ): int {
        return 100 + count((array) $unit);
    }
}

class PITS_ReferencePriced implements PITS_PricedInterface
{
    public function &price(): int
    {
        $price = 100;

        return $price;
    }
}

class PITS_ByReferenceParameterPriced implements PITS_PricedInterface
{
    public function price(
        int &$extra = 0,
    ): int {
        return 100 + $extra;
    }
}

class PITS_ReservedMethodPriced implements PITS_PricedInterface
{
    public function price(): int
    {
        return 100;
    }

    public function getPluginTarget(): object
    {
        return $this;
    }
}

class PITS_ReservedPropertyPriced implements PITS_PricedInterface
{
    protected int $pluginTarget = 0;

    public function price(): int
    {
        return 100 + $this->pluginTarget;
    }
}

class PITS_Stopper implements PITS_StoppableInterface
{
    public function stop(): never
    {
        throw new RuntimeException('stopped');
    }
}

class PITS_PriceAfterPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function price(
        int $result,
    ): int {
        return $result - 10;
    }
}

class PITS_PriceTakeOnePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function price(
        int $result,
    ): int {
        return $result - 1;
    }
}

class PITS_StopBeforePlugin
{
    public static int $calls = 0;

    /** @noinspection PhpUnused - Invoked via reflection */
    public function stop(): null
    {
        self::$calls++;

        return null;
    }
}

/**
 * A registry with the price plugin on PITS_PricedInterface.
 */
function pitsPricedRegistry(): PluginRegistry
{
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: PITS_PriceAfterPlugin::class,
        targetClass: PITS_PricedInterface::class,
        afterMethods: ['price' => ['pluginMethod' => 'price']],
    ));

    return $registry;
}

function pitsStoppableRegistry(): PluginRegistry
{
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: PITS_StopBeforePlugin::class,
        targetClass: PITS_StoppableInterface::class,
        beforeMethods: ['stop' => ['pluginMethod' => 'stop']],
    ));

    return $registry;
}

it('keeps returning a wrapper for a class that cannot be extended', function (
    Closure $make,
    string $requested,
): void {
    PITS_StopBeforePlugin::$calls = 0;
    $target = $make();
    $stoppable = $target instanceof PITS_StoppableInterface;

    $proxy = makePluginInterceptor(
        new Container(),
        $stoppable ? pitsStoppableRegistry() : pitsPricedRegistry(),
    )->createProxy($requested, $requested, $target);

    expect($proxy)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBeInstanceOf($requested);

    if ($stoppable) {
        expect(fn () => $proxy->stop())->toThrow(RuntimeException::class, 'stopped')
            ->and(PITS_StopBeforePlugin::$calls)->toBe(1);

        return;
    }

    expect($proxy->price())->toBe($target->price() - 10);
})->with([
    'final class' => [fn (): object => new PITS_FinalPriced(), PITS_FinalPriced::class],
    'final hooked method' => [fn (): object => new PITS_FinalMethodPriced(), PITS_FinalMethodPriced::class],
    'anonymous class' => [fn (): object => new class () extends PITS_Base {}, PITS_Base::class],
    'child of ArrayObject' => [
        fn (): object => new PITS_ItemsPriced(range(1, 20)),
        PITS_ItemsPriced::class,
    ],
    'object default on the hooked method' => [
        fn (): object => new PITS_ObjectDefaultPriced(),
        PITS_ObjectDefaultPriced::class,
    ],
    'hooked method that returns by reference' => [
        fn (): object => new PITS_ReferencePriced(),
        PITS_ReferencePriced::class,
    ],
    'hooked method with a by-reference parameter' => [
        fn (): object => new PITS_ByReferenceParameterPriced(),
        PITS_ByReferenceParameterPriced::class,
    ],
    'hooked method narrowed to never' => [fn (): object => new PITS_Stopper(), PITS_Stopper::class],
    'method named like an interceptor method' => [
        fn (): object => new PITS_ReservedMethodPriced(),
        PITS_ReservedMethodPriced::class,
    ],
    'property named like an interceptor property' => [
        fn (): object => new PITS_ReservedPropertyPriced(),
        PITS_ReservedPropertyPriced::class,
    ],
]);

it('keeps the plugins of an interceptor that a closure binding returns', function (): void {
    $registry = pitsPricedRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: PITS_PriceTakeOnePlugin::class,
        targetClass: PITS_Both::class,
        afterMethods: ['price' => ['pluginMethod' => 'price']],
    ));
    $container = new Container();
    $container->setPluginInterceptor(makePluginInterceptor($container, $registry));
    $container->bind(
        PITS_CountablePricedInterface::class,
        fn (Container $container): object => $container->get(PITS_Both::class),
    );

    $service = $container->get(PITS_CountablePricedInterface::class);

    expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->and($service->price())->toBe(89);
});

it('returns a wrapper for a service requested by a name that is no class', function (): void {
    $container = new Container();
    $container->setPluginInterceptor(makePluginInterceptor($container, pitsPricedRegistry()));
    $container->bind('prices', PITS_Base::class);

    $service = $container->get('prices');

    expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBeInstanceOf(PITS_Base::class)
        ->and($service->price())->toBe(90);
});

// ---------------------------------------------------------------------------
// Plugin key fixtures (an interceptor is not wrapped again for the same plugins)
// ---------------------------------------------------------------------------

interface PITK_KeyedInterface
{
    public function getPluginTargetClasses(): array;
}

class PITK_Keyed implements PITS_PricedInterface, PITK_KeyedInterface
{
    public function price(): int
    {
        return 100;
    }

    public function getPluginTargetClasses(): array
    {
        return ['own'];
    }
}

readonly class PITK_Decorator implements PITS_PricedInterface
{
    public function __construct(
        private PITS_Base $inner,
    ) {}

    public function price(): int
    {
        return $this->inner->price();
    }
}

/**
 * A registry with a take-one plugin on PITS_Base, next to the plugin on its interface.
 */
function pitkClassAndInterfaceRegistry(): PluginRegistry
{
    $registry = pitsPricedRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: PITS_PriceTakeOnePlugin::class,
        targetClass: PITS_Base::class,
        afterMethods: ['price' => ['pluginMethod' => 'price']],
    ));

    return $registry;
}

it('returns the class or interface its plugins are registered under', function (): void {
    $interceptor = makePluginInterceptor(new Container(), pitsPricedRegistry());
    $wrapper = $interceptor->createProxy(PITS_PricedInterface::class, PITS_Base::class, new PITS_Base());
    $interfaceSubclass = $interceptor->createProxy(PITS_Base::class, PITS_Base::class, new PITS_Base());
    $classSubclass = makePluginInterceptor(
        new Container(),
        pitkClassAndInterfaceRegistry(),
    )->createProxy(PITS_Base::class, PITS_Base::class, new PITS_Base());

    expect($wrapper->getPluginTargetClasses())->toBe([PITS_PricedInterface::class])
        ->and($interfaceSubclass)->toBeInstanceOf(PITS_Base::class)
        ->and($interfaceSubclass->getPluginTargetClasses())->toBe([PITS_PricedInterface::class])
        ->and($classSubclass)->toBeInstanceOf(PITS_Base::class)
        ->and($classSubclass->getPluginTargetClasses())->toBe([PITS_PricedInterface::class, PITS_Base::class]);
});

it('leaves out another interface that declares getPluginTargetClasses', function (): void {
    $proxy = makePluginInterceptor(new Container(), pitsPricedRegistry())->createProxy(
        PITS_PricedInterface::class,
        PITK_Keyed::class,
        new PITK_Keyed(),
    );

    expect($proxy)->toBeInstanceOf(PITS_PricedInterface::class)
        ->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBeInstanceOf(PITK_KeyedInterface::class)
        ->and($proxy->getPluginTargetClasses())->toBe([PITS_PricedInterface::class])
        ->and($proxy->price())->toBe(90);
});

it(
    'runs the plugins of the class and of the interface once each when a closure binding returns the class',
    function (): void {
        $container = new Container();
        $container->setPluginInterceptor(makePluginInterceptor($container, pitkClassAndInterfaceRegistry()));
        $container->bind(
            PITS_PricedInterface::class,
            fn (Container $container): object => $container->get(PITS_Base::class),
        );

        $service = $container->get(PITS_PricedInterface::class);

        expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($service->price())->toBe(89);
    },
);

it('runs an interface plugin once for a decorator and once for the object inside it', function (): void {
    $container = new Container();
    $container->setPluginInterceptor(makePluginInterceptor($container, pitsPricedRegistry()));

    $decorator = $container->get(PITK_Decorator::class);

    expect($decorator)->toBeInstanceOf(PITK_Decorator::class)
        ->and($decorator->price())->toBe(80);
});

it('hands back an interceptor of the same plugins that is not an instance of the requested class', function (): void {
    $container = new Container();
    $container->setPluginInterceptor(makePluginInterceptor($container, pitsPricedRegistry()));
    $container->bind(
        PITS_Base::class,
        fn (Container $container): object => $container->get(PITS_PricedInterface::class),
    );
    $container->bind(PITS_PricedInterface::class, PITS_Base::class);

    $service = $container->get(PITS_Base::class);

    expect($service)->toBeInstanceOf(PluginInterceptedInterface::class)
        ->not->toBeInstanceOf(PITS_Base::class)
        ->and($service->price())->toBe(90);
});
