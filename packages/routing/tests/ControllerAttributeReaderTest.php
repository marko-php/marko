<?php

declare(strict_types=1);

use Marko\Routing\ControllerAttributeReader;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class ReaderProbeAttribute
{
    public function __construct(
        public string $label,
    ) {}
}

class ReaderMethodController
{
    #[ReaderProbeAttribute('method')]
    public function show(): void {}
}

#[ReaderProbeAttribute('class')]
class ReaderClassController
{
    public function show(): void {}
}

#[ReaderProbeAttribute('class')]
class ReaderMixedController
{
    #[ReaderProbeAttribute('method')]
    public function show(): void {}
}

#[ReaderProbeAttribute('parent-class')]
class ReaderProtectedParentController
{
    public function show(): void {}
}

class ReaderPlainChildController extends ReaderProtectedParentController {}

class ReaderParentMethodController
{
    #[ReaderProbeAttribute('parent-method')]
    public function show(): void {}
}

class ReaderOverridingChildController extends ReaderParentMethodController
{
    public function show(): void {}
}

class ReaderTighteningChildController extends ReaderParentMethodController
{
    #[ReaderProbeAttribute('child-method')]
    public function show(): void {}
}

#[ReaderProbeAttribute('child-class')]
class ReaderClassAttributeChildController extends ReaderParentMethodController {}

class ReaderUnprotectedController
{
    public function show(): void {}
}

describe('ControllerAttributeReader', function (): void {
    it('returns the method attribute declared on the controller itself', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderMethodController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('method');
    });

    it('returns the class attribute when the method has none', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderClassController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('class');
    });

    it('prefers a method attribute over a class attribute', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderMixedController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('method');
    });

    it('returns a parent class attribute for a subclass that declares none', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderPlainChildController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('parent-class');
    });

    it(
        'returns the parent method attribute when a subclass overrides the method without the attribute',
        function (): void {
            $attribute = new ControllerAttributeReader()->first(
                ReaderOverridingChildController::class,
                'show',
                ReaderProbeAttribute::class,
            );

            expect($attribute?->label)->toBe('parent-method');
        },
    );

    it('prefers the subclass attribute over the parent attribute at the same level', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderTighteningChildController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('child-method');
    });

    it('prefers a parent method attribute over a subclass class attribute', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderClassAttributeChildController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute?->label)->toBe('parent-method');
    });

    it('returns null when no class in the hierarchy carries the attribute', function (): void {
        $attribute = new ControllerAttributeReader()->first(
            ReaderUnprotectedController::class,
            'show',
            ReaderProbeAttribute::class,
        );

        expect($attribute)->toBeNull();
    });

    it('throws ReflectionException for an action the controller does not have', function (): void {
        expect(
            fn (): ?object => new ControllerAttributeReader()->first(
                ReaderMethodController::class,
                'missing',
                ReaderProbeAttribute::class,
            ),
        )
            ->toThrow(ReflectionException::class);
    });
});
