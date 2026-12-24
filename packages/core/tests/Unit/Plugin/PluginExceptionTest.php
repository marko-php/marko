<?php

declare(strict_types=1);

use Marko\Core\Exceptions\PluginException;

describe('final targets', function (): void {
    it('suggests targeting an interface when a plugin targets a final class', function (): void {
        $exception = PluginException::cannotTargetFinalClass(
            pluginClass: 'App\\Plugin\\FooPlugin',
            targetClass: 'Vendor\\Foo',
        );

        expect($exception)->toBeInstanceOf(PluginException::class)
            ->and($exception->getMessage())->toContain('App\\Plugin\\FooPlugin')
            ->and($exception->getMessage())->toContain('Vendor\\Foo')
            ->and($exception->getSuggestion())->toContain('interface');
    });

    it('names the final method a plugin tried to hook', function (): void {
        $exception = PluginException::cannotTargetFinalMethod(
            pluginClass: 'App\\Plugin\\FooPlugin',
            targetClass: 'Vendor\\Foo',
            method: 'bar',
        );

        expect($exception->getMessage())->toContain('Vendor\\Foo::bar()')
            ->and($exception->getMessage())->toContain('App\\Plugin\\FooPlugin')
            ->and($exception->getSuggestion())->toContain('interface');
    });

    it('suggests targeting an interface when an interceptor would extend a final class', function (): void {
        $exception = PluginException::cannotInterceptFinal('Vendor\\Foo');

        expect($exception->getMessage())->toContain('Vendor\\Foo')
            ->and($exception->getSuggestion())->toContain('interface');
    });
});

describe('finalClassLosesInterface', function (): void {
    it('names the class, the requested interface and the plugged interface', function (): void {
        $exception = PluginException::finalClassLosesInterface(
            concreteClass: 'Vendor\\Foo',
            requestedInterface: 'App\\Contracts\\Counted',
            pluggedInterface: 'App\\Contracts\\Priced',
        );

        expect($exception)->toBeInstanceOf(PluginException::class)
            ->and($exception->getMessage())
            ->toContain('Vendor\\Foo')
            ->toContain('App\\Contracts\\Counted')
            ->toContain('App\\Contracts\\Priced')
            ->and($exception->getContext())->toContain('App\\Contracts\\Counted')
            ->and($exception->getSuggestion())->toContain('final')
            ->toContain('Vendor\\Foo');
    });
});

describe('cannotInterceptReturnedObject', function (): void {
    it('names the class, the requested name and the plugged type', function (): void {
        $exception = PluginException::cannotInterceptReturnedObject(
            concreteClass: 'Vendor\\Foo',
            requestedId: 'App\\Contracts\\Counted',
            pluginTarget: 'App\\Contracts\\Priced',
        );

        expect($exception)->toBeInstanceOf(PluginException::class)
            ->and($exception->getMessage())
            ->toContain('Vendor\\Foo')
            ->toContain('App\\Contracts\\Counted')
            ->toContain('App\\Contracts\\Priced')
            ->and($exception->getContext())->toContain('App\\Contracts\\Counted')
            ->and($exception->getSuggestion())->toContain('final')
            ->toContain('Vendor\\Foo')
            ->toContain('App\\Contracts\\Priced');
    });
});

describe('replacementNotSubtype', function (): void {
    it(
        'names the plugin, the replaced class and the replacement when a replacement is not a subtype',
        function (): void {
            $exception = PluginException::replacementNotSubtype(
                pluginClass: 'App\\Plugin\\FooPlugin',
                targetClass: 'Vendor\\Foo',
                replacement: 'App\\Custom\\Foo',
            );

            expect($exception)->toBeInstanceOf(PluginException::class)
                ->and($exception->getMessage())
                ->toContain('App\\Plugin\\FooPlugin')
                ->toContain('Vendor\\Foo')
                ->toContain('App\\Custom\\Foo')
                ->and($exception->getContext())->toContain('App\\Plugin\\FooPlugin')
                ->and($exception->getSuggestion())->toContain('App\\Custom\\Foo');
        },
    );
});

describe('unsupportedDefaultValue', function (): void {
    it('names the method, parameter and object class in unsupportedDefaultValue', function (): void {
        $exception = PluginException::unsupportedDefaultValue(
            method: 'App\Service::run',
            parameter: 'clock',
            objectClass: 'App\Clock',
        );

        expect($exception->getMessage())->toContain("'App\Service::run()'")
            ->and($exception->getMessage())->toContain('$clock')
            ->and($exception->getMessage())->toContain('App\Clock')
            ->and($exception->getContext())->toContain('App\Service::run()');
    });

    it('suggests a nullable parameter with a null default in unsupportedDefaultValue', function (): void {
        $exception = PluginException::unsupportedDefaultValue(
            method: 'App\Service::run',
            parameter: 'clock',
            objectClass: 'App\Clock',
        );

        expect($exception->getSuggestion())->toContain('?App\Clock $clock = null')
            ->and($exception->getSuggestion())->toContain('$clock ??= new App\Clock()');
    });
});
