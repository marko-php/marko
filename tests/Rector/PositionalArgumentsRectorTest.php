<?php

declare(strict_types=1);

use Marko\Tests\Support\Rector\RectorRunner;

require_once __DIR__ . '/../Support/Rector/RectorRunner.php';

const POSITIONAL_ARGUMENTS_FIXTURES = __DIR__ . '/Fixtures';

/**
 * Asserts that the rule turns `{name}.inc` into `{name}.expected.inc` and then leaves that result alone.
 */
function assertPositionalRewrite(
    string $name,
): void {
    $runner = new RectorRunner();
    $expectedPath = POSITIONAL_ARGUMENTS_FIXTURES . "/$name.expected.inc";
    $expected = file_get_contents($expectedPath);

    expect($runner->process(POSITIONAL_ARGUMENTS_FIXTURES . "/$name.inc"))->toBe($expected)
        ->and($runner->process($expectedPath))->toBe($expected);
}

/**
 * Asserts that the rule leaves `{name}.inc` as it is.
 */
function assertPositionalUnchanged(
    string $name,
): void {
    $fixture = POSITIONAL_ARGUMENTS_FIXTURES . "/$name.inc";

    expect(new RectorRunner()->process($fixture))->toBe(file_get_contents($fixture));
}

describe('PositionalArgumentsRector', function (): void {
    it('leaves a call with only positional arguments unchanged', function (): void {
        assertPositionalUnchanged('PositionalOnly');
    });

    it('rewrites a constructor call with only named arguments to positional', function (): void {
        assertPositionalRewrite('Constructor');
    });

    it('rewrites a method call with only named arguments to positional', function (): void {
        assertPositionalRewrite('MethodCall');
    });

    it('rewrites a nullsafe method call with only named arguments to positional', function (): void {
        assertPositionalRewrite('NullsafeMethodCall');
    });

    it('rewrites a static method call with only named arguments to positional', function (): void {
        assertPositionalRewrite('StaticCall');
    });

    it('rewrites the named arguments of a function call that follow positional ones', function (): void {
        assertPositionalRewrite('FunctionCall');
    });

    it('puts named arguments written out of order into the order of the signature', function (): void {
        assertPositionalRewrite('OutOfOrder');
    });

    it(
        'makes the arguments before a skipped optional parameter positional and keeps the names after it',
        function (): void {
            assertPositionalRewrite('SkippedOptional');
        },
    );

    it('leaves a partial application unchanged', function (): void {
        assertPositionalUnchanged('PartialApplication');
    });

    it('leaves a call with argument unpacking unchanged', function (): void {
        assertPositionalUnchanged('Unpacking');
    });

    it('leaves a named argument collected by a variadic parameter unchanged', function (): void {
        assertPositionalUnchanged('Variadic');
    });

    it('leaves a call to a method that is not declared in the class unchanged', function (): void {
        assertPositionalUnchanged('UndeclaredMethod');
    });

    it('leaves a call unchanged when its candidate signatures disagree', function (): void {
        assertPositionalRewrite('DisagreeingSignatures');
    });

    it('uses the signature of a namespaced function that shadows a global one', function (): void {
        assertPositionalRewrite('ShadowedFunction');
    });

    it(
        'leaves a call unchanged when reordering would change the evaluation order of its arguments',
        function (): void {
            assertPositionalRewrite('EvaluationOrder');
        },
    );

    it('keeps the names on a Marko exception constructor call with several arguments', function (): void {
        assertPositionalUnchanged('ExceptionConstructor');
    });

    it('keeps the names on a Marko exception static factory call with several arguments', function (): void {
        assertPositionalUnchanged('ExceptionFactory');
    });

    it('adds names to a Marko exception constructor call with several positional arguments', function (): void {
        assertPositionalRewrite('ExceptionConstructorNaming');
    });

    it('adds names to a Marko exception static factory call with several positional arguments', function (): void {
        assertPositionalRewrite('ExceptionFactoryNaming');
    });

    it(
        'names the remaining arguments of a Marko exception call that mixes positional and named ones',
        function (): void {
            assertPositionalRewrite('ExceptionMixed');
        },
    );

    it('makes a Marko exception call with one argument positional', function (): void {
        assertPositionalRewrite('ExceptionOneArgument');
    });

    it('treats an exception that only implements DetailedExceptionInterface as a Marko exception', function (): void {
        assertPositionalRewrite('ExceptionInterfaceOnly');
    });

    it('leaves a call to an exception that is not a Marko exception positional', function (): void {
        assertPositionalRewrite('ExceptionNotMarko');
    });

    it('treats a throwable with a context and a suggestion as a Marko exception', function (): void {
        assertPositionalRewrite('ExceptionWithoutInterface');
    });

    it(
        'treats a class with a context and a suggestion that is not a throwable as an ordinary class',
        function (): void {
            assertPositionalRewrite('ContextWithoutThrowable');
        },
    );

    it('does not add names to a Marko exception call on static', function (): void {
        assertPositionalUnchanged('ExceptionStaticReceiver');
    });

    it('adds the missing names to a Marko exception call it cannot reorder safely', function (): void {
        assertPositionalRewrite('ExceptionUnsafeReorder');
    });

    it('names the arguments of a class whose constructor takes a context and a suggestion', function (): void {
        assertPositionalRewrite('TextCarrier');
    });

    it('treats a class whose constructor takes only a context as an ordinary class', function (): void {
        assertPositionalRewrite('TextCarrierNot');
    });
});
