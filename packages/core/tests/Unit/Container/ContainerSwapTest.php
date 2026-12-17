<?php

declare(strict_types=1);

use Marko\Core\Container\Container;

readonly class SwapSubject
{
    public function __construct(
        public string $label = 'built',
    ) {}
}

readonly class SwapConsumer
{
    public function __construct(
        public SwapSubject $subject,
    ) {}
}

describe('Container swap', function (): void {
    it('returns the swapped instance until the swap is restored', function (): void {
        $container = new Container();
        $replacement = new SwapSubject('replacement');

        $restore = $container->swap(SwapSubject::class, $replacement);
        $swapped = $container->get(SwapSubject::class);
        $restore();

        expect($swapped)->toBe($replacement)
            ->and($container->get(SwapSubject::class))->not->toBe($replacement);
    });

    it('restores the instance that was registered before the swap', function (): void {
        $container = new Container();
        $original = new SwapSubject('original');
        $container->instance(SwapSubject::class, $original);

        $restore = $container->swap(SwapSubject::class, new SwapSubject('replacement'));
        $restore();

        expect($container->get(SwapSubject::class))->toBe($original);
    });

    it('forgets the swapped id on restore when nothing was resolved before', function (): void {
        $container = new Container();

        $restore = $container->swap(SwapSubject::class, new SwapSubject('replacement'));
        $restore();

        expect($container->resolvedInstances())->not->toHaveKey(SwapSubject::class);
    });

    it('forgets singletons built while the swap was in place', function (): void {
        $container = new Container();
        $container->singleton(SwapConsumer::class);

        $restore = $container->swap(SwapSubject::class, new SwapSubject('replacement'));
        $builtDuringSwap = $container->get(SwapConsumer::class);
        $restore();
        $builtAfterRestore = $container->get(SwapConsumer::class);

        expect($builtDuringSwap->subject->label)->toBe('replacement')
            ->and($builtAfterRestore)->not->toBe($builtDuringSwap)
            ->and($builtAfterRestore->subject->label)->toBe('built');
    });

    it('restores nested swaps in reverse order', function (): void {
        $container = new Container();
        $first = new SwapSubject('first');
        $second = new SwapSubject('second');
        $container->instance(SwapSubject::class, $first);

        $restoreSecond = $container->swap(SwapSubject::class, $second);
        $restoreThird = $container->swap(SwapSubject::class, new SwapSubject('third'));
        $restoreThird();
        $afterThird = $container->get(SwapSubject::class);
        $restoreSecond();

        expect($afterThird)->toBe($second)
            ->and($container->get(SwapSubject::class))->toBe($first);
    });
});
