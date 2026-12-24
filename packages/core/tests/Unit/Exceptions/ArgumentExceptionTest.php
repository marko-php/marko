<?php

declare(strict_types=1);

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\MarkoException;

it('names the class, the unknown parameter and the valid parameter names', function (): void {
    $exception = ArgumentException::unknownParameter(
        class: 'App\Mailer',
        parameter: 'hots',
        availableParameters: ['host', 'port'],
    );

    expect($exception)
        ->toBeInstanceOf(MarkoException::class)
        ->and($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('hots')
        ->and($exception->getSuggestion())
        ->toContain('host')
        ->toContain('port');
});

it('tells the reader to key arguments by the concrete class when given an interface', function (): void {
    $exception = ArgumentException::interfaceKey('App\MailerInterface');

    expect($exception->getMessage())
        ->toContain('App\MailerInterface')
        ->and($exception->getSuggestion())
        ->toContain('concrete class');
});

it('explains that a closure-bound class never receives arguments', function (): void {
    $exception = ArgumentException::closureBound(class: 'App\Mailer', modules: ['app/mail (priority 10)']);

    expect($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('closure')
        ->toContain('app/mail (priority 10)')
        ->and($exception->getSuggestion())
        ->toContain('higher-priority module');
});

it('asks for a closure factory when the parameter type is ambiguous', function (): void {
    $exception = ArgumentException::ambiguousType(class: 'App\Mailer', parameter: 'transport', type: 'int|string');

    expect($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('transport')
        ->toContain('int|string')
        ->and($exception->getSuggestion())
        ->toContain('closure factory');
});

it('reports the expected and actual types on a literal type mismatch', function (): void {
    $exception = ArgumentException::typeMismatch(
        class: 'App\Mailer',
        parameter: 'port',
        expectedType: 'int',
        actualType: 'string',
    );

    expect($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('port')
        ->toContain('int')
        ->toContain('string')
        ->and($exception->getSuggestion())
        ->toContain('int');
});

it('reports the class that does not satisfy the parameter type', function (): void {
    $exception = ArgumentException::classDoesNotSatisfyType(
        class: 'App\Mailer',
        parameter: 'transport',
        expectedType: 'App\TransportInterface',
        givenClass: 'App\Other',
    );

    expect($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('transport')
        ->toContain('App\TransportInterface')
        ->toContain('App\Other')
        ->and($exception->getSuggestion())
        ->toContain('App\TransportInterface');
});

it('names the replaced class when an inherited argument has no matching parameter', function (): void {
    $exception = ArgumentException::unknownInheritedParameter(
        replacement: 'App\FastMailer',
        parameter: 'hots',
        replacedClass: 'App\Mailer',
        availableParameters: ['host', 'port'],
    );

    expect($exception->getMessage())
        ->toContain('App\FastMailer')
        ->toContain('hots')
        ->toContain('App\Mailer')
        ->and($exception->getSuggestion())
        ->toContain('host')
        ->toContain('port');
});

it('explains that arguments on a class rebound to another class never apply', function (): void {
    $exception = ArgumentException::reboundClass(class: 'App\Mailer', boundTo: 'App\SmtpMailer');

    expect($exception->getMessage())
        ->toContain('App\Mailer')
        ->toContain('App\SmtpMailer')
        ->and($exception->getSuggestion())
        ->toContain("Key the arguments by 'App\SmtpMailer'");
});

it('names make() in the errors a runtime value can cause', function (): void {
    $exceptions = [
        ArgumentException::closureBound('App\Mailer'),
        ArgumentException::noConstructor('App\Mailer'),
        ArgumentException::unknownParameter(class: 'App\Mailer', parameter: 'hots', availableParameters: ['host']),
        ArgumentException::typeMismatch(
            class: 'App\Mailer',
            parameter: 'port',
            expectedType: 'int',
            actualType: 'string',
        ),
        ArgumentException::classDoesNotSatisfyType(
            class: 'App\Mailer',
            parameter: 'transport',
            expectedType: 'App\TransportInterface',
            givenClass: 'App\Other',
        ),
        ArgumentException::ambiguousType(class: 'App\Mailer', parameter: 'transport', type: 'int|string'),
        ArgumentException::variadicParameter(class: 'App\Mailer', parameter: 'hosts'),
    ];

    foreach ($exceptions as $exception) {
        $text = $exception->getMessage() . ' ' . $exception->getContext() . ' ' . $exception->getSuggestion();

        expect($text)->toContain('make()');
    }

    expect($exceptions[0]->getSuggestion())
        ->toContain('pass the values inside the closure')
        ->toContain('bind the class to a class')
        ->toContain('higher-priority module')
        ->and($exceptions[6]->getSuggestion())
        ->toContain('get()')
        ->toContain('array parameter');
});
