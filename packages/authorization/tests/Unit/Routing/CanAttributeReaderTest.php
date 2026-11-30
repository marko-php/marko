<?php

declare(strict_types=1);

namespace Marko\Authorization\Tests\Unit\Routing;

use Marko\Authorization\Attributes\Can;
use Marko\Authorization\Routing\CanAttributeReader;

class ReaderMethodController
{
    /** @noinspection PhpUnused - Read via reflection */
    #[Can('edit', 'App\\Entity\\Post')]
    public function edit(): void {}

    /** @noinspection PhpUnused - Read via reflection */
    public function index(): void {}
}

#[Can('admin.access')]
class ReaderClassController
{
    /** @noinspection PhpUnused - Read via reflection */
    public function dashboard(): void {}

    /** @noinspection PhpUnused - Read via reflection */
    #[Can('admin.reports')]
    public function reports(): void {}
}

#[Can('admin.access')]
abstract class ReaderInheritedBaseController
{
    /** @noinspection PhpUnused - Read via reflection */
    public function dashboard(): void {}
}

class ReaderInheritedChildController extends ReaderInheritedBaseController {}

class ReaderInheritedMethodParentController
{
    /** @noinspection PhpUnused - Read via reflection */
    #[Can('edit')]
    public function edit(): void {}
}

class ReaderInheritedMethodChildController extends ReaderInheritedMethodParentController
{
    /** @noinspection PhpUnused - Read via reflection */
    public function edit(): void {}
}

#[Can('admin.access')]
class ReaderInheritedClassParentController
{
    /** @noinspection PhpUnused - Read via reflection */
    public function dashboard(): void {}

    /** @noinspection PhpUnused - Read via reflection */
    public function reports(): void {}
}

class ReaderInheritedClassChildController extends ReaderInheritedClassParentController
{
    /** @noinspection PhpUnused - Read via reflection */
    #[Can('admin.reports')]
    public function reports(): void {}
}

it('returns the method-level Can attribute', function (): void {
    $can = new CanAttributeReader()->read(ReaderMethodController::class, 'edit');

    expect($can)->toBeInstanceOf(Can::class)
        ->and($can?->ability)->toBe('edit')
        ->and($can?->entityClass)->toBe('App\\Entity\\Post');
});

it('falls back to the class-level Can attribute', function (): void {
    $can = new CanAttributeReader()->read(ReaderClassController::class, 'dashboard');

    expect($can?->ability)->toBe('admin.access');
});

it('prefers the method-level Can over the class-level one', function (): void {
    $can = new CanAttributeReader()->read(ReaderClassController::class, 'reports');

    expect($can?->ability)->toBe('admin.reports');
});

it('returns null when neither the method nor the class has Can', function (): void {
    expect(new CanAttributeReader()->read(ReaderMethodController::class, 'index'))->toBeNull();
});

it('reads a class-level Can from the parent of a subclassed controller', function (): void {
    $can = new CanAttributeReader()->read(ReaderInheritedChildController::class, 'dashboard');

    expect($can)->toBeInstanceOf(Can::class)
        ->and($can?->ability)->toBe('admin.access');
});

it('reads the parent method Can when a subclass overrides the action without repeating it', function (): void {
    $can = new CanAttributeReader()->read(ReaderInheritedMethodChildController::class, 'edit');

    expect($can?->ability)->toBe('edit');
});

it(
    'reads the parent class Can for an inherited action while a subclass method Can wins on its overriding action',
    function (): void {
        $reader = new CanAttributeReader();

        expect($reader->read(ReaderInheritedClassChildController::class, 'dashboard')?->ability)
            ->toBe('admin.access')
            ->and($reader->read(ReaderInheritedClassChildController::class, 'reports')?->ability)
            ->toBe('admin.reports');
    },
);
